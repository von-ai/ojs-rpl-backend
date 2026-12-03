<?php

declare(strict_types=1);

namespace Tests\Feature\Crossref;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesPublishedIssue;
use Tests\TestCase;

class CrossrefDepositCommandTest extends TestCase
{
    use CreatesPublishedIssue, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.crossref.enabled' => true, 'services.crossref.login_id' => 'brida/sirida',
            'services.crossref.login_password' => 'sandi-uji', 'services.crossref.depositor_email' => 'jurnal@brida.test',
        ]);
        $this->createIssue();
        $this->addArticle('Evaluasi Lorong Wisata', 'evaluasi-lorong', '10.55981/sirida.2026.v4i1.01');
    }

    public function test_dry_run_mencetak_xml_tanpa_kredensial_dan_tanpa_mengirim(): void
    {
        config(['services.crossref.enabled' => false, 'services.crossref.login_password' => null]);

        $this->artisan('crossref:deposit', ['issue' => $this->issue->id, '--dry-run' => true])
            ->expectsOutputToContain('<doi>10.55981/sirida.2026.v4i1.01</doi>')
            ->assertSuccessful();
        $this->assertSame(0, DB::table('outbox_messages')->count());
    }

    public function test_menjadwalkan_deposit_ulang_untuk_edisi_terbit(): void
    {
        $this->artisan('crossref:deposit', ['issue' => $this->issue->id])->assertSuccessful();

        $this->assertSame(1, DB::table('outbox_messages')->where('type', 'crossref.deposit')->where('status', 'pending')->count());
    }

    public function test_menolak_edisi_tidak_ada_belum_terbit_atau_crossref_nonaktif(): void
    {
        $this->artisan('crossref:deposit', ['issue' => 'tidak-ada'])->expectsOutputToContain('Edisi tidak ditemukan')->assertFailed();

        $this->issue->update(['status' => 'draft']);
        $this->artisan('crossref:deposit', ['issue' => $this->issue->id])->expectsOutputToContain('sudah terbit')->assertFailed();

        $this->issue->update(['status' => 'published']);
        config(['services.crossref.enabled' => false]);
        $this->artisan('crossref:deposit', ['issue' => $this->issue->id])->expectsOutputToContain('Crossref nonaktif')->assertFailed();
        $this->assertSame(0, DB::table('outbox_messages')->count());
    }
}
