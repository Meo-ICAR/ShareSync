<?php

namespace App\Console\Commands;

use App\Services\SharePoint\ClientMediaImporter;
use Illuminate\Console\Command;

class ImportSharePointClientMedia extends Command
{
    protected $signature = 'sharepoint:import-client-media
                            {--commit : Scrive i record su documents (altrimenti dry-run)}';

    protected $description = 'Importa in documents i file delle cartelle per cliente di MediaAiSync (docPratiche), abbinate ai clients per CF o P.IVA';

    public function handle(ClientMediaImporter $importer): int
    {
        $commit = (bool) $this->option('commit');
        $this->info($commit ? 'IMPORT' : 'DRY-RUN');

        $rows = $importer->run($commit);

        $path = storage_path('app/sharepoint-client-media-'.now()->format('Ymd-His').'.csv');
        $handle = fopen($path, 'w');
        fputcsv($handle, ['folder', 'path', 'client_id', 'owner', 'action', 'error', 'document_type', 'type_check'], escape: '\\');
        foreach ($rows as $row) {
            fputcsv($handle, array_values($row), escape: '\\');
        }
        fclose($handle);

        $this->table(['action', 'righe'], collect($rows)->countBy('action')->map(fn ($n, $a) => [$a, $n])->values()->all());
        $this->line('Collegamento dei file (pratica dalla sottocartella QT, altrimenti cliente):');
        $this->table(['proprietario', 'file'], collect($rows)->whereNotNull('owner')->countBy(fn (array $row) => explode(':', $row['owner'])[0])->map(fn ($n, $t) => [$t, $n])->values()->all());

        if (! $commit) {
            $this->line('Tipo atteso dal solo nome del file (senza AI):');
            $this->table(['controllo tipo', 'file'], collect($rows)->whereNotNull('type_check')->countBy('type_check')->sortDesc()->map(fn ($n, $c) => [$c, $n])->values()->all());
        }

        $this->line("Report: {$path}");

        return self::SUCCESS;
    }
}
