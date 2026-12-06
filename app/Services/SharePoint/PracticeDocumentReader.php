<?php

namespace App\Services\SharePoint;

use App\Models\Client;
use App\Models\Document;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Unico\Core\Documents\PdfTextExtractor;
use ZipArchive;

/**
 * Per le pratiche in lavorazione (deliberate, non erogate, non respinte né estinte) legge con le regex i PDF dei documenti importati da
 * SharePoint e compila i campi ancora vuoti di pratiches e clients. Non sovrascrive mai un valore già presente; se due documenti della
 * stessa pratica danno valori diversi per lo stesso campo non scrive niente e lo segnala.
 */
class PracticeDocumentReader
{
    /** Versione dei parser: un documento letto con una versione precedente si rilegge (nuovi campi). */
    private const READ_VERSION = 2;

    private ?string $zipId = null;

    private ?string $zipPath = null;

    public function __construct(private readonly PracticeTextParser $parser) {}

    /**
     * @param  ?Closure(Document): ?string  $textFor  sorgente del testo (per i test); di norma si scarica il PDF da SharePoint
     * @return list<array{pratica_id: int, codice_pratica: ?string, target: string, field: string, value: string, action: string, documents: int}>
     */
    public function run(bool $commit, ?Closure $textFor = null, ?int $onlyPractice = null): array
    {
        $textFor ??= fn (Document $document): ?string => $this->download($document);
        $rows = [];

        foreach ($this->practicesInProgress($onlyPractice) as $practice) {
            $candidates = [];
            $client = $this->clientOf($practice);

            $documents = Document::query()->where('documentable_type', 'pratica')->where('documentable_id', (string) $practice->id)
                ->where('source_app', 'sharepoint')->where('name', 'like', '%.pdf')->when($this->hasSupersedeColumns(), fn ($query) => $query->whereNull('replaced_by_id')->whereNull('renewed_by_id'))->orderBy('app_id')->get();

            foreach ($documents as $document) {
                if (($document->metadata['practice_read_version'] ?? 0) >= self::READ_VERSION) {
                    continue;
                }

                try {
                    $text = $textFor($document);
                } catch (Throwable) {
                    continue;
                }

                if ($text === null) {
                    continue;
                }

                $found = $this->parser->parse($text, (string) $practice->cognome_cliente, $practice->codice_fiscale);

                foreach ($found as $item) {
                    $candidates[$item['target'].'.'.$item['field']][] = ['value' => (string) $item['value'], 'document' => $document, 'source' => $item['source']];
                }

                if ($commit) {
                    $document->update(['metadata' => array_merge((array) $document->metadata, ['practice_read_at' => now()->toIso8601String(), 'practice_read_version' => self::READ_VERSION, 'practice_read_fields' => array_map(fn ($i) => $i['target'].'.'.$i['field'], $found)])]);
                }
            }

            foreach ($candidates as $key => $items) {
                [$target, $field] = explode('.', $key);
                $values = $field === 'employer'
                    ? array_values(array_unique(array_map(fn ($item) => explode('|', $item['value'], 2)[0], $items)))
                    : array_values(array_unique(array_map(fn ($item) => $item['value'], $items)));
                $employerValue = $field === 'employer' ? $items[0]['value'] : null;
                $current = $target === 'pratica' ? $practice->{$field} : $client?->{$field === 'employer' ? 'employer_id' : $field};
                $action = match (true) {
                    count($values) > 1 => 'conflict',
                    $target === 'client' && $client === null => 'no_client',
                    $this->isFilled($current) => 'already_set',
                    default => $commit ? 'written' : 'would_write',
                };

                if ($action === 'written' && $field === 'employer') {
                    $this->assignEmployer($client, $employerValue);
                } elseif ($action === 'written') {
                    $target === 'pratica'
                        ? DB::connection(config('unico-core.connection'))->table('pratiches')->where('id', $practice->id)->update([$field => $values[0], 'updated_at' => now()])
                        : DB::connection(config('unico-core.connection'))->table('clients')->where('id', $client->id)->update([$field => $values[0], 'updated_at' => now()]);
                }

                $rows[] = ['pratica_id' => (int) $practice->id, 'codice_pratica' => $practice->codice_pratica, 'target' => $target, 'field' => $field, 'value' => implode(' | ', $values), 'action' => $action, 'documents' => count($items)];
            }
        }

        $this->cleanup();

        return $rows;
    }

