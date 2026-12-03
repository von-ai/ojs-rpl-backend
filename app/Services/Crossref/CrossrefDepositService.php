<?php

declare(strict_types=1);

namespace App\Services\Crossref;

use App\Exceptions\RetryableOutboxException;
use App\Models\CrossrefDeposit;
use App\Models\Issue;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Registrasi DOI ke Crossref lewat transactional outbox: penerbitan edisi hanya mencatat pesan,
 * worker yang mengirim XML. DOI sudah ditetapkan saat artikel masuk edisi sehingga setiap
 * percobaan ulang memakai DOI yang sama (idempoten di sisi Crossref: metadata diperbarui, bukan digandakan).
 */
class CrossrefDepositService
{
    public const MESSAGE_TYPE = 'crossref.deposit';

    public const URL_LIVE = 'https://doi.crossref.org/servlet/deposit';

    public const URL_TEST = 'https://test.crossref.org/servlet/deposit';

    public function __construct(private readonly CrossrefMetadataBuilder $builder) {}

    public function isEnabled(): bool
    {
        return (bool) config('services.crossref.enabled')
            && filled(config('services.crossref.login_id'))
            && filled(config('services.crossref.login_password'))
            && filled(config('services.crossref.depositor_email'));
    }

    /**
     * Mencatat pesan deposit dalam transaksi pemanggil. Tidak melakukan apa pun bila Crossref
     * nonaktif atau edisi belum memiliki artikel ber-DOI, sehingga penerbitan tidak pernah terblokir.
     */
    public function enqueue(Issue $issue): bool
    {
        if (! $this->isEnabled() || ! $issue->issueArticles()->whereNotNull('doi')->whereNotNull('article_id')->exists()) {
            return false;
        }

        DB::table('outbox_messages')->insert([
            'id' => (string) Str::ulid(),
            'type' => self::MESSAGE_TYPE,
            'payload' => json_encode(['issue_id' => $issue->id]),
            'status' => 'pending',
            'created_at' => now(),
        ]);

        return true;
    }

    /**
     * XML yang akan dikirim untuk edisi tertentu (dipakai juga untuk dry-run tanpa akun Crossref).
     */
    public function buildXml(Issue $issue, string $batchId): string
    {
        return $this->builder->build($issue, $batchId, now(), [
            'depositor_name' => (string) config('services.crossref.depositor_name'),
            'depositor_email' => (string) config('services.crossref.depositor_email'),
            'registrant' => (string) config('services.crossref.registrant'),
        ]);
    }

    /**
     * Mengirim satu edisi ke Crossref.
     *
     * @param  array<string, mixed>  $payload  Payload pesan outbox.
     *
     * @throws RetryableOutboxException untuk gangguan sementara (dijadwalkan ulang).
     * @throws InvalidArgumentException untuk kegagalan permanen (tidak diulang).
     */
    public function deposit(array $payload): CrossrefDeposit
    {
        $issue = is_string($payload['issue_id'] ?? null) ? Issue::query()->find($payload['issue_id']) : null;
        if (! $issue) {
            throw new InvalidArgumentException('Edisi untuk deposit Crossref tidak ditemukan.');
        }
        if (! $this->isEnabled()) {
            throw new InvalidArgumentException('Integrasi Crossref nonaktif atau kredensial belum lengkap.');
        }

        $attempt = CrossrefDeposit::query()->where('issue_id', $issue->id)->count() + 1;
        $batchId = sprintf('sirida-%s-%s-%d', $issue->id, now()->utc()->format('YmdHis'), $attempt);
        $testMode = (bool) config('services.crossref.test_mode');
        $record = fn (string $status, ?int $http, ?string $excerpt, int $dois = 0) => CrossrefDeposit::query()->create([
            'issue_id' => $issue->id, 'batch_id' => $batchId, 'status' => $status, 'attempt' => $attempt,
            'http_status' => $http, 'doi_count' => $dois, 'test_mode' => $testMode,
            'response_excerpt' => $excerpt !== null ? Str::limit($excerpt, 1000, '') : null,
            'submitted_at' => $status === 'submitted' ? now() : null,
        ]);

        try {
            $xml = $this->buildXml($issue, $batchId);
        } catch (InvalidArgumentException $e) {
            $record('failed', null, $e->getMessage());
            throw $e;
        }
        $doiCount = substr_count($xml, '<doi_data>');

        try {
            $response = Http::timeout(30)
                ->attach('fname', $xml, "{$batchId}.xml")
                ->post($testMode ? self::URL_TEST : self::URL_LIVE, [
                    'operation' => 'doMDUpload',
                    'login_id' => config('services.crossref.login_id'),
                    'login_passwd' => config('services.crossref.login_password'),
                ]);
        } catch (ConnectionException $e) {
            $record('failed', null, 'Koneksi ke Crossref gagal: '.$e->getMessage(), $doiCount);
            Log::warning('Deposit Crossref gagal terhubung.', ['issue_id' => $issue->id, 'attempt' => $attempt]);
            throw new RetryableOutboxException('Crossref tidak dapat dihubungi.', previous: $e);
        }

        $status = $response->status();
        $body = trim(strip_tags($response->body()));
        if ($response->successful()) {
            Log::info('Deposit Crossref diterima.', ['issue_id' => $issue->id, 'batch_id' => $batchId, 'dois' => $doiCount]);

            return $record('submitted', $status, $body, $doiCount);
        }

        $record('failed', $status, $body, $doiCount);
        Log::warning('Deposit Crossref ditolak.', ['issue_id' => $issue->id, 'attempt' => $attempt, 'http_status' => $status]);

        if ($status >= 500 || in_array($status, [408, 429], true)) {
            throw new RetryableOutboxException("Crossref menjawab HTTP {$status}.");
        }
        if (in_array($status, [401, 403], true)) {
            throw new InvalidArgumentException("Kredensial Crossref ditolak (HTTP {$status}). Periksa CROSSREF_LOGIN_ID dan CROSSREF_LOGIN_PASSWORD.");
        }

        throw new InvalidArgumentException("Crossref menolak deposit (HTTP {$status}).");
    }
}
