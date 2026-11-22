<?php

namespace App\Console\Commands;

use App\Services\SharePoint\SharePointClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;
use Unico\Core\Documents\Contracts\DocumentReader;
use Unico\Core\Documents\ExtractionApplier;
use Unico\Core\Models\Document;

class ReadSharePointDocuments extends Command
{
    protected $signature = 'sharepoint:read-documents
                            {--commit : Legge con il lettore del core e scrive su documents/fornitori (altrimenti elenca soltanto)}
                            {--fornitore= : Solo i documenti di questo fornitore (id)}
                            {--kind= : Solo i documenti di questo profilo (es. casellario, titolo_studio)}
                            {--limit=20 : Massimo di documenti letti per esecuzione}';

    protected $description = 'Legge i documenti attivi importati da SharePoint non ancora letti (PDF: markitdown, pdftotext, OCR, poi AI) e ne porta i dati su documento e produttore; salta le vecchie versioni (renewed_by, renewed_by_id o replaced_by_id valorizzati)';

    /** Profili che ExtractionApplier sa applicare (le identità sono PDF con più documenti e non si applicano). */
    private const KINDS = ['attestato_formazione', 'dichiarazione_onorabilita', 'casellario', 'contratto_agenzia', 'enasarco', 'visura_impresa', 'titolo_studio', 'certificato_residenza', 'campagna_lead'];

    public function handle(DocumentReader $reader, ExtractionApplier $applier): int
    {
        $commit = (bool) $this->option('commit');

        $documents = Document::query()
            ->where('documentable_type', 'fornitore')
            ->whereNotNull('app_drive_id')
            // Solo i documenti attivi: le vecchie versioni, già rinnovate o sostituite, non si leggono (costo dell'AI e dati superati).
            ->whereNull('renewed_by')
            ->whereNull('renewed_by_id')
            ->whereNull('replaced_by_id')
            ->whereHas('documentType', fn ($q) => $q->whereIn('ai_kind', $this->option('kind') ? [$this->option('kind')] : self::KINDS))
            ->whereDoesntHave('analyses', fn ($q) => $q->where('kind', 'extraction'))
            ->when($this->option('fornitore'), fn ($q, $id) => $q->where('documentable_id', $id))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $this->info(($commit ? 'LETTURA' : 'DRY-RUN').': '.$documents->count().' documenti da leggere');

        if (! $commit || ! $reader->enabled()) {
            foreach ($documents as $document) {
                $this->line("#{$document->id} {$document->name} ({$document->documentType?->ai_kind})");
            }

            return $reader->enabled() ? self::SUCCESS : self::FAILURE;
        }

        $client = new SharePointClient($documents->first()?->app_drive_id);
        $root = (string) config('sharepoint_import.root');
        $done = 0;

        foreach ($documents as $document) {
            $kind = $document->documentType->ai_kind;
            $path = $document->metadata['path'] ?? null;

            try {
                $bytes = $path === null ? null : $this->download($client, $root, $path);

                if ($bytes === self::MISSING) {
                    // Il file non c'è più su SharePoint: si segna come da rivedere, così non rientra a ogni giro.
                    $this->markMissing($document);
                    $this->warn("#{$document->id} file non trovato su SharePoint");

                    continue;
                }

                $fields = $bytes === null ? null : $reader->read($kind, 'application/pdf', $bytes);
            } catch (Throwable $e) {
                // Mai messaggi o contenuti: possono contenere dati personali.
                $this->warn("#{$document->id} errore ".$e::class);

                continue;
            }

            if ($fields === null) {
                $this->warn("#{$document->id} nessun dato letto");

                continue;
            }

            // Consumo di tutte le chiamate della lettura (Haiku sul testo ed eventuale Sonnet in visione): il core le somma, ognuna al suo prezzo.
            $usage = $reader->lastUsage();
            $calls = $reader->lastCalls();

            // Regole locali e cache non usano l'AI: nessun consumo.
            $local = in_array($fields['_source'] ?? null, ['rules', 'cache'], true);

            $analysis = $document->analyses()->create([
                'kind' => 'extraction', 'outcome' => 'passed', 'result' => ['fields' => $fields, 'api_calls' => $calls],
                'operator_type' => $local ? 'procedural' : 'ai', 'operator_label' => $local ? $fields['_source'] : 'ai.'.($usage['model'] ?? 'reader'),
                'ai_model' => $usage['model'] ?? null,
                'ai_input_tokens' => array_sum(array_column($calls, 'input_tokens')),
                'ai_output_tokens' => array_sum(array_column($calls, 'output_tokens')),
                'ai_cost' => $usage['cost'] ?? ($local ? 0 : null),
            ]);

            try {
                $written = $applier->apply($document);
            } catch (Throwable $e) {
                $this->warn("#{$document->id} lettura salvata ma dati non applicati (".$e::class.')');

                continue;
            }

            // Il documento non sembra della persona a cui è collegato: non si scrive nulla e si segna da rivedere.
            if ($applier->conflict !== null) {
                $analysis->update(['outcome' => 'needs_review', 'error' => $applier->conflict]);
                $this->warn("#{$document->id} da rivedere: {$applier->conflict}");
                $done++;

                continue;
            }

            $done++;
            $this->line("#{$document->id} {$kind}: ".($written === [] ? 'nessun campo nuovo' : implode(', ', $written)));
        }

        $this->info("Documenti letti: {$done}.");

        return self::SUCCESS;
    }

    private const MISSING = 'missing';

    private function markMissing(Document $document): void
    {
        $document->analyses()->create([
            'kind' => 'extraction', 'outcome' => 'needs_review', 'result' => ['fields' => null, 'missing_file' => true],
            'operator_type' => 'procedural', 'operator_label' => 'sharepoint:read-documents', 'error' => 'File non trovato su SharePoint (404)',
        ]);
    }

    private function download(SharePointClient $client, string $root, string $path): ?string
    {
        $encoded = implode('/', array_map('rawurlencode', array_merge([$root], explode('/', $path))));
        $response = Http::withToken($client->token())->withOptions(['allow_redirects' => true])
            ->get("https://graph.microsoft.com/v1.0/drives/{$client->driveId()}/root:/{$encoded}:/content");

        return $response->successful() ? $response->body() : ($response->status() === 404 ? self::MISSING : null);
    }
}
