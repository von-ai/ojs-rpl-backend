<?php

declare(strict_types=1);

namespace Tests\Feature\Crossref;

use App\Models\CrossrefDeposit;
use App\Services\Crossref\CrossrefDepositService;
use App\Services\Outbox\OutboxProcessorService;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Concerns\CreatesPublishedIssue;
use Tests\TestCase;

class CrossrefDepositTest extends TestCase
{
    use CreatesPublishedIssue, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.crossref.enabled' => true,
            'services.crossref.login_id' => 'brida/sirida',
            'services.crossref.login_password' => 'sandi-uji-rahasia',
            'services.crossref.depositor_name' => 'BRIDA Kota Makassar',
            'services.crossref.depositor_email' => 'jurnal@brida.test',
            'services.crossref.registrant' => 'BRIDA Kota Makassar',
            'services.crossref.test_mode' => true,
        ]);
        $this->createIssue();
        $this->addArticle('Evaluasi Lorong Wisata', 'evaluasi-lorong', '10.55981/sirida.2026.v4i1.01');
    }

    private function service(): CrossrefDepositService
    {
        return app(CrossrefDepositService::class);
    }

    private function outbox(): ?object
    {
        return DB::table('outbox_messages')->where('type', 'crossref.deposit')->first();
    }

    private function process(): array
    {
        return app(OutboxProcessorService::class)->processPendingMessages();
    }

    public function test_tidak_ada_pesan_bila_crossref_nonaktif_atau_kredensial_kosong(): void
    {
        config(['services.crossref.enabled' => false]);
        $this->assertFalse($this->service()->enqueue($this->issue));

        config(['services.crossref.enabled' => true, 'services.crossref.login_password' => '']);
        $this->assertFalse($this->service()->enqueue($this->issue));

        $this->assertNull($this->outbox());
    }

    public function test_tidak_ada_pesan_bila_edisi_belum_memiliki_artikel_ber_doi(): void
    {
        $this->issue->issueArticles()->update(['doi' => null]);

        $this->assertFalse($this->service()->enqueue($this->issue));
        $this->assertNull($this->outbox());
    }

    public function test_enqueue_mencatat_satu_pesan_outbox_pending(): void
    {
        $this->assertTrue($this->service()->enqueue($this->issue));

        $message = $this->outbox();
        $this->assertSame('pending', $message->status);
        $this->assertSame(['issue_id' => $this->issue->id], json_decode($message->payload, true));
    }

    public function test_deposit_berhasil_mengirim_multipart_ke_server_uji_dengan_xml_valid(): void
    {
        Http::fake(['test.crossref.org/*' => Http::response('SUCCESS', 200)]);
        $this->service()->enqueue($this->issue);

        $result = $this->process();

        $this->assertSame(1, $result['success_count']);
        $this->assertSame('sent', $this->outbox()->status);
        $deposit = CrossrefDeposit::sole();
        $this->assertSame(['submitted', 200, 1, true, 1], [$deposit->status, $deposit->http_status, $deposit->doi_count, $deposit->test_mode, $deposit->attempt]);
        $this->assertNotNull($deposit->submitted_at);
        $this->assertStringStartsWith('sirida-'.$this->issue->id.'-', $deposit->batch_id);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($deposit) {
            $body = $request->body();
            if ($request->url() !== 'https://test.crossref.org/servlet/deposit' || ! str_contains((string) $request->header('Content-Type')[0], 'multipart/form-data')) {
                return false;
            }
            $this->assertStringContainsString('name="operation"', $body);
            $this->assertStringContainsString('doMDUpload', $body);
            $this->assertStringContainsString('brida/sirida', $body);
            $this->assertStringContainsString('name="fname"; filename="'.$deposit->batch_id.'.xml"', $body);
            $this->assertStringContainsString('10.55981/sirida.2026.v4i1.01', $body);

            // Berkas yang benar-benar dikirim harus valid terhadap skema Crossref 5.3.1.
            preg_match('~<\?xml.*</doi_batch>~s', $body, $match);
            $xml = new DOMDocument;
            $this->assertTrue($xml->loadXML($match[0] ?? ''));
            libxml_use_internal_errors(true);
            $this->assertTrue($xml->schemaValidate(base_path('tests/Fixtures/crossref/crossref5.3.1.xsd')), collect(libxml_get_errors())->pluck('message')->implode("\n"));

            return true;
        });
    }

    public function test_mode_produksi_memakai_server_crossref_asli(): void
    {
        config(['services.crossref.test_mode' => false]);
        Http::fake(['doi.crossref.org/*' => Http::response('SUCCESS', 200)]);
        $this->service()->enqueue($this->issue);

        $this->process();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://doi.crossref.org/servlet/deposit');
        $this->assertFalse(CrossrefDeposit::sole()->test_mode);
    }

    public function test_gangguan_sementara_dijadwalkan_ulang_dengan_doi_yang_sama_lalu_gagal_setelah_tiga_kali(): void
    {
        Http::fake(['*' => Http::sequence()->push('maintenance', 503)->pushFailedConnection()->push('', 429)]);
        $this->service()->enqueue($this->issue);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $result = $this->process();
            $message = $this->outbox();
            $this->assertSame(1, $result['processed_count'], "Percobaan {$attempt}");
            $this->assertSame($attempt, (int) $message->attempt_count);
            $this->assertSame($attempt < 3 ? 'pending' : 'failed', $message->status);
            if ($attempt < 3) {
                $this->assertNotNull($message->available_at, 'Backoff harus menunda percobaan berikutnya.');
                $this->assertSame(0, $this->process()['processed_count'], 'Pesan belum boleh diproses sebelum backoff berakhir.');
                DB::table('outbox_messages')->where('id', $message->id)->update(['available_at' => now()->subSecond()]);
            }
        }

        $this->assertSame([1, 2, 3], CrossrefDeposit::orderBy('attempt')->pluck('attempt')->all());
        $this->assertSame(['failed'], CrossrefDeposit::pluck('status')->unique()->all());
        $this->assertSame([503, null, 429], CrossrefDeposit::orderBy('attempt')->pluck('http_status')->all());
        $this->assertCount(3, CrossrefDeposit::pluck('batch_id')->unique(), 'Setiap percobaan memakai batch id baru.');

        // DOI tidak berubah antarpercobaan, jadi Crossref memperbarui metadata, bukan menggandakan.
        $dois = collect(Http::recorded())->map(fn ($pair) => preg_match('~<doi>(.*?)</doi>~', $pair[0]->body(), $m) ? $m[1] : null)->unique();
        $this->assertSame(['10.55981/sirida.2026.v4i1.01'], $dois->values()->all());
        $this->assertSame(1, $this->issue->issueArticles()->count());
    }

    public function test_pulih_pada_percobaan_kedua(): void
    {
        Http::fake(['*' => Http::sequence()->push('', 502)->push('SUCCESS', 200)]);
        $this->service()->enqueue($this->issue);

        $this->process();
        DB::table('outbox_messages')->update(['available_at' => now()->subSecond()]);
        $this->process();

        $this->assertSame('sent', $this->outbox()->status);
        $this->assertSame(['failed', 'submitted'], CrossrefDeposit::orderBy('attempt')->pluck('status')->all());
    }

    public function test_kredensial_ditolak_tidak_diulang_dan_tidak_membocorkan_sandi(): void
    {
        Http::fake(['*' => Http::response('<html>Authentication failed</html>', 401)]);
        $this->service()->enqueue($this->issue);

        $this->process();

        $this->assertSame('failed', $this->outbox()->status);
        $this->assertSame(1, (int) $this->outbox()->attempt_count);
        $deposit = CrossrefDeposit::sole();
        $this->assertSame(401, $deposit->http_status);
        $this->assertSame('Authentication failed', $deposit->response_excerpt);
        $this->assertStringNotContainsString('sandi-uji-rahasia', json_encode($deposit->toArray()));
    }

    public function test_penolakan_permanen_4xx_tidak_diulang(): void
    {
        Http::fake(['*' => Http::response('Invalid XML', 400)]);
        $this->service()->enqueue($this->issue);

        $this->process();

        $this->assertSame('failed', $this->outbox()->status);
        $this->assertSame(1, CrossrefDeposit::count());
        Http::assertSentCount(1);
    }

    public function test_doi_tidak_sah_gagal_permanen_tanpa_menghubungi_crossref(): void
    {
        Http::fake();
        $this->issue->issueArticles()->update(['doi' => 'doi rusak!']);
        $this->service()->enqueue($this->issue);

        $this->process();

        $this->assertSame('failed', $this->outbox()->status);
        Http::assertNothingSent();
        $deposit = CrossrefDeposit::sole();
        $this->assertSame('failed', $deposit->status);
        $this->assertStringContainsString('tidak memenuhi format Crossref', (string) $deposit->response_excerpt);
    }

    public function test_pesan_dengan_edisi_hilang_atau_crossref_nonaktif_gagal_permanen(): void
    {
        Http::fake();
        DB::table('outbox_messages')->insert(['id' => (string) Str::ulid(), 'type' => 'crossref.deposit', 'payload' => json_encode(['issue_id' => 'tidak-ada']), 'status' => 'pending', 'created_at' => now()]);
        $this->process();
        $this->assertSame('failed', $this->outbox()->status);

        DB::table('outbox_messages')->delete();
        $this->service()->enqueue($this->issue);
        config(['services.crossref.enabled' => false]);
        $this->process();
        $this->assertSame('failed', $this->outbox()->status);

        Http::assertNothingSent();
        $this->expectException(InvalidArgumentException::class);
        $this->service()->deposit(['issue_id' => $this->issue->id]);
    }

    public function test_publikasi_edisi_tetap_berhasil_walau_crossref_gagal(): void
    {
        // Kegagalan Crossref hanya terjadi di worker; status terbit artikel tidak ikut berubah.
        Http::fake(['*' => Http::response('', 503)]);
        $this->service()->enqueue($this->issue);
        $this->process();

        $this->assertSame('published', $this->issue->fresh()->status);
        $this->assertSame('published', $this->issue->articles()->first()->status);
    }
}