    /** Il campo ha già un valore: una data, un testo non vuoto o un numero diverso da zero. */
    private function isFilled(mixed $value): bool
    {
        return match (true) {
            $value === null || $value === '' => false,
            is_numeric($value) => (float) $value !== 0.0,
            default => true,
        };
    }

    /** Solo i documenti attivi: le vecchie versioni (rinnovate o sostituite) non si leggono. */
    private function hasSupersedeColumns(): bool
    {
        $schema = Schema::connection((new Document)->getConnectionName());

        return $schema->hasColumn('documents', 'replaced_by_id') && $schema->hasColumn('documents', 'renewed_by_id');
    }

    /** @return Collection<int, object> */
    private function practicesInProgress(?int $only)
    {
        return DB::connection(config('unico-core.connection'))->table('pratiches as p')
            ->leftJoin('pratiches_statos as s', 's.stato_pratica', '=', 'p.stato_pratica')
            ->whereNotNull('p.approved_at')->whereNull('p.erogated_at')->whereNull('p.rejected_at')
            ->where(fn ($query) => $query->whereNull('s.isrejected')->orWhere('s.isrejected', 0))
            ->where(fn ($query) => $query->whereNull('s.isestingued')->orWhere('s.isestingued', 0))
            ->when($only, fn ($query) => $query->where('p.id', $only))
            ->orderBy('p.id')
            ->get(['p.id', 'p.codice_pratica', 'p.codice_fiscale', 'p.cognome_cliente', 'p.rata', 'p.nrate', 'p.amount']);
    }

    /** Il cliente della pratica: quello con lo stesso codice fiscale, se è uno solo. */
    private function clientOf(object $practice): ?Client
    {
        $taxCode = strtoupper(trim((string) $practice->codice_fiscale));

        if ($taxCode === '') {
            return null;
        }

        $clients = Client::query()->whereNull('deleted_at')->whereRaw('upper(tax_code) = ?', [$taxCode])->get(['id', 'company_id', 'birth_date', 'salary_quote', 'employer_id']);

        return $clients->count() === 1 ? $clients->first() : null;
    }

    /** Il datore («partita IVA|nome»): se non esiste in clients lo crea come azienda, poi lo collega al cliente. */
    private function assignEmployer(Client $client, string $employer): void
    {
        [$number, $name] = explode('|', $employer, 2);
        $existing = Client::query()->whereNull('deleted_at')->where(fn ($query) => $query->where('vat_number', $number)->orWhere('tax_code', $number))->first();

        $employerId = $existing?->id ?? Client::create([
            'company_id' => $client->company_id,
            'name' => $name,
            'vat_number' => $number,
            'tax_code' => $number,
            'is_company' => true,
            'is_person' => false,
        ])->id;

        DB::connection(config('unico-core.connection'))->table('clients')->where('id', $client->id)->update(['employer_id' => $employerId, 'updated_at' => now()]);
    }

    private function download(Document $document): ?string
    {
        $client = new SharePointClient($document->app_drive_id);
        $zipEntry = str_contains((string) $document->app_id, '#') ? explode('#', (string) $document->app_id, 2) : null;
        $temp = tempnam(sys_get_temp_dir(), 'prd');

        try {
            if ($zipEntry === null) {
                $client->downloadTo($document->app_id, $temp);
                $bytes = (string) file_get_contents($temp);
            } else {
                if ($this->zipId !== $zipEntry[0]) {
                    $this->cleanup();
                    $this->zipPath = tempnam(sys_get_temp_dir(), 'prz');
                    $client->downloadTo($zipEntry[0], $this->zipPath);
                    $this->zipId = $zipEntry[0];
                }

                $zip = new ZipArchive;
                $bytes = $zip->open($this->zipPath) === true ? (string) $zip->getFromName($zipEntry[1]) : '';
                $zip->close();
            }
        } finally {
            @unlink($temp);
        }

        return $bytes === '' ? null : ((new PdfTextExtractor(200, false))->extract($bytes)['text'] ?? null);
    }

    private function cleanup(): void
    {
        if ($this->zipPath !== null) {
            @unlink($this->zipPath);
        }

        $this->zipId = $this->zipPath = null;
    }
}
