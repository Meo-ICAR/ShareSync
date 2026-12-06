<?php

namespace App\Console\Commands;

use App\Services\SharePoint\PracticeDocumentReader;
use Illuminate\Console\Command;

class ReadSharePointPracticeDocuments extends Command
{
    protected $signature = 'sharepoint:read-practice-documents
                            {--commit : Scrive i campi su pratiches e clients (altrimenti dry-run)}
                            {--pratica= : Solo questa pratica (id)}';

    protected $description = 'Legge con le regex i PDF delle pratiche in lavorazione (deliberate, non erogate) e compila i campi vuoti di pratiches e clients';

    public function handle(PracticeDocumentReader $reader): int
    {
        $commit = (bool) $this->option('commit');
        $this->info($commit ? 'SCRITTURA' : 'DRY-RUN');

        $rows = $reader->run($commit, onlyPractice: $this->option('pratica') ? (int) $this->option('pratica') : null);

        $path = storage_path('app/sharepoint-practice-read-'.now()->format('Ymd-His').'.csv');
        $handle = fopen($path, 'w');
        fputcsv($handle, ['pratica_id', 'codice_pratica', 'target', 'field', 'value', 'action', 'documents'], escape: '\\');
        foreach ($rows as $row) {
            fputcsv($handle, array_values($row), escape: '\\');
        }
        fclose($handle);

        $this->table(['campo', 'azione', 'n'], collect($rows)->groupBy(fn ($row) => $row['target'].'.'.$row['field'].'|'.$row['action'])->map(fn ($group, $key) => [...explode('|', $key), $group->count()])->values()->all());
        $this->line("Report: {$path}");

        return self::SUCCESS;
    }
}
