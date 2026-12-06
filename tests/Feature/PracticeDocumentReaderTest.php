<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Document;
use App\Services\SharePoint\PracticeDocumentReader;
use App\Services\SharePoint\PracticeTextParser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PracticeDocumentReaderTest extends TestCase
{
    use RefreshDatabase;

    private const SECCI = "Rate da pagare:\nImporto Rata Euro 188,00\nNumero Rate 60\nPeriodicita' Mensile\nIl/la sottoscritto/a ROSSI MARIO";

    private const QUOTA = "Comunicazione quota cedibile n. 20260791867\nAl Sig.\nMARIO ROSSI\nla quota cedibile della/e sua/e pensione/i, alla data odierna, è\npari a € 1.344,91 mensili.";

    private const OBIS = "Oggetto: Certificato di Pensione anno 2026\nTitolare MARIO ROSSI\nNato il 22/01/1958\nC.F. RSSMRA58A22I158H";

    private const PAYSLIP = "CEDOLINO - Retribuzione del mese\nCognome: ROSSI\nDitta MARIO BIANCHI SPA VIA ROMA 1 MILANO COD.FISC.: 12345678903\nTotale netto 1.500,00";

    protected function setUp(): void
    {
        parent::setUp();

        $schema = Schema::connection((new Client)->getConnectionName());

        if (! $schema->hasTable('clients')) {
            $schema->create('clients', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('name')->nullable();
                $table->string('tax_code')->nullable();
                $table->string('vat_number')->nullable();
                $table->date('birth_date')->nullable();
                $table->decimal('salary_quote', 10, 2)->nullable();
                $table->unsignedBigInteger('employer_id')->nullable();
                $table->boolean('is_company')->default(false);
                $table->boolean('is_person')->default(false);
                $table->timestamp('deleted_at')->nullable();
                $table->timestamps();
            });
        }

        $schema->dropIfExists('pratiches');
        $schema->create('pratiches', function (Blueprint $table) {
            $table->id();
            $table->string('codice_pratica')->nullable();
            $table->string('codice_fiscale')->nullable();
            $table->string('cognome_cliente')->nullable();
            $table->string('stato_pratica')->nullable();
            $table->date('approved_at')->nullable();
            $table->date('erogated_at')->nullable();
            $table->date('rejected_at')->nullable();
            $table->decimal('rata', 10, 2)->nullable();
            $table->integer('nrate')->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        $schema->dropIfExists('pratiches_statos');
        $schema->create('pratiches_statos', function (Blueprint $table) {
            $table->string('stato_pratica')->primary();
            $table->integer('isrejected')->default(0);
            $table->integer('isestingued')->default(0);
        });

        $db = DB::connection((new Client)->getConnectionName());
        $db->table('pratiches_statos')->insert([['stato_pratica' => 'DELIBERATA', 'isrejected' => 0, 'isestingued' => 0], ['stato_pratica' => 'DECLINATA', 'isrejected' => 1, 'isestingued' => 0]]);
        $db->table('pratiches')->insert([
            ['id' => 1, 'codice_pratica' => 'QT1', 'codice_fiscale' => 'RSSMRA58A22I158H', 'cognome_cliente' => 'Rossi', 'stato_pratica' => 'DELIBERATA', 'approved_at' => '2026-10-01', 'erogated_at' => null],
            ['id' => 2, 'codice_pratica' => 'QT2', 'codice_fiscale' => 'RSSMRA58A22I158H', 'cognome_cliente' => 'Rossi', 'stato_pratica' => 'DELIBERATA', 'approved_at' => '2026-10-01', 'erogated_at' => '2026-11-01'],
            ['id' => 3, 'codice_pratica' => 'QT3', 'codice_fiscale' => 'RSSMRA58A22I158H', 'cognome_cliente' => 'Rossi', 'stato_pratica' => 'DECLINATA', 'approved_at' => '2026-10-01', 'erogated_at' => null],
        ]);
        Client::unguarded(fn () => Client::create(['id' => 10, 'name' => 'ROSSI MARIO', 'tax_code' => 'RSSMRA58A22I158H']));
    }

    private function document(string $practiceId, string $appId): Document
    {
        return Document::create(['documentable_type' => 'pratica', 'documentable_id' => $practiceId, 'name' => "{$appId}.pdf", 'source_app' => 'sharepoint', 'app_id' => $appId]);
    }

    /** @param array<string, string> $texts testo per app_id */
    private function read(bool $commit, array $texts): array
    {
        return app(PracticeDocumentReader::class)->run($commit, fn (Document $document) => $texts[$document->app_id] ?? null);
    }

    public function test_parser_reads_the_fields_of_each_fixed_layout(): void
    {
        $parser = new PracticeTextParser;

        $this->assertEquals(
            [['target' => 'pratica', 'field' => 'rata', 'value' => 188.0, 'source' => 'secci'], ['target' => 'pratica', 'field' => 'nrate', 'value' => 60, 'source' => 'secci']],
            $parser->parse(self::SECCI, 'Rossi', null)
        );
        $this->assertSame(1344.91, $parser->parse(self::QUOTA, 'Rossi', null)[0]['value']);
        $this->assertSame('1958-01-22', $parser->parse(self::OBIS, 'Rossi', 'RSSMRA58A22I158H')[0]['value']);
        $this->assertSame([], $parser->parse(self::SECCI, 'Bianchi', null));
    }

    public function test_dry_run_writes_nothing_and_commit_fills_only_empty_fields_of_in_progress_practices(): void
    {
        foreach (['s1', 'q1', 'o1'] as $id) {
            $this->document('1', $id);
        }
        $this->document('2', 's2');
        $texts = ['s1' => self::SECCI, 'q1' => self::QUOTA, 'o1' => self::OBIS, 's2' => self::SECCI];

        $dry = collect($this->read(false, $texts));

        $this->assertSame(4, $dry->where('action', 'would_write')->count());
        $this->assertNull(DB::table('pratiches')->where('id', 1)->value('rata'));

        $this->read(true, $texts);

        $this->assertEquals(188.0, DB::table('pratiches')->where('id', 1)->value('rata'));
        $this->assertSame(60, (int) DB::table('pratiches')->where('id', 1)->value('nrate'));
        $this->assertEquals(1344.91, DB::table('clients')->where('id', 10)->value('salary_quote'));
        $this->assertSame('1958-01-22', substr((string) DB::table('clients')->where('id', 10)->value('birth_date'), 0, 10));
        $this->assertNull(DB::table('pratiches')->where('id', 2)->value('rata'));
    }

    public function test_existing_values_are_kept_and_conflicting_documents_write_nothing(): void
    {
        DB::table('pratiches')->where('id', 1)->update(['nrate' => 72]);
        $this->document('1', 's1');
        $this->document('1', 's2');
        $texts = ['s1' => self::SECCI, 's2' => str_replace('188,00', '250,00', self::SECCI)];

        $rows = collect($this->read(true, $texts))->keyBy('field');

        $this->assertSame('already_set', $rows['nrate']['action']);
        $this->assertSame('conflict', $rows['rata']['action']);
        $this->assertSame(72, (int) DB::table('pratiches')->where('id', 1)->value('nrate'));
        $this->assertNull(DB::table('pratiches')->where('id', 1)->value('rata'));
    }

    public function test_the_employer_is_created_as_a_company_and_linked_to_the_client(): void
    {
        $this->document('1', 'p1');

        $this->read(true, ['p1' => self::PAYSLIP]);

        $employer = Client::where('vat_number', '12345678903')->first();
        $this->assertSame('MARIO BIANCHI SPA', $employer->name);
        $this->assertTrue((bool) $employer->is_company);
        $this->assertSame($employer->id, (int) DB::table('clients')->where('id', 10)->value('employer_id'));

        $this->document('1', 'p2');
        $this->read(true, ['p2' => self::PAYSLIP]);
        $this->assertSame(1, Client::where('vat_number', '12345678903')->count());
    }

    public function test_a_document_with_an_invalid_or_ambiguous_employer_number_is_not_used(): void
    {
        $this->document('1', 'p1');
        $this->document('1', 'p2');

        $rows = $this->read(true, [
            'p1' => str_replace('12345678903', '12345678900', self::PAYSLIP),
            'p2' => self::PAYSLIP."\nAzienda ALFA SRL P.IVA 12345678903\nAzienda BETA SRL P.IVA 02474920739",
        ]);

        $this->assertSame([], collect($rows)->where('field', 'employer')->all());
    }

    public function test_a_birth_date_already_present_is_kept(): void
    {
        DB::table('clients')->where('id', 10)->update(['birth_date' => '1960-05-05']);
        $this->document('1', 'o1');

        $rows = collect($this->read(true, ['o1' => self::OBIS]))->keyBy('field');

        $this->assertSame('already_set', $rows['birth_date']['action']);
        $this->assertSame('1960-05-05', substr((string) DB::table('clients')->where('id', 10)->value('birth_date'), 0, 10));
    }

    public function test_a_document_is_read_once(): void
    {
        $this->document('1', 's1');

        $this->read(true, ['s1' => self::SECCI]);
        $second = $this->read(true, ['s1' => self::SECCI]);

        $this->assertSame([], $second);
    }
}
