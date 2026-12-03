<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\OrcidConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrcidFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ORCID = '0000-0002-1825-0097';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config([
            'services.orcid.client_id' => 'APP-TEST',
            'services.orcid.client_secret' => 'rahasia-uji',
            'services.orcid.redirect_uri' => 'https://sirida.test/auth/orcid/callback',
            'services.orcid.sandbox' => false,
        ]);
    }

    private function fakeOrcid(string $orcid = self::ORCID): void
    {
        Http::fake(['orcid.org/oauth/token' => Http::response(['access_token' => 'tkn', 'orcid' => $orcid, 'name' => 'Andi Ilyas'])]);
    }

    /** Menjalankan langkah awal dan mengembalikan state yang tersimpan di sesi. */
    private function begin(string $route): string
    {
        $response = $this->get(route($route));
        $response->assertRedirectContains('https://orcid.org/oauth/authorize?');
        $state = session('orcid_oauth.state');
        $this->assertSame(40, strlen($state));
        $this->assertStringContainsString("state={$state}", $response->headers->get('Location'));

        return $state;
    }

    public function test_halaman_akun_dan_penautan_memerlukan_login(): void
    {
        $this->get(route('orcid.show'))->assertRedirect(route('login'));
        $this->get(route('orcid.link'))->assertRedirect(route('login'));
        $this->delete(route('orcid.unlink'))->assertRedirect(route('login'));
    }

    public function test_pengguna_dapat_menautkan_orcid(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->fakeOrcid();

        $state = $this->begin('orcid.link');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'kode-1']))
            ->assertRedirect(route('orcid.show'))
            ->assertSessionHas('status');

        $this->assertSame(self::ORCID, $user->fresh()->orcidConnection->orcid_id);
        $this->get(route('orcid.show'))->assertOk()->assertSee(self::ORCID)->assertSee('Putuskan tautan');
    }

    public function test_state_yang_salah_atau_dipakai_ulang_ditolak(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->fakeOrcid();

        $this->begin('orcid.link');
        $this->get(route('orcid.callback', ['state' => 'palsu', 'code' => 'k']))
            ->assertRedirect(route('orcid.show'))
            ->assertSessionHas('error');
        $this->assertNull($user->fresh()->orcidConnection);
        Http::assertNothingSent();

        // State sekali pakai: callback kedua dengan state yang valid tetapi sudah dikonsumsi gagal.
        $state = $this->begin('orcid.link');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'k']))->assertSessionHas('status');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'k']))->assertSessionHas('error');
    }

    public function test_callback_tanpa_sesi_otorisasi_ditolak(): void
    {
        $this->get(route('orcid.callback', ['state' => 'x', 'code' => 'k']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        Http::assertNothingSent();
    }

    public function test_pengguna_menolak_otorisasi_di_orcid(): void
    {
        $this->actingAs(User::factory()->create());
        $state = $this->begin('orcid.link');

        $this->get(route('orcid.callback', ['state' => $state, 'error' => 'access_denied']))
            ->assertRedirect(route('orcid.show'))
            ->assertSessionHas('error');
        $this->assertSame(0, OrcidConnection::count());
    }

    public function test_orcid_yang_sudah_dimiliki_akun_lain_ditolak_dengan_pesan(): void
    {
        $pemilik = User::factory()->create();
        OrcidConnection::create(['user_id' => $pemilik->id, 'orcid_id' => self::ORCID, 'verified_at' => now()]);
        $this->actingAs(User::factory()->create());
        $this->fakeOrcid();

        $state = $this->begin('orcid.link');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'k']))
            ->assertRedirect(route('orcid.show'))
            ->assertSessionHas('error', 'ORCID iD ini sudah tertaut ke akun SIRIDA lain.');
        $this->assertSame(1, OrcidConnection::count());
    }

    public function test_kegagalan_server_orcid_tidak_mengubah_data(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        Http::fake(['*' => Http::response('', 503)]);

        $state = $this->begin('orcid.link');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'k']))->assertSessionHas('error');
        $this->assertNull($user->fresh()->orcidConnection);
    }

    public function test_pengguna_dapat_memutus_tautan(): void
    {
        $user = User::factory()->create();
        OrcidConnection::create(['user_id' => $user->id, 'orcid_id' => self::ORCID, 'verified_at' => now()]);

        $this->actingAs($user)->delete(route('orcid.unlink'))->assertRedirect(route('orcid.show'));

        $this->assertNull($user->fresh()->orcidConnection);
    }

    public function test_login_dengan_orcid_untuk_akun_tertaut(): void
    {
        $user = User::factory()->create();
        OrcidConnection::create(['user_id' => $user->id, 'orcid_id' => self::ORCID, 'verified_at' => now()]);
        $this->fakeOrcid();

        $state = $this->begin('orcid.login');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'kode-login']))
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(session('auth_session_id'));
        $this->assertSame(1, DB::table('auth_sessions')->where('user_id', $user->id)->count());
        $audit = DB::table('audit_logs')->where('action', 'user.login.success')->first();
        $this->assertSame('orcid_oauth', json_decode($audit->details, true)['transport']);
    }

    public function test_login_orcid_ditolak_untuk_orcid_yang_belum_tertaut(): void
    {
        $this->fakeOrcid();

        $state = $this->begin('orcid.login');
        $this->get(route('orcid.callback', ['state' => $state, 'code' => 'k']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_login_orcid_ditolak_untuk_akun_terkunci_atau_nonaktif(): void
    {
        $user = User::factory()->create();
        OrcidConnection::create(['user_id' => $user->id, 'orcid_id' => self::ORCID, 'verified_at' => now()]);
        $this->fakeOrcid();

        foreach ([['locked_until' => now()->addMinutes(5)], ['status' => 'inactive'], ['email_verified_at' => null]] as $state) {
            $user->forceFill(['locked_until' => null, 'status' => 'active', 'email_verified_at' => now()])->forceFill($state)->save();

            $token = $this->begin('orcid.login');
            $this->get(route('orcid.callback', ['state' => $token, 'code' => 'k']))
                ->assertRedirect(route('login'))->assertSessionHas('error');
            $this->assertGuest();
        }
    }

    public function test_tombol_orcid_pada_login_hanya_tampil_bila_dikonfigurasi(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Masuk dengan ORCID');

        config(['services.orcid.client_id' => null]);
        $this->get(route('login'))->assertOk()->assertDontSee('Masuk dengan ORCID');
    }

    public function test_tanpa_konfigurasi_alur_tidak_dimulai(): void
    {
        config(['services.orcid.client_id' => null]);

        $this->get(route('orcid.login'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->actingAs(User::factory()->create())->get(route('orcid.link'))
            ->assertRedirect(route('orcid.show'))->assertSessionHas('error');
        Http::assertNothingSent();
    }
}
