<?php

namespace App\Services\SharePoint;

use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentType;
use Illuminate\Support\Facades\DB;
use Throwable;
use Unico\Core\Documents\PdfTextExtractor;
use Unico\Core\Enums\DocumentStatus;
use ZipArchive;

/**
 * Importa in documents i file della raccolta MediaAiSync: una cartella per cliente, chiamata «CF o P.IVA - SCxxxxxx - Nome»,
 * con i file nella radice e in sottocartelle di pratica (QTnnnnn). Il cliente si riconosce da CF o P.IVA su clients.
 */
class ClientMediaImporter
{
    /** @var array<string, array{id: string, company_id: ?string, tax_code: string}>|null */
    private ?array $practices = null;

    /** @var array<string, ?string> testo dei fascicoli trovati dentro uno ZIP, per id dell'entry (null = scansione senza testo) */
    private array $entryText = [];

    private const MAX_URL_LENGTH = 255;

    private const FOLDER_PATTERN = '/^\s*([A-Za-z0-9]+)\s*-\s*(SC\d+)\s*-\s*(.+?)\s*$/u';

    public function __construct(private readonly DocumentClassifier $classifier) {}

    /**
     * I file nelle sottocartelle di pratica (QTnnnnn) si collegano alla pratica, se esiste e il suo codice fiscale è quello del cliente;
     * gli altri al cliente. In dry-run ogni file riporta anche il tipo atteso dal solo nome (regex dei tipi, senza AI) e se il proprietario
     * ha già un documento di quel tipo.
     *
     * @return list<array{folder: string, path: string, client_id: ?string, owner: ?string, action: string, error: ?string, document_type: ?string, type_check: ?string}>
     */
    public function run(bool $commit, ?SharePointClient $client = null): array
    {
        $client ??= app(SharePointClient::class, ['driveId' => config('sharepoint_import.client_media.drive_id')]);
        $driveId = $client->driveId();
        $clients = $this->clientsByTaxIdentifier();
        $daClassificareId = DocumentType::where('code', 'DA_CLASSIFICARE')->value('id');
        $rows = [];

        foreach ($client->children(config('sharepoint_import.client_media.folder_id')) as $folder) {
            if (! isset($folder['folder'])) {
                continue;
            }

            $parsed = $this->parseFolder($folder['name']);

            if ($parsed === null) {
                $rows[] = $this->row($folder['name'], '', null, null, 'skipped_folder_name');

                continue;
            }

            $matches = $clients[$parsed['identifier']] ?? [];

            if (count($matches) !== 1) {
                $rows[] = $this->row($folder['name'], '', null, null, $matches === [] ? 'skipped_no_client' : 'skipped_ambiguous_client');

                continue;
            }

            $typesByOwner = [];

            foreach ($this->canonicalFiles($client, $folder['id']) as [$file, $isCanonical]) {
                $unitsOfFile = $isCanonical ? $this->expandZip($client, $file) : null;

                if ($unitsOfFile !== null) {
                    $rows[] = $this->row($folder['name'], $file->path, $matches[0]['id'], null, $unitsOfFile === [] ? 'zip_exists' : 'zip_expanded');
                }

                foreach ($unitsOfFile ?? [$file] as $unit) {
                    $rows[] = $this->processFile($client, $unit, $isCanonical, $matches[0], $parsed, $folder['name'], $driveId, $daClassificareId, $commit, $typesByOwner);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array{id: string, company_id: ?string}  $client
     * @param  array{identifier: string, sc_code: string, name: string}  $parsed
     * @param  array<string, array<int, string>>  $typesByOwner
     * @return array{folder: string, path: string, client_id: ?string, owner: ?string, action: string, error: ?string, document_type: ?string, type_check: ?string}
     */
    private function processFile(SharePointClient $source, SharePointFile $file, bool $isCanonical, array $client, array $parsed, string $folderName, string $driveId, ?int $daClassificareId, bool $commit, array &$typesByOwner): array
    {
        $error = null;
        $target = $this->targetFor($file, $client, $parsed['identifier']);

        try {
            $fascicolo = $isCanonical && $this->isFascicolo($file) ? $this->fascicoloContents($source, $file) : null;
            $action = match (true) {
                ! $isCanonical => 'duplicate_content',
                $fascicolo !== null && $fascicolo['scanned'] => 'skipped_scanned_fascicolo',
                default => $this->store($file, $target, $parsed, $driveId, $daClassificareId, $commit, $fascicolo['contains'] ?? null),
            };
        } catch (Throwable $e) {
            $action = 'error';
            $error = $e->getMessage();
        }

        $typesOfOwner = ! $commit && $isCanonical ? $typesByOwner[$target['type'].':'.$target['id']] ??= $this->documentStatusesByType($target['type'], $target['id']) : [];
        [$typeName, $typeCheck] = ! $commit && $isCanonical ? $this->checkTypeByName($file, $typesOfOwner) : [null, null];

        return $this->row($folderName, $file->path, $client['id'], $target['type'].':'.$target['id'], $action, $error, $typeName, $typeCheck);
    }

    /**
     * I documenti contenuti in uno ZIP (un file per entry, senza cartelle, file nascosti e ZIP annidati), una lista vuota se lo ZIP è già stato aperto,
     * oppure null se il file non è uno ZIP leggibile con documenti dentro: allora resta un documento unico. Ogni entry ha id «{id zip}#{nome entry}» e percorso «{percorso zip}!/{entry}».
     *
     * @return list<SharePointFile>|null
     */
    private function expandZip(SharePointClient $client, SharePointFile $file): ?array
    {
        if (strtolower(pathinfo($file->name, PATHINFO_EXTENSION)) !== 'zip') {
            return null;
        }

        // Già aperto in una scansione precedente: non si riscarica ogni notte.
        if (Document::withTrashed()->where('source_app', 'sharepoint')->where('app_id', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $file->id).'#%')->exists()) {
            return [];
        }

        $temp = tempnam(sys_get_temp_dir(), 'ssz');

        try {
            $client->downloadTo($file->id, $temp);
            $zip = new ZipArchive;

            if ($zip->open($temp) !== true) {
                return null;
            }

            $units = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = (string) ($zip->statIndex($i)['name'] ?? '');
                $base = basename($entry);

                if ($entry === '' || str_ends_with($entry, '/') || str_starts_with($base, '.') || str_contains($entry, '__MACOSX') || strtolower(pathinfo($base, PATHINFO_EXTENSION)) === 'zip') {
                    continue;
                }

                if (strtolower(pathinfo($base, PATHINFO_EXTENSION)) === 'pdf' && preg_match('/fascicolo/i', $base) === 1) {
                    $this->entryText[$file->id.'#'.$entry] = (new PdfTextExtractor(200, false))->extract((string) $zip->getFromIndex($i))['text'] ?? null;
                }

                $units[] = new SharePointFile(
                    id: $file->id.'#'.$entry,
                    name: $base,
                    path: $file->path.'!/'.$entry,
                    etag: $file->etag,
                    webUrl: $file->webUrl,
                    size: (int) ($zip->statIndex($i)['size'] ?? 0),
                    modifiedAt: $file->modifiedAt,
                );
            }

            $zip->close();

            return $units === [] ? null : $units;
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($temp);
        }
    }

    /** @return array{identifier: string, sc_code: string, name: string}|null */
    public function parseFolder(string $folderName): ?array
    {
        if (preg_match(self::FOLDER_PATTERN, $folderName, $m) !== 1) {
            return null;
        }

        return ['identifier' => strtoupper($m[1]), 'sc_code' => $m[2], 'name' => $m[3]];
    }

    /**
     * I file del cliente, ciascuno con l'indicazione se è la copia da importare. Lo stesso contenuto caricato in più posti
     * (radice e sottocartella di pratica) si importa una volta sola, dalla posizione più profonda.
     *
     * @return list<array{0: SharePointFile, 1: bool}>
     */
    private function canonicalFiles(SharePointClient $client, string $folderId): array
    {
        $files = collect(iterator_to_array($client->files($folderId), false))
            ->sortByDesc(fn (SharePointFile $file) => [substr_count($file->path, '/'), $file->path])
            ->values();
        $seen = [];
        $result = [];

        foreach ($files as $file) {
            $isCanonical = $file->contentHash === null || ! isset($seen[$file->contentHash]);

            if ($file->contentHash !== null) {
                $seen[$file->contentHash] = true;
            }

            $result[] = [$file, $isCanonical];
        }

        return $result;
    }

    /**
     * Proprietario del documento: la pratica della sottocartella QTnnnnn, se esiste e appartiene allo stesso cliente (stesso codice fiscale
     * o P.IVA della cartella); altrimenti il cliente.
     *
     * @param  array{id: string, company_id: ?string}  $client
     * @return array{type: string, id: string, company_id: ?string}
     */
    private function targetFor(SharePointFile $file, array $client, string $identifier): array
    {
        $segments = explode('/', $file->path);

        if (count($segments) > 1 && preg_match('/^QT\d+$/i', $segments[0]) === 1) {
            $practice = $this->practices()[strtoupper($segments[0])] ?? null;

            if ($practice !== null && $practice['tax_code'] === $identifier) {
                return ['type' => 'pratica', 'id' => $practice['id'], 'company_id' => $practice['company_id'] ?? $client['company_id']];
            }
        }

        return ['type' => 'client', 'id' => $client['id'], 'company_id' => $client['company_id']];
    }

    /** @return array<string, array{id: string, company_id: ?string, tax_code: string}> */
    private function practices(): array
    {
        return $this->practices ??= DB::connection(config('unico-core.connection'))->table('pratiches')
            ->whereNotNull('codice_pratica')
            ->get(['id', 'company_id', 'codice_pratica', 'codice_fiscale'])
            ->mapWithKeys(fn ($row) => [strtoupper(trim((string) $row->codice_pratica)) => [
                'id' => (string) $row->id,
                'company_id' => $row->company_id !== null ? (string) $row->company_id : null,
                'tax_code' => strtoupper(trim((string) $row->codice_fiscale)),
            ]])
            ->all();
    }

    /**
     * @param  array{type: string, id: string, company_id: ?string}  $owner
     * @param  array{identifier: string, sc_code: string, name: string}  $parsed
     */
    private function store(SharePointFile $file, array $owner, array $parsed, string $driveId, ?int $daClassificareId, bool $commit, ?array $contains = null): string
    {
        $exists = Document::withTrashed()
            ->where('source_app', 'sharepoint')
            ->where('app_id', $file->id)
            ->exists();

        if ($exists) {
            return 'exists';
        }

        if ($this->existsByName($file, $owner['type'], $owner['id'], $driveId)) {
            return 'exists_by_name';
        }

        if (! $commit) {
            return 'dry_run';
        }

        $segments = explode('/', $file->path);
        $hits = $this->classifier->matchByName($file->path);
        $typeId = $hits->count() === 1 ? $hits->first()->id : $daClassificareId;

        Document::create([
            'company_id' => $owner['company_id'],
            'documentable_type' => $owner['type'],
            'documentable_id' => $owner['id'],
            'document_type_id' => $typeId,
            'name' => $file->name,
            'document_url' => $file->webUrl !== null && strlen($file->webUrl) <= self::MAX_URL_LENGTH ? $file->webUrl : null,
            'status' => DocumentStatus::UPLOADED->value,
            'sync_status' => 'synced',
            'source_app' => 'sharepoint',
            'app_id' => $file->id,
            'app_drive_id' => $driveId,
            'app_etag' => $file->etag,
            'emitted_at' => $file->modifiedAt,
            'metadata' => [
                'path' => $file->path,
                'web_url' => $file->webUrl,
                'raccolta' => config('sharepoint_import.client_media.raccolta'),
                'sc_code' => $parsed['sc_code'],
                'practice_code' => count($segments) > 1 && preg_match('/^QT\d+$/i', $segments[0]) === 1 ? strtoupper($segments[0]) : null,
                'content_hash' => $file->contentHash,
                'zip_entry' => str_contains($file->path, '!/') ? substr($file->path, strpos($file->path, '!/') + 2) : null,
                'classification_source' => $typeId !== $daClassificareId ? 'rule' : null,
                'contains' => $contains,
                'needs_review' => $typeId === $daClassificareId,
            ],
        ]);

        return 'created';
    }

    private function isFascicolo(SharePointFile $file): bool
    {
        return strtolower(pathinfo($file->name, PATHINFO_EXTENSION)) === 'pdf' && preg_match('/fascicolo/i', $file->name) === 1;
    }

    /**
     * Un fascicolo raccoglie più documenti: se il PDF non ha testo (scansione) si ignora, altrimenti le regex dei tipi sul testo
     * dicono che cosa contiene.
     *
     * @return array{scanned: bool, contains: list<string>}
     */
    private function fascicoloContents(SharePointClient $client, SharePointFile $file): array
    {
        if (array_key_exists($file->id, $this->entryText)) {
            $text = $this->entryText[$file->id];
        } else {
            $temp = tempnam(sys_get_temp_dir(), 'ssf');

            try {
                $client->downloadTo($file->id, $temp);
                $text = (new PdfTextExtractor(200, false))->extract((string) file_get_contents($temp))['text'] ?? null;
            } finally {
                @unlink($temp);
            }
        }

        if ($text === null) {
            return ['scanned' => true, 'contains' => []];
        }

        $contains = $this->classifier->matchText($text)
            ->reject(fn ($type) => preg_match('/fascicolo|da classificare|^varie/i', (string) $type->name) === 1)
            ->pluck('name')->map(fn ($name) => (string) $name)->take(20)->values()->all();

        return ['scanned' => false, 'contains' => $contains];
    }

    /** Stesso proprietario e stesso nome file di un documento già classificato che non viene da questa raccolta (anche eliminato): il file è già noto. */
    private function existsByName(SharePointFile $file, string $ownerType, string $ownerId, string $driveId): bool
    {
        return Document::withTrashed()
            ->where('documentable_type', $ownerType)
            ->where('documentable_id', $ownerId)
            ->where('name', $file->name)
            ->whereNotNull('document_type_id')
            ->where(fn ($query) => $query->whereNull('app_drive_id')->orWhere('app_drive_id', '!=', $driveId))
            ->exists();
    }

    /**
     * Clienti non cancellati per CF e P.IVA maiuscoli; una chiave con più clienti è ambigua e non si abbina.
     *
     * @return array<string, list<array{id: string, company_id: ?string}>>
     */
    private function clientsByTaxIdentifier(): array
    {
        $index = [];

        foreach (Client::query()->whereNull('deleted_at')->get(['id', 'company_id', 'tax_code', 'vat_number']) as $client) {
            $owner = ['id' => (string) $client->id, 'company_id' => $client->company_id !== null ? (string) $client->company_id : null];

            foreach (array_unique(array_filter([strtoupper(trim((string) $client->vat_number)), strtoupper(trim((string) $client->tax_code))])) as $identifier) {
                $index[$identifier][] = $owner;
            }
        }

        return $index;
    }

    /**
     * Stato dei documenti del proprietario per tipo (ha già un record del tipo, per esempio «richiesto» in attesa del file).
     *
     * @return array<int, string>
     */
    private function documentStatusesByType(string $ownerType, string $ownerId): array
    {
        return Document::where('documentable_type', $ownerType)
            ->where('documentable_id', $ownerId)
            ->whereNotNull('document_type_id')
            ->toBase()
            ->pluck('status', 'document_type_id')
            ->map(fn ($status) => (string) $status)
            ->all();
    }

    /**
     * Tipo atteso dal solo nome del file (regex dei tipi, senza AI) e riscontro sul proprietario: type_present_{stato}, type_missing,
     * type_ambiguous o type_unknown.
     *
     * @param  array<int, string>  $statusesByType
     * @return array{0: ?string, 1: string}
     */
    private function checkTypeByName(SharePointFile $file, array $statusesByType): array
    {
        $hits = $this->classifier->matchByName($file->name);

        if ($hits->isEmpty()) {
            return [null, 'type_unknown'];
        }

        if ($hits->count() > 1) {
            return [$hits->pluck('name')->implode(' | '), 'type_ambiguous'];
        }

        $type = $hits->first();

        return [(string) $type->name, isset($statusesByType[$type->id]) ? 'type_present_'.$statusesByType[$type->id] : 'type_missing'];
    }

    /** @return array{folder: string, path: string, client_id: ?string, owner: ?string, action: string, error: ?string, document_type: ?string, type_check: ?string} */
    private function row(string $folder, string $path, ?string $clientId, ?string $owner, string $action, ?string $error = null, ?string $documentType = null, ?string $typeCheck = null): array
    {
        return ['folder' => $folder, 'path' => $path, 'client_id' => $clientId, 'owner' => $owner, 'action' => $action, 'error' => $error, 'document_type' => $documentType, 'type_check' => $typeCheck];
    }
}
