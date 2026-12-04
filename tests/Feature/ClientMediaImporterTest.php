<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentType;
use App\Services\SharePoint\ClientMediaImporter;
use App\Services\SharePoint\SharePointClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ClientMediaImporterTest extends TestCase
{
    use RefreshDatabase;

    private const DRIVE = 'MEDIA';

    private const ROOT = 'ROOT';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.sharepoint.tenant_id' => 't',
            'sharepoint_import.client_media.drive_id' => self::DRIVE,
            'sharepoint_import.client_media.folder_id' => self::ROOT,
        ]);

        $this->createClientsTable();
        $this->createPracticesTable();

        DocumentType::unguarded(fn () => DocumentType::create(['id' => 1, 'name' => 'Da classificare', 'code' => 'DA_CLASSIFICARE']));
        Client::unguarded(function () {
            Client::create(['id' => 10, 'company_id' => 1, 'name' => 'ANZIVINO MASSIMO', 'tax_code' => 'NZVMSM70A01H501X']);
            Client::create(['id' => 11, 'company_id' => 1, 'name' => 'STUDIO ADR SRL', 'vat_number' => '01169920319']);
        });

        DB::connection((new Client)->getConnectionName())->table('pratiches')->insert([
            ['id' => 500, 'company_id' => 1, 'codice_pratica' => 'QT07035', 'codice_fiscale' => 'NZVMSM70A01H501X'],
            ['id' => 501, 'company_id' => 1, 'codice_pratica' => 'QT09999', 'codice_fiscale' => 'ZZZZZZ00A00A000A'],
        ]);

        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok']),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/ROOT/children*' => Http::response(['value' => [
                ['id' => 'c1', 'name' => 'NZVMSM70A01H501X - SC004606 - ANZIVINO MASSIMO', 'folder' => ['childCount' => 3]],
                ['id' => 'c2', 'name' => '01169920319 - SC005346 - STUDIO ADR SRL', 'folder' => ['childCount' => 1]],
                ['id' => 'c3', 'name' => '00958350522 - SC000153 - SCLAVO DIAGNOSTICS INTERNATIONAL SPA', 'folder' => ['childCount' => 1]],
                ['id' => 'c4', 'name' => 'cartella senza codici', 'folder' => ['childCount' => 1]],
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/c1/children*' => Http::response(['value' => [
                $this->file('a1', 'estratto.pdf', 'H1'),
                $this->file('a2', 'cud.pdf', 'H2'),
                ['id' => 'q1', 'name' => 'QT07035', 'folder' => ['childCount' => 2]],
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/q1/children*' => Http::response(['value' => [
                $this->file('a3', 'estratto (1).pdf', 'H1'),
                $this->file('a4', 'polizza.pdf', 'H3'),
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/c2/children*' => Http::response(['value' => [
                $this->file('b1', 'visura.pdf', 'H4'),
            ]]),
        ]);
    }

    /** @return array<string, mixed> */
    private function file(string $id, string $name, string $hash): array
    {
        return ['id' => $id, 'name' => $name, 'file' => ['hashes' => ['quickXorHash' => $hash]], 'size' => 10, 'eTag' => "e-{$id}", 'webUrl' => "https://sp/{$id}"];
    }

    private function createClientsTable(): void
    {
        $schema = Schema::connection((new Client)->getConnectionName());

        if (! $schema->hasTable('clients')) {
            $schema->create('clients', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('name')->nullable();
                $table->string('tax_code')->nullable();
                $table->string('vat_number')->nullable();
                $table->timestamp('deleted_at')->nullable();
                $table->timestamps();
            });
        }
    }

    private function createPracticesTable(): void
    {
        $schema = Schema::connection((new Client)->getConnectionName());

        if (! $schema->hasTable('pratiches')) {
            $schema->create('pratiches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('codice_pratica')->nullable();
                $table->string('codice_fiscale')->nullable();
            });
        }
    }

    private function importer(): ClientMediaImporter
    {
        return app(ClientMediaImporter::class);
    }

    public function test_dry_run_reports_what_would_be_created_and_writes_nothing(): void
    {
        $rows = $this->importer()->run(commit: false);

        $this->assertSame(0, Document::count());
        $this->assertSame(
            ['dry_run' => 4, 'duplicate_content' => 1, 'skipped_no_client' => 1, 'skipped_folder_name' => 1],
            collect($rows)->countBy('action')->all()
        );
    }

    public function test_commit_links_files_to_the_client_matched_by_tax_code_or_vat_number(): void
    {
        $this->importer()->run(commit: true);

        $this->assertSame(['10' => 1, '11' => 1], Document::where('documentable_type', 'client')->get()->countBy('documentable_id')->all());
        $this->assertSame(['500' => 2], Document::where('documentable_type', 'pratica')->get()->countBy('documentable_id')->all());
        $document = Document::where('app_id', 'a4')->first();
        $this->assertSame(1, $document->document_type_id);
        $this->assertSame('sharepoint', $document->source_app);
        $this->assertSame('MEDIA', $document->app_drive_id);
        $this->assertSame('QT07035', $document->metadata['practice_code']);
        $this->assertTrue($document->metadata['needs_review']);
    }

    public function test_a_practice_folder_of_another_tax_code_or_unknown_practice_keeps_the_file_on_the_client(): void
    {
        config(['sharepoint_import.client_media.folder_id' => 'ROOT2']);
        Http::fake([
            'graph.microsoft.com/v1.0/drives/MEDIA/items/ROOT2/children*' => Http::response(['value' => [
                ['id' => 'd1', 'name' => 'NZVMSM70A01H501X - SC004606 - ANZIVINO MASSIMO', 'folder' => ['childCount' => 2]],
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/d1/children*' => Http::response(['value' => [
                ['id' => 'r1', 'name' => 'QT09999', 'folder' => ['childCount' => 1]],
                ['id' => 'r2', 'name' => 'QT00001', 'folder' => ['childCount' => 1]],
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/r1/children*' => Http::response(['value' => [$this->file('x1', 'altra.pdf', 'X1')]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/r2/children*' => Http::response(['value' => [$this->file('x2', 'ignota.pdf', 'X2')]]),
        ]);

        $this->importer()->run(commit: true);

        $this->assertSame(2, Document::where('documentable_type', 'client')->count());
        $this->assertSame(0, Document::where('documentable_type', 'pratica')->count());
        $this->assertSame('QT09999', Document::where('app_id', 'x1')->first()->metadata['practice_code']);
    }

    public function test_same_content_in_root_and_practice_folder_is_imported_once_from_the_deepest_copy(): void
    {
        $this->importer()->run(commit: true);

        $this->assertSame(0, Document::where('app_id', 'a1')->count());
        $this->assertSame(1, Document::where('app_id', 'a3')->count());
    }

    public function test_rerun_is_idempotent_even_for_soft_deleted_rows(): void
    {
        $this->importer()->run(commit: true);
        Document::where('app_id', 'a2')->first()->delete();

        $rows = $this->importer()->run(commit: true);

        $this->assertSame(4, Document::withTrashed()->count());
        $this->assertSame(4, collect($rows)->where('action', 'exists')->count());
    }

    public function test_dry_run_checks_the_expected_type_from_the_file_name_only(): void
    {
        DocumentType::unguarded(function () {
            DocumentType::create(['id' => 2, 'name' => 'Certificato di Stipendio', 'code' => 'CUD', 'regex' => '/\bcud\b/i']);
            DocumentType::create(['id' => 3, 'name' => 'Polizza', 'code' => 'POLIZZA', 'regex' => '/polizza/i']);
        });
        Document::create(['documentable_type' => 'client', 'documentable_id' => '10', 'document_type_id' => 2, 'name' => 'Certificato di Stipendio', 'status' => 'richiesto', 'source_app' => 'local']);

        $rows = collect($this->importer()->run(commit: false))->keyBy('path');

        $this->assertSame('type_present_richiesto', $rows['cud.pdf']['type_check']);
        $this->assertSame('Certificato di Stipendio', $rows['cud.pdf']['document_type']);
        $this->assertSame('type_missing', $rows['QT07035/polizza.pdf']['type_check']);
        $this->assertSame('type_unknown', $rows['visura.pdf']['type_check']);
        $this->assertNull($rows['estratto.pdf']['type_check']);
        $this->assertSame(0, Document::where('source_app', 'sharepoint')->count());
    }

    public function test_file_already_known_for_the_client_by_name_is_not_duplicated(): void
    {
        Document::create(['documentable_type' => 'client', 'documentable_id' => '10', 'document_type_id' => 1, 'name' => 'cud.pdf', 'source_app' => 'local']);

        $rows = $this->importer()->run(commit: true);

        $this->assertSame(0, Document::where('app_id', 'a2')->count());
        $this->assertSame(1, collect($rows)->where('action', 'exists_by_name')->count());
    }

    public function test_a_zip_is_opened_and_each_document_inside_is_imported_once(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'tz');
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('CTR SANTANDER.pdf', 'a');
        $zip->addFromString('sub/doc2.pdf', 'b');
        $zip->addFromString('__MACOSX/._x.pdf', 'c');
        $zip->close();

        config(['sharepoint_import.client_media.folder_id' => 'ROOT3']);
        Http::fake([
            'graph.microsoft.com/v1.0/drives/MEDIA/items/ROOT3/children*' => Http::response(['value' => [
                ['id' => 'e1', 'name' => '01169920319 - SC005346 - STUDIO ADR SRL', 'folder' => ['childCount' => 1]],
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/e1/children*' => Http::response(['value' => [$this->file('z1', 'contratti.zip', 'HZ')]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/z1/content' => Http::response(file_get_contents($zipPath)),
        ]);

        $first = collect($this->importer()->run(commit: true));
        $second = collect($this->importer()->run(commit: true));
        unlink($zipPath);

        $this->assertSame(1, $first->where('action', 'zip_expanded')->count());
        $this->assertSame(['doc2.pdf', 'CTR SANTANDER.pdf'], Document::where('app_id', 'like', 'z1#%')->orderByDesc('name')->pluck('name')->all());
        $this->assertSame(0, Document::where('app_id', 'z1')->count());
        $this->assertSame('sub/doc2.pdf', Document::where('app_id', 'z1#sub/doc2.pdf')->first()->metadata['zip_entry']);
        $this->assertSame(1, $second->where('action', 'zip_exists')->count());
        $this->assertSame(2, Document::where('app_id', 'like', 'z1#%')->count());
    }

    public function test_commit_sets_the_type_when_exactly_one_name_rule_matches(): void
    {
        DocumentType::unguarded(fn () => DocumentType::create(['id' => 3, 'name' => 'Polizza', 'code' => 'POLIZZA', 'regex' => '/polizza/i']));

        $this->importer()->run(commit: true);

        $document = Document::where('app_id', 'a4')->first();
        $this->assertSame(3, $document->document_type_id);
        $this->assertSame('rule', $document->metadata['classification_source']);
        $this->assertFalse($document->metadata['needs_review']);
        $this->assertSame(1, Document::where('app_id', 'a2')->first()->document_type_id);
    }

    public function test_a_fascicolo_pdf_without_a_text_layer_is_ignored(): void
    {
        config(['sharepoint_import.client_media.folder_id' => 'ROOT4']);
        Http::fake([
            'graph.microsoft.com/v1.0/drives/MEDIA/items/ROOT4/children*' => Http::response(['value' => [
                ['id' => 'f1', 'name' => '01169920319 - SC005346 - STUDIO ADR SRL', 'folder' => ['childCount' => 1]],
            ]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/f1/children*' => Http::response(['value' => [$this->file('s1', 'fascicolo completo.pdf', 'HS')]]),
            'graph.microsoft.com/v1.0/drives/MEDIA/items/s1/content' => Http::response('immagine senza testo'),
        ]);

        $rows = collect($this->importer()->run(commit: true));

        $this->assertSame(1, $rows->where('action', 'skipped_scanned_fascicolo')->count());
        $this->assertSame(0, Document::where('app_id', 's1')->count());
    }

    public function test_the_graph_token_is_renewed_when_it_expires_during_a_long_run(): void
    {
        config(['services.sharepoint.tenant_id' => 't']);
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600])]);
        $client = new SharePointClient('MEDIA');

        $client->token();
        $client->token();
        Http::assertSentCount(1);

        $this->travel(56)->minutes();
        $client->token();

        Http::assertSentCount(2);
    }

    public function test_folder_name_is_parsed_into_identifier_and_sc_code(): void
    {
        $this->assertSame(
            ['identifier' => 'NZVMSM70A01H501X', 'sc_code' => 'SC004606', 'name' => 'ARTISAN - S.R.L'],
            $this->importer()->parseFolder('nzvmsm70a01h501x - SC004606 - ARTISAN - S.R.L')
        );
        $this->assertNull($this->importer()->parseFolder('Fascicolo vario'));
    }

    public function test_command_defaults_to_dry_run(): void
    {
        $this->artisan('sharepoint:import-client-media')->assertSuccessful();

        $this->assertSame(0, Document::count());

        $this->artisan('sharepoint:import-client-media', ['--commit' => true])->assertSuccessful();

        $this->assertSame(4, Document::count());
    }
}
