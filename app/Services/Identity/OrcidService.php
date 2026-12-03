<?php

declare(strict_types=1);

namespace App\Services\Identity;

use App\Exceptions\IdentityException;
use App\Models\OrcidConnection;
use App\Models\User;
use App\Rules\OrcidId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Autentikasi peneliti lewat ORCID (OAuth 2.0 authorization code, scope /authenticate).
 * Hanya iD dan nama tampilan yang disimpan; token akses langsung dibuang.
 */
class OrcidService
{
    public function isConfigured(): bool
    {
        return filled(config('services.orcid.client_id')) && filled(config('services.orcid.client_secret'));
    }

    public function authorizationUrl(string $state): string
    {
        return $this->baseUrl().'/oauth/authorize?'.http_build_query([
            'client_id' => config('services.orcid.client_id'),
            'response_type' => 'code',
            'scope' => '/authenticate',
            'redirect_uri' => $this->redirectUri(),
            'state' => $state,
        ]);
    }

    /**
     * Menukar authorization code dengan ORCID iD.
     *
     * @return array{orcid: string, name: ?string}
     *
     * @throws IdentityException
     */
    public function exchangeCode(string $code): array
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout(10)->post($this->baseUrl().'/oauth/token', [
                'client_id' => config('services.orcid.client_id'),
                'client_secret' => config('services.orcid.client_secret'),
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri(),
            ]);
        } catch (ConnectionException) {
            throw new IdentityException(503, 'orcid_unavailable', 'Server ORCID tidak dapat dihubungi. Coba lagi beberapa saat.');
        }

        if ($response->serverError()) {
            throw new IdentityException(503, 'orcid_unavailable', 'Server ORCID sedang bermasalah. Coba lagi beberapa saat.');
        }
        if ($response->failed()) {
            throw new IdentityException(422, 'orcid_rejected', 'ORCID menolak kode otorisasi. Ulangi proses dari awal.');
        }

        $orcid = $response->json('orcid');
        if (! is_string($orcid) || ! OrcidId::isValid($orcid)) {
            throw new IdentityException(502, 'orcid_invalid_response', 'Respons ORCID tidak memuat ORCID iD yang valid.');
        }
        $name = $response->json('name');

        return ['orcid' => $orcid, 'name' => is_string($name) && $name !== '' ? Str::limit($name, 255, '') : null];
    }

    /**
     * Menautkan ORCID iD ke pengguna. Satu iD hanya boleh dimiliki satu akun.
     *
     * @param  array{orcid: string, name: ?string}  $profile
     *
     * @throws IdentityException
     */
    public function link(User $user, array $profile, ?string $ip = null): OrcidConnection
    {
        try {
            return DB::transaction(function () use ($user, $profile, $ip): OrcidConnection {
                $owner = OrcidConnection::query()->where('orcid_id', $profile['orcid'])->lockForUpdate()->first();
                if ($owner && $owner->user_id !== $user->id) {
                    throw new IdentityException(409, 'orcid_taken', 'ORCID iD ini sudah tertaut ke akun SIRIDA lain.');
                }

                $connection = OrcidConnection::query()->updateOrCreate(
                    ['user_id' => $user->id],
                    ['orcid_id' => $profile['orcid'], 'display_name' => $profile['name'], 'verified_at' => now()],
                );
                $this->audit($user, 'user.orcid.linked', ['orcid_id' => $profile['orcid']], $ip);

                return $connection;
            });
        } catch (UniqueConstraintViolationException) {
            // Dua permintaan serentak memakai iD yang sama: yang kalah dianggap sudah dimiliki akun lain.
            throw new IdentityException(409, 'orcid_taken', 'ORCID iD ini sudah tertaut ke akun SIRIDA lain.');
        }
    }

    public function unlink(User $user, ?string $ip = null): void
    {
        DB::transaction(function () use ($user, $ip): void {
            $connection = OrcidConnection::query()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($connection) {
                $connection->delete();
                $this->audit($user, 'user.orcid.unlinked', ['orcid_id' => $connection->orcid_id], $ip);
            }
        });
    }

    /**
     * Pengguna yang boleh masuk lewat ORCID: tertaut, aktif, email terverifikasi, tidak sedang terkunci.
     *
     * @throws IdentityException
     */
    public function userForLogin(string $orcid): User
    {
        $user = OrcidConnection::query()->where('orcid_id', $orcid)->first()?->user;
        if (! $user) {
            throw new IdentityException(404, 'orcid_not_linked', 'ORCID iD ini belum tertaut ke akun SIRIDA. Masuk dengan email lalu tautkan ORCID dari menu Akun ORCID.');
        }
        if ($user->email_verified_at === null || $user->status !== 'active') {
            throw new IdentityException(403, 'account_unavailable', 'Akun tidak aktif atau belum diverifikasi.');
        }
        if ($user->locked_until !== null && now()->lt($user->locked_until)) {
            throw new IdentityException(423, 'account_locked', 'Akun sementara terkunci. Coba lagi nanti.');
        }

        return $user;
    }

    public function recordLogin(User $user, ?string $ip = null): void
    {
        $this->audit($user, 'user.login.success', ['transport' => 'orcid_oauth'], $ip);
    }

    private function baseUrl(): string
    {
        return config('services.orcid.sandbox') ? 'https://sandbox.orcid.org' : 'https://orcid.org';
    }

    private function redirectUri(): string
    {
        return (string) (config('services.orcid.redirect_uri') ?: route('orcid.callback'));
    }

    /** @param  array<string, mixed>  $details */
    private function audit(User $user, string $action, array $details, ?string $ip): void
    {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::ulid(), 'user_id' => $user->id, 'actor_id' => $user->id, 'actor_type' => 'user',
            'resource_type' => 'user', 'resource_id' => $user->id, 'action' => $action,
            'details' => json_encode($details), 'ip_address' => $ip, 'user_agent' => request()->userAgent(),
            'occurred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
