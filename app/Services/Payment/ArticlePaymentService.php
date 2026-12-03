<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Jobs\SendReviewNotice;
use App\Models\ArticlePayment;
use App\Models\AuditLog;
use App\Models\FileEntry;
use App\Models\Journal;
use App\Models\Submission;
use App\Models\User;
use App\Services\PortalAccess;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ArticlePaymentService
{
    /** @return array{can_upload: bool, can_verify: bool, can_reject: bool, can_waive: bool} */
    public function availableActions(Submission $submission, ?ArticlePayment $payment): array
    {
        if (! $submission->journal?->isPaidApc()) {
            return ['can_upload' => false, 'can_verify' => false, 'can_reject' => false, 'can_waive' => false];
        }

        $status = $payment?->status;

        return [
            'can_upload' => in_array($submission->status, ['accepted', 'in_production', 'ready_for_issue', 'scheduled'], true)
                && ($payment === null || in_array($status, ['pending_payment', 'rejected'], true)),
            'can_verify' => $status === 'pending_verification',
            'can_reject' => $status === 'pending_verification',
            'can_waive' => $payment === null || in_array($status, ['pending_payment', 'pending_verification', 'rejected'], true),
        ];
    }

    /**
     * Mengambil atau menginisialisasi catatan pembayaran untuk naskah jika jurnal berbayar.
     */
    public function resolveOrCreatePayment(Submission $submission, ?User $actor = null): ?ArticlePayment
    {
        return DB::transaction(function () use ($submission, $actor): ?ArticlePayment {
            $submission = Submission::query()->lockForUpdate()->findOrFail($submission->id);
            $payment = $submission->latestPayment()->lockForUpdate()->first();
            $journal = $submission->journal ?? Journal::first();
            if ($payment || ! $journal || ! $journal->isPaidApc()) {
                return $payment;
            }

            $year = date('Y');
            $cleanNum = preg_replace('/[^0-9]/', '', (string) $submission->submission_number) ?: (string) rand(1000, 9999);
            $invoiceNumber = 'INV-'.$year.'-APC'.str_pad($cleanNum, 5, '0', STR_PAD_LEFT);

            // Cek keunikan invoice number
            if (ArticlePayment::where('invoice_number', $invoiceNumber)->exists()) {
                $invoiceNumber .= '-'.Str::upper(Str::random(4));
            }

            $amount = $this->determineApcAmount($journal);

            return ArticlePayment::create([
                'submission_id' => $submission->id,
                'user_id' => $submission->author_id ?? ($actor?->id ?? User::first()?->id),
                'invoice_number' => $invoiceNumber,
                'amount' => $amount,
                'status' => 'pending_payment',
                'version' => 1,
            ]);
        });
    }

    /**
     * Memproses pengunggahan bukti transfer pembayaran oleh Penulis.
     *
     * @param  array{
     *     amount_paid?: numeric|string|null,
     *     sender_bank_name?: ?string,
     *     sender_account_name?: ?string,
     *     transfer_date?: ?string,
     *     author_notes?: ?string
     * }  $data
     */
    public function uploadPaymentProof(
        Submission $submission,
        User $author,
        UploadedFile $file,
        array $data = []
    ): ArticlePayment {
        return DB::transaction(function () use ($submission, $author, $file, $data): ArticlePayment {
            $submission = PortalAccess::lockSubmission($submission, $author, 'author');
            if ($submission->status === 'published') {
                throw new DomainException('Bukti pembayaran tidak dapat diubah setelah naskah terbit.');
            }
            if (! $submission->journal?->isPaidApc()) {
                throw new DomainException('Jurnal ini tidak memungut biaya publikasi (Gratis / Diamond Open Access). Anda tidak perlu mengunggah bukti pembayaran.');
            }

            if (! in_array($submission->status, ['accepted', 'in_production', 'ready_for_issue', 'scheduled'], true)) {
                throw new DomainException('Pembayaran hanya dapat dilakukan setelah naskah dinyatakan diterima untuk publikasi oleh dewan redaksi.');
            }

            $payment = $this->resolveOrCreatePayment($submission, $author);
            if (! $payment) {
                throw new DomainException('Gagal memproses data tagihan pembayaran naskah.');
            }
            if (! $this->availableActions($submission, $payment)['can_upload']) {
                throw new DomainException('Bukti hanya dapat diunggah untuk tagihan yang menunggu pembayaran atau bukti yang ditolak.');
            }

            // Simpan berkas fisik ke object storage Azure
            $storageDisk = (string) config('filesecurity.disk', 'azure');
            $path = $file->store("payments/{$submission->id}", $storageDisk);
            $sha256 = hash_file('sha256', $file->getRealPath());

            $fileEntry = FileEntry::create([
                'storage_disk' => $storageDisk,
                'storage_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'byte_size' => (int) Storage::disk($storageDisk)->size($path),
                'checksum_sha256' => $sha256,
                'virus_scan_status' => 'pending',
                'created_by' => $author->id,
            ]);

            $amountPaid = isset($data['amount_paid']) && is_numeric($data['amount_paid'])
                ? (float) $data['amount_paid']
                : (float) $payment->amount;

            $payment->update([
                'file_entry_id' => $fileEntry->id,
                'amount_paid' => $amountPaid,
                'sender_bank_name' => ! empty($data['sender_bank_name']) ? trim((string) $data['sender_bank_name']) : null,
                'sender_account_name' => ! empty($data['sender_account_name']) ? trim((string) $data['sender_account_name']) : null,
                'transfer_date' => ! empty($data['transfer_date']) ? $data['transfer_date'] : now()->toDateString(),
                'author_notes' => ! empty($data['author_notes']) ? trim((string) $data['author_notes']) : null,
                'status' => 'pending_verification',
                'uploaded_at' => now(),
                'verified_by' => null,
                'verified_at' => null,
                'verification_notes' => null,
                'version' => $payment->version + 1,
            ]);

            return $payment->fresh(['fileEntry', 'submission', 'user']);
        });
    }

    /**
     * Memverifikasi dan menyetujui pembayaran (Lunas).
     */
    public function verifyPayment(ArticlePayment $payment, User $verifier, string $role, ?string $notes = null): ArticlePayment
    {
        return DB::transaction(function () use ($payment, $verifier, $role, $notes) {
            PortalAccess::lockSubmission($payment->submission, $verifier, $role);
            $payment = ArticlePayment::query()->lockForUpdate()->findOrFail($payment->id);
            if (! $this->availableActions($payment->submission, $payment)['can_verify']) {
                throw new DomainException('Pembayaran tidak sedang menunggu verifikasi.');
            }
            if ($payment->fileEntry?->virus_scan_status !== 'clean') {
                throw new DomainException('Bukti pembayaran belum lulus pemindaian keamanan.');
            }
            if ((int) str_replace('.', '', (string) $payment->amount_paid) < (int) str_replace('.', '', (string) $payment->amount)) {
                throw new DomainException('Nominal pembayaran belum memenuhi tagihan APC.');
            }

            return DB::transaction(function () use ($payment, $verifier, $role, $notes): ArticlePayment {
                $payment->update([
                    'status' => 'verified',
                    'verified_by' => $verifier->id,
                    'verified_at' => now(),
                    'verification_notes' => $notes ? trim($notes) : 'Pembayaran sah dan telah diverifikasi oleh dewan redaksi/pengelola jurnal.',
                    'version' => $payment->version + 1,
                ]);
                AuditLog::recordAction($verifier, $role, 'payment.verified', 'article_payment', $payment->id, $payment->submission->journal_id, ['submission_number' => $payment->submission->submission_number]);

                return $payment->fresh();
            });
        });
    }

    /**
     * Menolak bukti pembayaran yang tidak sesuai (misal buram, nominal salah).
     */
    public function rejectPayment(ArticlePayment $payment, User $verifier, string $role, string $reason): ArticlePayment
    {
        return DB::transaction(function () use ($payment, $verifier, $role, $reason) {
            PortalAccess::lockSubmission($payment->submission, $verifier, $role);
            $payment = ArticlePayment::query()->lockForUpdate()->findOrFail($payment->id);
            if (! $this->availableActions($payment->submission, $payment)['can_reject']) {
                throw new DomainException('Pembayaran tidak sedang menunggu verifikasi.');
            }

            if (trim($reason) === '') {
                throw new DomainException('Alasan penolakan bukti pembayaran wajib diisi.');
            }

            return DB::transaction(function () use ($payment, $verifier, $role, $reason): ArticlePayment {
                $payment->update([
                    'status' => 'rejected',
                    'verified_by' => $verifier->id,
                    'verified_at' => now(),
                    'verification_notes' => trim($reason),
                    'version' => $payment->version + 1,
                ]);
                AuditLog::recordAction($verifier, $role, 'payment.rejected', 'article_payment', $payment->id, $payment->submission->journal_id, ['submission_number' => $payment->submission->submission_number], trim($reason));

                $recipient = $payment->user?->email;
                if ($recipient) {
                    SendReviewNotice::dispatch(
                        $recipient,
                        'Bukti pembayaran APC perlu diperbaiki',
                        'Alasan penolakan dan formulir unggah ulang tersedia di portal penulis. '.route('author.submissions.show', $payment->submission_id)
                    );
                }

                return $payment->fresh();
            });
        });
    }

    /**
     * Memberikan pembebasan biaya (waiver / keringanan) kepada naskah.
     */
    public function waivePayment(ArticlePayment $payment, User $verifier, string $role, string $reason): ArticlePayment
    {
        return DB::transaction(function () use ($payment, $verifier, $role, $reason) {
            PortalAccess::lockSubmission($payment->submission, $verifier, $role);
            $payment = ArticlePayment::query()->lockForUpdate()->findOrFail($payment->id);

            if (! $this->availableActions($payment->submission, $payment)['can_waive']) {
                throw new DomainException('Tagihan ini tidak dapat dibebaskan dari status pembayaran saat ini.');
            }

            if (trim($reason) === '') {
                throw new DomainException('Alasan pembebasan biaya (waiver) wajib diisi.');
            }

            return DB::transaction(function () use ($payment, $verifier, $role, $reason): ArticlePayment {
                $payment->update([
                    'status' => 'waived',
                    'verified_by' => $verifier->id,
                    'verified_at' => now(),
                    'verification_notes' => trim($reason),
                    'version' => $payment->version + 1,
                ]);
                AuditLog::recordAction($verifier, $role, 'payment.waived', 'article_payment', $payment->id, $payment->submission->journal_id, ['submission_number' => $payment->submission->submission_number], trim($reason));

                return $payment->fresh();
            });
        });
    }

    /**
     * Menentukan nominal APC default jurnal dalam format numeric.
     */
    public function determineApcAmount(Journal $journal): float
    {
        if (! empty($journal->apc_amount) && (float) $journal->apc_amount > 0) {
            return (float) $journal->apc_amount;
        }

        if (! empty($journal->apc_fee)) {
            $cleaned = preg_replace('/[^0-9]/', '', $journal->apc_fee);
            if (! empty($cleaned) && (float) $cleaned > 0) {
                return (float) $cleaned;
            }
        }

        return 500000.00; // Default nominal APC standar jika berbayar tapi tidak ditentukan
    }
}
