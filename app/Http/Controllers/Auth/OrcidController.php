<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\IdentityException;
use App\Http\Controllers\Controller;
use App\Services\Auth\SessionRegistry;
use App\Services\Identity\OrcidService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

class OrcidController extends Controller
{
    private const SESSION_KEY = 'orcid_oauth';

    public function __construct(private readonly OrcidService $orcid) {}

    public function show(Request $request): View
    {
        return view('account.orcid', [
            'connection' => $request->user()->orcidConnection,
            'configured' => $this->orcid->isConfigured(),
        ]);
    }

    /** Memulai penautan ORCID iD ke akun yang sedang masuk. */
    public function link(Request $request): RedirectResponse
    {
        return $this->begin($request, 'link', route('orcid.show'));
    }

    /** Memulai login dengan ORCID iD yang sudah tertaut. */
    public function login(Request $request): RedirectResponse
    {
        return $this->begin($request, 'login', route('login'));
    }

    public function callback(Request $request): RedirectResponse
    {
        $flow = $request->session()->pull(self::SESSION_KEY);
        $state = $request->query('state');
        $code = $request->query('code');

        if (! is_array($flow) || ! is_string($state) || ! hash_equals((string) $flow['state'], $state)) {
            return $this->fail($request, 'link', 'Sesi otorisasi ORCID tidak valid atau sudah kedaluwarsa. Ulangi dari awal.');
        }
        $intent = $flow['intent'];
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return $this->fail($request, $intent, 'Otorisasi ORCID dibatalkan atau tidak lengkap.');
        }

        try {
            $profile = $this->orcid->exchangeCode($code);

            if ($intent === 'link') {
                if (! Auth::check()) {
                    return redirect()->route('login')->with('error', 'Masuk terlebih dahulu sebelum menautkan ORCID iD.');
                }
                $this->orcid->link($request->user(), $profile, $request->ip());

                return redirect()->route('orcid.show')->with('status', "ORCID iD {$profile['orcid']} berhasil ditautkan ke akun Anda.");
            }

            $user = $this->orcid->userForLogin($profile['orcid']);
        } catch (IdentityException $e) {
            return $this->fail($request, $intent, $e->getMessage());
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(app(SessionRegistry::class)->start($user));
        $this->orcid->recordLogin($user, $request->ip());

        return redirect()->intended(route('dashboard'))
            ->with('status', 'Selamat datang kembali di Portal Penulis BRIDA Makassar!');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->orcid->unlink($request->user(), $request->ip());

        return redirect()->route('orcid.show')->with('status', 'Tautan ORCID iD telah diputus.');
    }

    private function begin(Request $request, string $intent, string $returnTo): RedirectResponse
    {
        if (! $this->orcid->isConfigured()) {
            return redirect($returnTo)->with('error', 'Integrasi ORCID belum diaktifkan oleh administrator.');
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'intent' => $intent]);

        return redirect()->away($this->orcid->authorizationUrl($state));
    }

    private function fail(Request $request, string $intent, string $message): RedirectResponse
    {
        $target = $intent === 'link' && Auth::check() ? route('orcid.show') : route('login');

        return redirect($target)->with('error', $message);
    }
}
