<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Fornitori;
use App\Services\SharePoint\AiClassifier;
use App\Services\SharePoint\DocumentImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DocumentImporterTest extends TestCase
{
    use RefreshDatabase;

    private Fornitori $fornitore;

    private string $f1Url = 'u1';

    private string $f1Modified = '2026-03-10T08:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sharepoint.drive_id' => 'D',
            'services.sharepoint.tenant_id' => 't',
        ]);

        DocumentType::unguarded(function () {
            DocumentType::create(['id' => 1, 'name' => 'Casellario Giudiziale', 'regex' => '/casellario|giudiz/i']);
            DocumentType::create(['id' => 2, 'name' => 'Carichi Pendenti', 'regex' => '/carichi.*pendenti/i']);
            DocumentType::create(['id' => 3, 'name' => 'Visura Camerale', 'regex' => '/visura/i', 'is_monitored' => true, 'duration' => 6, 'duration_unit' => 'months']);
        });

        $this->fornitore = Fornitori::unguarded(fn () => Fornitori::create([
            'nome' => 'ROSSI MARIO',
            'company_id' => 1,
        ]));

        $this->app->instance(AiClassifier::class, new class implements AiClassifier
        {
            public function classify(string $path, array $candidates): array
            {
                return [
                    ['document_type_id' => 1, 'confidence' => 95],
                    ['document_type_id' => 2, 'confidence' => 92],
                ];
            }
        });

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok']),
            'graph.microsoft.com/v1.0/drives/D/items/root/children*' => Http::response(['value' => [
                ['id' => 'R', 'name' => '1 - COLLABORATORI ATTIVI', 'folder' => ['childCount' => 3]],
            ]]),
            'graph.microsoft.com/v1.0/drives/D/items/R/children*' => Http::response(['value' => [
                ['id' => 'c1', 'name' => 'Rossi Mario', 'folder' => ['childCount' => 3]],
                ['id' => 'c2', 'name' => 'Sconosciuto Tizio', 'folder' => ['childCount' => 1]],
                ['id' => 'loose', 'name' => 'readme.pdf', 'file' => [], 'size' => 1, 'eTag' => 'e0', 'webUrl' => 'u0'],
            ]]),
            'graph.microsoft.com/v1.0/drives/D/items/c1/children*' => fn () => Http::response(['value' => [
                ['id' => 'f1', 'name' => 'Visura Camerale 2026.pdf', 'file' => [], 'size' => 10, 'eTag' => 'e1', 'webUrl' => $this->f1Url, 'lastModifiedDateTime' => $this->f1Modified],
                ['id' => 'f2', 'name' => 'Casellar. Giudiz. e Carichi pendenti.pdf', 'file' => [], 'size' => 20, 'eTag' => 'e2', 'webUrl' => 'u2'],
            ]]),
            'graph.microsoft.com/v1.0/drives/D/items/c2/children*' => Http::response(['value' => [
                ['id' => 'f3', 'name' => 'x.pdf', 'file' => [], 'size' => 5, 'eTag' => 'e3', 'webUrl' => 'u3'],
            ]]),
        ]);
    }

    private function importer(): DocumentImporter
    {
        return app(DocumentImporter::class);
    }

    public function test_dry_run_writes_nothing_but_reports_everything(): void
    {
        $rows = $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: false);

        $this->assertSame(0, Document::count());
        $actions = array_count_values(array_column($rows, 'action'));
        $this->assertSame(3, $actions['dry_run']);          // f1 (1 tipo) + f2 (2 tipi)
        $this->assertSame(1, $actions['skipped_no_fornitore']);
        $this->assertSame(1, $actions['skipped_outside_collaborator']);
    }

    public function test_commit_creates_one_record_per_file_and_type(): void
    {
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $this->assertSame(3, Document::count());

        $doc = Document::where('app_id', 'f1')->first();
        $this->assertSame('fornitore', $doc->documentable_type);
        $this->assertEquals($this->fornitore->id, $doc->documentable_id);
        $this->assertEquals(1, $doc->company_id);
        $this->assertSame(3, $doc->document_type_id);
        $this->assertSame('sharepoint', $doc->source_app);
        $this->assertSame('synced', $doc->sync_status);
        $this->assertSame('D', $doc->app_drive_id);
        $this->assertSame('e1', $doc->app_etag);
        $this->assertSame('u1', $doc->document_url);
        $this->assertSame('Visura Camerale 2026.pdf', $doc->name);
        $this->assertSame('Rossi Mario/Visura Camerale 2026.pdf', $doc->metadata['path']);
        $this->assertSame('exact', $doc->metadata['match']);

        $this->assertEqualsCanonicalizing(
            [1, 2],
            Document::where('app_id', 'f2')->pluck('document_type_id')->all()
        );
    }

    public function test_rerun_is_idempotent_even_for_soft_deleted_rows(): void
    {
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);
        Document::where('app_id', 'f1')->first()->delete();

        $rows = $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $this->assertSame(2, Document::count());
        $this->assertSame(1, Document::onlyTrashed()->count());
        $this->assertSame(3, array_count_values(array_column($rows, 'action'))['exists']);
    }

    private function localRecord(): Document
    {
        return Document::unguarded(fn () => Document::create([
            'documentable_type' => 'fornitore',
            'documentable_id' => (string) $this->fornitore->id,
            'document_type_id' => 1,
            'name' => 'Attestato ricevuto dalla segreteria',
            'status' => 'caricato',
            'source_app' => 'local',
            'sync_status' => 'local',
            'emitted_at' => '2026-02-01',
        ]));
    }

    public function test_file_on_sharepoint_is_linked_to_the_local_record_of_a_configured_type(): void
    {
        config(['sharepoint_import.link_local_types' => ['Casellario Giudiziale']]);
        $local = $this->localRecord();

        $rows = $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $local->refresh();
        $this->assertSame('f2', $local->app_id);
        $this->assertSame('sharepoint', $local->source_app);
        $this->assertSame('synced', $local->sync_status);
        $this->assertSame('e2', $local->app_etag);
        $this->assertSame('caricato', $local->status->value, 'lo stato del documento non cambia');
        $this->assertSame('2026-02-01', $local->emitted_at->toDateString(), 'la data di emissione registrata resta');
        $this->assertTrue($local->metadata['linked_from_local']);
        $this->assertSame('Rossi Mario/Casellar. Giudiz. e Carichi pendenti.pdf', $local->metadata['path']);
        $this->assertSame(1, Document::where('document_type_id', 1)->count(), 'nessun secondo record per il tipo');
        $this->assertSame(1, array_count_values(array_column($rows, 'action'))['linked']);

        $again = $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);
        $this->assertSame(3, Document::count());
        $this->assertArrayNotHasKey('linked', array_count_values(array_column($again, 'action')));
    }

    public function test_local_record_of_a_type_not_configured_is_left_alone(): void
    {
        config(['sharepoint_import.link_local_types' => []]);
        $local = $this->localRecord();

        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $this->assertSame('local', $local->fresh()->sync_status);
        $this->assertNull($local->fresh()->app_id);
        $this->assertSame(2, Document::where('document_type_id', 1)->count());
    }

    public function test_existing_unrelated_documents_are_untouched(): void
    {
        $old = Document::create(['documentable_type' => 'fornitore', 'documentable_id' => 'x', 'name' => 'vecchio']);

        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $this->assertSame('vecchio', $old->fresh()->name);
        $this->assertSame('local', $old->fresh()->source_app);
    }

    public function test_rerun_links_previously_untyped_rows_instead_of_duplicating(): void
    {
        $this->app->instance(AiClassifier::class, new class implements AiClassifier
        {
            public function classify(string $path, array $candidates): array
            {
                return [];
            }
        });
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);
        $this->assertSame(1, Document::where('app_id', 'f2')->whereNull('document_type_id')->count());

        $this->app->instance(AiClassifier::class, new class implements AiClassifier
        {
            public function classify(string $path, array $candidates): array
            {
                return [
                    ['document_type_id' => 1, 'confidence' => 95],
                    ['document_type_id' => 2, 'confidence' => 92],
                ];
            }
        });
        $rows = $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $f2 = Document::where('app_id', 'f2')->get();
        $this->assertCount(2, $f2);
        $this->assertSame(0, $f2->whereNull('document_type_id')->count());
        $this->assertSame(3, Document::count());
        $actions = array_count_values(array_column(array_filter($rows, fn ($r) => str_ends_with($r['path'], 'pendenti.pdf')), 'action'));
        $this->assertSame(['updated' => 1, 'created' => 1], $actions);
    }

    public function test_rerun_does_not_duplicate_rows_whose_type_was_assigned_after_import(): void
    {
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);
        Document::where('app_id', 'f2')->update(['document_type_id' => 2]);
        $this->app->instance(AiClassifier::class, new class implements AiClassifier
        {
            public function classify(string $path, array $candidates): array
            {
                return [];
            }
        });

        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $this->assertSame(1, Document::where('app_id', 'f1')->count());
        $this->assertSame(2, Document::where('app_id', 'f2')->count());
        $this->assertSame(0, Document::where('app_id', 'f2')->whereNull('document_type_id')->count());
    }

    public function test_url_longer_than_column_is_kept_in_metadata_and_document_url_left_null(): void
    {
        $long = 'https://sp/'.str_repeat('a', 300);
        $this->f1Url = $long;

        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $doc = Document::where('app_id', 'f1')->first();
        $this->assertNull($doc->document_url);
        $this->assertSame($long, $doc->metadata['web_url']);
    }

    public function test_short_url_is_stored_in_document_url_and_metadata(): void
    {
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $doc = Document::where('app_id', 'f1')->first();
        $this->assertSame('u1', $doc->document_url);
        $this->assertSame('u1', $doc->metadata['web_url']);
    }

    public function test_a_failing_row_is_reported_and_does_not_stop_the_import(): void
    {
        Document::creating(function (Document $d) {
            if ($d->app_id === 'f1') {
                throw new \RuntimeException('boom');
            }
        });

        try {
            $rows = $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);
        } finally {
            Document::flushEventListeners();
        }

        $errors = array_values(array_filter($rows, fn ($r) => $r['action'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertFalse(Document::where('app_id', 'f1')->exists());
        $this->assertStringContainsString('boom', $errors[0]['error']);
        $this->assertSame(2, Document::where('app_id', 'f2')->count());
    }

    public function test_emitted_at_is_file_date_and_expires_at_follows_document_type_duration(): void
    {
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $visura = Document::where('app_id', 'f1')->first();
        $this->assertSame('2026-03-10', $visura->emitted_at->toDateString());
        $this->assertSame('2026-09-10', $visura->expires_at->toDateString());

        $casellario = Document::where('app_id', 'f2')->where('document_type_id', 1)->first();
        $this->assertNull($casellario->expires_at);
    }

    public function test_older_documents_of_same_type_are_soft_deleted_at_next_emission_date(): void
    {
        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);
        $this->assertSame(0, Document::onlyTrashed()->count());

        $this->f1Modified = '2026-06-01T08:00:00Z';
        $this->app->instance(AiClassifier::class, new class implements AiClassifier
        {
            public function classify(string $path, array $candidates): array
            {
                return [['document_type_id' => 3, 'confidence' => 95]];
            }
        });
        Document::unguarded(fn () => Document::create([
            'documentable_type' => 'fornitore',
            'documentable_id' => $this->fornitore->id,
            'document_type_id' => 3,
            'name' => 'Visura nuova.pdf',
            'source_app' => 'sharepoint',
            'app_id' => 'newer',
            'emitted_at' => '2026-05-01',
        ]));

        $this->importer()->run('1 - COLLABORATORI ATTIVI', commit: true);

        $old = Document::withTrashed()->where('app_id', 'f1')->first();
        $this->assertSame('2026-05-01', $old->deleted_at->toDateString());
        $this->assertNull(Document::where('app_id', 'newer')->first()->deleted_at);
    }

    public function test_missing_root_folder_throws(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->importer()->run('Cartella Inesistente', commit: false);
    }

    public function test_command_defaults_to_dry_run_and_writes_csv(): void
    {
        $this->artisan('sharepoint:import-documents')
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();

        $this->assertSame(0, Document::count());
        $csv = glob(storage_path('app/sharepoint-import-*.csv'));
        $this->assertNotEmpty($csv);
        array_map('unlink', $csv);
    }
}
