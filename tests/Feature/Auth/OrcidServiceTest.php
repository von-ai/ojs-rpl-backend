<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Exceptions\IdentityException;
use App\Models\OrcidConnection;
use App\Models\User;
use App\Services\Identity\OrcidService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrcidServiceTest extends TestCase
{
    use RefreshDatabase;

    private const ORCID = '0000-0002-1825-0097';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.orcid.client_id' => 'APP-TEST',
            'services.orcid.client_secret' => 'rahasia-uji',
            'services.orcid.redirect_uri' => 'https://sirida.test/auth/orcid/callback',
            'services.orcid.sandbox' => false,
        ]);
    }

    private function service(): OrcidService
    {
        return app(OrcidService::class);
    }

    private function assertIdentityError(int $status, string $code, callable $callback): void
    {
        try {
            $callback();
            $this->fail('IdentityException seharusnya dilempar.');
        } catch (IdentityException $e) {
            $this->assertSame([$status, $code], [$e->status, $e->errorCode]);
        }
    }

    public function test_tidak_aktif_tanpa_kredensial(): void
    {
        $this->assertTrue($this->service()->isConfigured());
        config(['services.orcid.client_secret' => null]);
        $this->assertFalse($this->service()->isConfigured());
    }

    public function test_url_otorisasi_memuat_scope_authenticate_dan_state(): void
    {
        $url = $this->service()->authorizationUrl('state-acak');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://orcid.org/oauth/authorize?', $url);
        $this->assertSame([
            'client_id' => 'APP-TEST', 'response_type' => 'code', 'scope' => '/authenticate',
            'redirect_uri' => 'https://sirida.test/auth/orcid/callback', 'state' => 'state-acak',
        ], $query);

        config(['services.orcid.sandbox' => true]);
        $this->assertStringStartsWith('https://sandbox.orcid.org/oauth/authorize?', $this->service()->authorizationUrl('x'));
    }

    public function test_tukar_kode_mengembalikan_orcid_dan_nama_tanpa_menyimpan_token(): void
    {
        Http::fake(['orcid.org/oauth/token' => Http::response([
            'access_token' => 'token-rahasia', 'token_type' => 'bearer', 'orcid' => self::ORCID, 'name' => 'Andi Ilyas',
        ])]);

        $profile = $this->service()->exchangeCode('kode-123');

        $this->assertSame(['orcid' => self::ORCID, 'name' => 'Andi Ilyas'], $profile);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://orcid.org/oauth/token'
            && $request->isForm()
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'kode-123'
            && $request['client_id'] === 'APP-TEST'
            && $request['client_secret'] === 'rahasia-uji'
            && $request['redirect_uri'] === 'https://sirida.test/auth/orcid/callback'
            && in_array('application/json', $request->header('Accept'), true));
    }

    public function test_kegagalan_server_orcid_dipetakan_ke_kesalahan_yang_jelas(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['error' => 'invalid_grant'], 400)
            ->push('', 503)
            ->pushFailedConnection()]);

        $this->assertIdentityError(422, 'orcid_rejected', fn () => $this->service()->exchangeCode('basi'));
        $this->assertIdentityError(503, 'orcid_unavailable', fn () => $this->service()->exchangeCode('x'));
        $this->assertIdentityError(503, 'orcid_unavailable', fn () => $this->service()->exchangeCode('x'));
    }

    public function test_respons_tanpa_orcid_valid_ditolak(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push(['orcid' => '0000-0002-1825-0098'])
            ->push(['access_token' => 'a'])]);

        $this->assertIdentityError(502, 'orcid_invalid_response', fn () => $this->service()->exchangeCode('x'));
        $this->assertIdentityError(502, 'orcid_invalid_response', fn () => $this->service()->exchangeCode('x'));
    }

    public function test_tautan_dibuat_diperbarui_dan_diaudit(): void
    {
        $user = User::factory()->create();

        $connection = $this->service()->link($user, ['orcid' => self::ORCID, 'name' => 'Andi'], '10.0.0.1');
        $this->assertSame($user->id, $connection->user_id);
        $this->assertSame('Andi', $user->fresh()->orcidConnection->display_name);
        $this->assertSame('https://orcid.org/'.self::ORCID, $connection->url());

        // Menautkan ulang iD yang sama memperbarui rekaman, tidak menggandakannya.
        $this->service()->link($user, ['orcid' => self::ORCID, 'name' => 'Andi Muhammad'], '10.0.0.1');
        $this->assertSame(1, OrcidConnection::count());
        $this->assertSame('Andi Muhammad', OrcidConnection::first()->display_name);

        $audit = DB::table('audit_logs')->where('action', 'user.orcid.linked')->first();
        $this->assertSame($user->id, $audit->user_id);
        $this->assertSame('10.0.0.1', $audit->ip_address);
        $this->assertSame(self::ORCID, json_decode($audit->details, true)['orcid_id']);
    }

    public function test_satu_orcid_hanya_boleh_milik_satu_akun(): void
    {
        $pemilik = User::factory()->create();
        $lain = User::factory()->create();
        $this->service()->link($pemilik, ['orcid' => self::ORCID, 'name' => null]);

        $this->assertIdentityError(409, 'orcid_taken', fn () => $this->service()->link($lain, ['orcid' => self::ORCID, 'name' => null]));
        $this->assertSame($pemilik->id, OrcidConnection::where('orcid_id', self::ORCID)->value('user_id'));
    }

    public function test_pengguna_dapat_mengganti_orcid_i_d_dengan_yang_lain(): void
    {
        $user = User::factory()->create();
        $this->service()->link($user, ['orcid' => self::ORCID, 'name' => null]);
        $this->service()->link($user, ['orcid' => '0000-0001-5109-3700', 'name' => null]);

        $this->assertSame('0000-0001-5109-3700', $user->fresh()->orcidConnection->orcid_id);
        $this->assertSame(1, OrcidConnection::count());
    }

    public function test_putus_tautan_menghapus_rekaman_dan_mengaudit(): void
    {
        $user = User::factory()->create();
        $this->service()->link($user, ['orcid' => self::ORCID, 'name' => null]);

        $this->service()->unlink($user);
        $this->assertSame(0, OrcidConnection::count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'user.orcid.unlinked')->count());

        // Tanpa tautan, memutus tautan tidak menimbulkan kesalahan maupun audit baru.
        $this->service()->unlink($user);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'user.orcid.unlinked')->count());
    }

    public function test_hanya_akun_layak_yang_boleh_masuk_lewat_orcid(): void
    {
        $this->assertIdentityError(404, 'orcid_not_linked', fn () => $this->service()->userForLogin(self::ORCID));

        $user = User::factory()->create();
        $this->service()->link($user, ['orcid' => self::ORCID, 'name' => null]);
        $this->assertTrue($user->is($this->service()->userForLogin(self::ORCID)));

        $user->forceFill(['locked_until' => now()->addMinutes(10)])->save();
        $this->assertIdentityError(423, 'account_locked', fn () => $this->service()->userForLogin(self::ORCID));

        $user->forceFill(['locked_until' => now()->subMinute()])->save();
        $this->assertTrue($user->is($this->service()->userForLogin(self::ORCID)));

        $user->forceFill(['status' => 'inactive'])->save();
        $this->assertIdentityError(403, 'account_unavailable', fn () => $this->service()->userForLogin(self::ORCID));

        $user->forceFill(['status' => 'active', 'email_verified_at' => null])->save();
        $this->assertIdentityError(403, 'account_unavailable', fn () => $this->service()->userForLogin(self::ORCID));
    }
}
