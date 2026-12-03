<?php

declare(strict_types=1);

namespace App\Services\SectionEditor;

use App\Jobs\SendReviewNotice;
use App\Models\AuditLog;
use App\Models\EditorialDecision;
use App\Models\FileEntry;
use App\Models\ReviewAssignment;
use App\Models\ReviewExtension;
use App\Models\ReviewReminder;
use App\Models\ReviewRound;
use App\Models\Submission;
use App\Models\User;
use App\Services\PortalAccess;
use App\Services\Reviewer\ReviewerService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class SectionEditorService
{
    /**
     * Mendapatkan daftar naskah yang ditugaskan kepada Section Editor.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getAssignedSubmissions(User $editor, array $filters = [], int $perPage = 10): LengthAwarePaginator
    {
        $query = Submission::query()
            ->whereHas('editorAssignments', function ($q) use ($editor) {
                $q->where('editor_id', $editor->id)
                    ->whereNull('revoked_at');
            })
            ->with([
                'author',
                'section',
                'currentReviewRound.assignments.reviewer',
                'currentReviewRound.assignments.review',
                'activeEditorAssignment.editor',
            ])
            ->latest('updated_at');

        // Filter status
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $status = $filters['status'];
            if ($status === 'in_review') {
                $query->whereIn('status', ['in_review', 'under_review']);
            } elseif ($status === 'reviewed') {
                $query->whereHas('currentReviewRound', function ($q) {
                    $q->whereHas('assignments', function ($qa) {
                        $qa->where('status', 'completed');
                    });
                });
            } else {
                $query->where('status', $status);
            }
        }

        // Pencarian teks judul / nomor pengajuan / nama penulis
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('submission_number', 'like', "%{$search}%")
                    ->orWhereHas('author', function ($qa) use ($search) {
                        $qa->where('full_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    });
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function openReviewRound(Submission $submission, User $editor, ReviewRoundOpeningInput $input): ReviewRound
    {
        $diskName = (string) config('filesecurity.disk', 'azure');
        $path = $input->anonymousFile->store('review-anonymous/'.$submission->id, $diskName);
        if (! is_string($path)) {
            throw new RuntimeException('Berkas anonim tidak dapat disimpan.');
        }

        try {
            return DB::transaction(function () use ($submission, $editor, $input, $diskName, $path): ReviewRound {
                $file = FileEntry::create([
                    'storage_disk' => $diskName,
                    'storage_path' => $path,
                    'original_name' => 'manuskrip-anonim.'.$input->anonymousFile->extension(),
                    'mime_type' => $input->anonymousFile->getMimeType(),
                    'byte_size' => (int) Storage::disk($diskName)->size($path),
                    'checksum_sha256' => hash_file('sha256', $input->anonymousFile->getRealPath()),
                    'virus_scan_status' => 'pending',
                    'created_by' => $editor->id,
                ]);

                return $this->ensureActiveReviewRound(
                    $submission,
                    $editor,
                    $file,
                    $input->reviewerTitle,
                    $input->reviewerAbstract,
                    $input->note,
                );
            });
        } catch (\Throwable $exception) {
            Storage::disk($diskName)->delete($path);
            throw $exception;
        }
    }

    private function ensureActiveReviewRound(Submission $submission, User $editor, FileEntry $anonymousFile, string $reviewerTitle, string $reviewerAbstract, ?string $note): ReviewRound
    {
        return DB::transaction(function () use ($submission, $editor, $note, $anonymousFile, $reviewerTitle, $reviewerAbstract) {
            $submission = PortalAccess::lockSubmission($submission, $editor, 'section_editor');
            if (! in_array($submission->status, ['submitted', 'in_review', 'under_review', 'revisions_requested'], true)) {
                throw new InvalidArgumentException('Status naskah tidak mengizinkan putaran telaah baru.');
            }
            $active = $submission->reviewRounds()->where('status', 'active')->first();
            $replaceUnsafeRound = $active && ! $active->hasDistinctAnonymizedFile();
            if ($active && ! $replaceUnsafeRound && $active->activeAssignments()->exists()) {
                throw new InvalidArgumentException('Selesaikan penugasan pada putaran aktif sebelum membuka putaran baru.');
            }
            $primary = $submission->files()->with('file')->whereIn('genre', ['manuscript', 'revision'])->latest('created_at')->first()?->file;
            if (! $primary || ! $reviewerTitle || ! $reviewerAbstract) {
                throw new InvalidArgumentException('Naskah acuan, judul anonim, dan abstrak anonim wajib tersedia.');
            }
            $round = new ReviewRound([
                'submission_id' => $submission->id,
                'round' => (int) $submission->reviewRounds()->max('round') + 1,
                'manuscript_file_id' => $primary->id,
                'manuscript_checksum' => $primary->checksum_sha256,
                'anonymized_file_id' => $anonymousFile->id,
                'anonymized_checksum' => $anonymousFile->checksum_sha256,
                'reviewer_title' => $reviewerTitle,
                'reviewer_abstract' => $reviewerAbstract,
                'rubric_snapshot' => app(ReviewerService::class)->getDefaultRubricCriteria(),
                'minimum_completed_reviews' => 2,
                'status' => 'active', 'version' => 1, 'review_type' => 'double_blind', 'note' => $note,
            ]);
            $round->setRelation('manuscriptFile', $primary);
            $round->setRelation('anonymizedFile', $anonymousFile);
            if (! $round->hasDistinctAnonymizedFile()) {
                throw new InvalidArgumentException('Berkas anonim harus berbeda isinya dari naskah acuan.');
            }
            // Editorial confirmation plus a conservative identity check prevents copying raw metadata blindly.
            foreach ($submission->contributors as $contributor) {
                foreach ([$contributor->full_name, $contributor->email] as $identity) {
                    if ($identity && mb_strlen($identity) > 3 && (mb_stripos($reviewerTitle, $identity) !== false || mb_stripos($reviewerAbstract, $identity) !== false)) {
                        throw new InvalidArgumentException('Identitas kontributor masih tercantum dalam proyeksi anonim.');
                    }
                }
            }
            if ($active) {
                if ($replaceUnsafeRound) {
                    $active->activeAssignments()->update(['status' => 'cancelled', 'version' => DB::raw('version + 1')]);
                }
                $active->update(['status' => 'closed', 'closed_at' => now(), 'version' => $active->version + 1]);
            }

            if ($submission->status === 'submitted') {
                $submission->update(['status' => 'in_review']);
            }

            $round->save();

            return $round;
        });
    }

    /**
     * Mengundang / menugaskan reviewer ke putaran review aktif (UC-11).
     *
     * @param  array{response_due_at: string|Carbon, review_due_at: string|Carbon, invitation_message?: ?string}  $data
     */
    public function assignReviewer(ReviewRound $round, User $reviewer, array $data, User $actor): ReviewAssignment
    {
        return DB::transaction(function () use ($round, $reviewer, $data, $actor) {
            PortalAccess::lockSubmission($round->submission, $actor, 'section_editor');
            $round = ReviewRound::query()->lockForUpdate()->findOrFail($round->id);
            if ($round->status !== 'active') {
                throw new InvalidArgumentException('Putaran telaah sudah ditutup.');
            }

            if (! $round->hasDistinctAnonymizedFile()) {
                throw new InvalidArgumentException('Siapkan putaran dengan berkas anonim yang berbeda dari naskah acuan.');
            }
            if ($round->anonymizedFile->virus_scan_status !== 'clean') {
                throw new InvalidArgumentException('Berkas anonim terpisah harus selesai dipindai sebelum reviewer diundang.');
            }

            // 1. Guard: Pencegahan konflik kepentingan / self-review (Penulis tidak boleh menelaah naskahnya sendiri)
            $authorId = $round->submission->author_id;
            if ($reviewer->id === $authorId || $round->submission->contributors()->where(fn ($q) => $q->where('user_id', $reviewer->id)->orWhere('email', $reviewer->email))->exists()) {
                throw new InvalidArgumentException('Penulis naskah tidak dapat ditugaskan sebagai mitra bestari (konflik kepentingan/self-review).');
            }

            if (! $this->eligibleReviewers($round->submission)->whereKey($reviewer->id)->exists()) {
                throw new InvalidArgumentException('Reviewer harus aktif, terverifikasi, dan terdaftar pada jurnal ini.');
            }

            // 2. Guard: Pencegahan penugasan ganda aktif di putaran yang sama (live_slot check)
            $existingActive = $round->assignments()
                ->where('reviewer_id', $reviewer->id)
                ->whereIn('status', ['invited', 'accepted', 'overdue'])
                ->exists();

            if ($existingActive) {
                throw new InvalidArgumentException('Mitra bestari ini sudah memiliki penugasan aktif pada putaran telaah ini.');
            }

            // 3. Validasi tanggal deadline
            $responseDue = Carbon::parse($data['response_due_at'])->utc();
            $reviewDue = Carbon::parse($data['review_due_at'])->utc();

            if ($responseDue->lessThanOrEqualTo(now()) || $reviewDue->lessThanOrEqualTo($responseDue)) {
                throw new InvalidArgumentException('Batas waktu telaah (review due date) harus setelah batas waktu respon (response due date).');
            }

            $assignment = ReviewAssignment::create([
                'review_round_id' => $round->id,
                'reviewer_id' => $reviewer->id,
                'status' => 'invited',
                'response_due_at' => $responseDue,
                'review_due_at' => $reviewDue,
                'deadline_version' => 1,
                'version' => 1,
                'invitation_message' => $data['invitation_message'] ?? null,
            ]);

            AuditLog::recordAction($actor, 'section_editor', 'review.reviewer_assigned', 'review_assignment', $assignment->id, $round->submission->journal_id, [
                'reviewer_id' => $reviewer->id,
                'submission_number' => $round->submission->submission_number,
            ]);

            SendReviewNotice::dispatch($reviewer->email, 'Undangan telaah naskah SIRIDA',
                'Anda diundang menelaah naskah anonim: '.$round->reviewer_title."\n".route('reviewer.assignments.show', $assignment->id));

            // Mutasi status naskah menjadi under_review
            $submission = $round->submission;
            if ($submission->status !== 'under_review') {
                $submission->update(['status' => 'under_review']);
            }

            return $assignment;
        });
    }

    /**
     * Membatalkan undangan reviewer (UC-11: cancellation hanya untuk status 'invited').
     */
    public function cancelInvitation(ReviewAssignment $assignment, User $actor, ?string $reason = null): ReviewAssignment
    {
        return DB::transaction(function () use ($assignment, $actor) {
            $assignment = ReviewAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            PortalAccess::lockSubmission($assignment->reviewRound->submission, $actor, 'section_editor');

            if ($assignment->status !== 'invited') {
                throw new InvalidArgumentException('Pembatalan penugasan hanya diizinkan untuk undangan yang masih berstatus invited.');
            }

            return DB::transaction(function () use ($assignment): ReviewAssignment {
                $assignment->update([
                    'status' => 'cancelled',
                    'version' => $assignment->version + 1,
                ]);

                return $assignment;
            });
        });
    }

    /**
     * Mengambil keputusan atas permohonan perpanjangan waktu telaah reviewer (UC-08 & Mesin Waktu).
     */
    public function decideExtension(ReviewExtension $extension, string $decision, ?string $reason, User $editor): ReviewExtension
    {
        return DB::transaction(function () use ($extension, $decision, $reason, $editor) {
            $assignment = ReviewAssignment::findOrFail($extension->assignment_id);
            PortalAccess::lockSubmission($assignment->reviewRound->submission, $editor, 'section_editor');
            $assignment = ReviewAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            $extension = ReviewExtension::query()->lockForUpdate()->findOrFail($extension->id);
            if ($assignment->reviewRound->status !== 'active' || ! in_array($assignment->status, ['accepted', 'overdue'], true)) {
                throw new InvalidArgumentException('Penugasan telaah sudah ditutup.');
            }
            if ($decision === 'approved' && ($extension->requested_due_at->lte(now()) || $extension->requested_due_at->lte($assignment->review_due_at))) {
                throw new InvalidArgumentException('Tanggal perpanjangan sudah tidak berlaku.');
            }

            if ($extension->status !== 'pending') {
                throw new InvalidArgumentException('Permohonan perpanjangan waktu ini sudah pernah diputuskan sebelumnya.');
            }

            if (! in_array($decision, ['approved', 'rejected'], true)) {
                throw new InvalidArgumentException('Keputusan perpanjangan waktu harus approved atau rejected.');
            }

            return DB::transaction(function () use ($extension, $decision, $reason, $editor): ReviewExtension {
                $assignment = $extension->assignment;
                $previousDueAt = $assignment->review_due_at;

                $extension->update([
                    'status' => $decision,
                    'decided_by' => $editor->id,
                    'decision_reason' => $reason,
                    'decided_at' => Carbon::now('UTC'),
                    'version' => $extension->version + 1,
                ]);

                if ($decision === 'approved') {
                    // Perpanjang deadline dan pulihkan status jika sebelumnya overdue
                    $newStatus = $assignment->status === 'overdue' ? 'accepted' : $assignment->status;

                    $assignment->update([
                        'review_due_at' => $extension->requested_due_at,
                        'deadline_version' => $assignment->deadline_version + 1,
                        'status' => $newStatus,
                        'version' => $assignment->version + 1,
                    ]);
                }

                $timestamp = now();
                DB::table('audit_logs')->insert([
                    'id' => (string) Str::ulid(),
                    'journal_id' => $assignment->reviewRound->submission->journal_id,
                    'actor_id' => $editor->id,
                    'actor_type' => 'user',
                    'effective_role' => 'section_editor',
                    'action' => 'review.extension.'.$decision,
                    'resource_type' => 'review_extension',
                    'resource_id' => $extension->id,
                    'before_after' => json_encode([
                        'before' => ['status' => 'pending', 'due_at' => $previousDueAt],
                        'after' => ['status' => $decision, 'due_at' => $assignment->review_due_at],
                    ], JSON_THROW_ON_ERROR),
                    'reason' => $reason,
                    'occurred_at' => $timestamp,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);

                return $extension;
            });
        });
    }

    /**
     * Mengirimkan surat pengingat (reminder) kepada reviewer.
     */
    public function sendReminder(ReviewAssignment $assignment, User $editor, ?string $message = null): ReviewReminder
    {
        return DB::transaction(function () use ($assignment, $editor, $message) {
            $assignment = ReviewAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            PortalAccess::lockSubmission($assignment->reviewRound->submission, $editor, 'section_editor');

            $reminder = ReviewReminder::create([
                'assignment_id' => $assignment->id,
                'sent_by' => $editor->id,
                'queued_at' => Carbon::now('UTC'),
                'delivery_status' => 'queued',
                'message' => $message ?? 'Pengingat batas waktu penelaahan naskah ilmiah.',
            ]);
            SendReviewNotice::dispatch($assignment->reviewer->email, 'Pengingat telaah SIRIDA', $reminder->message."\n".route('reviewer.assignments.show', $assignment->id), $reminder->id);

            return $reminder;
        });
    }

    /**
     * Mengirimkan rekomendasi editorial resmi Section Editor ke Pemimpin Redaksi (EIC).
     */
    public function submitRecommendation(
        ReviewRound $round,
        string $recommendation,
        string $note,
        User $editor,
        ?string $overrideReason = null
    ): ReviewRound {
        return DB::transaction(function () use ($round, $recommendation, $note, $editor, $overrideReason): ReviewRound {
            PortalAccess::lockSubmission($round->submission, $editor, 'section_editor');
            $round = ReviewRound::query()->lockForUpdate()->findOrFail($round->id);
            if ($round->status !== 'active') {
                throw new InvalidArgumentException('Putaran telaah sudah ditutup.');
            }

            $allowed = ['accept', 'revisions_required', 'resubmit', 'decline'];
            if (! in_array($recommendation, $allowed, true)) {
                throw new InvalidArgumentException('Rekomendasi editorial tidak valid.');
            }

            $completedCount = $round->completedReviewCount();
            $minReq = max(1, (int) $round->minimum_completed_reviews);
            $isQuorumMet = $completedCount >= $minReq;

            if (! $isQuorumMet) {
                $trimmedOverride = trim((string) $overrideReason);
                if (mb_strlen($trimmedOverride) < 10) {
                    throw new InvalidArgumentException("Kuorum telaah belum terpenuhi ({$completedCount}/{$minReq} review selesai). Pengajuan rekomendasi mendahului kuorum wajib menyertakan alasan dispensasi/override minimal 10 karakter.");
                }
            }

            $recommendationChanged = $round->se_recommendation !== $recommendation || $round->se_recommendation_note !== $note;
            $round->update([
                'se_recommendation' => $recommendation,
                'se_recommendation_note' => $note,
                'se_recommended_at' => Carbon::now('UTC'),
            ]);

            // Simpan draf keputusan editorial agar EIC dapat langsung menelaah dan menyetujui
            EditorialDecision::updateOrCreate(
                [
                    'submission_id' => $round->submission_id,
                    'review_round_id' => $round->id,
                    'status' => 'draft',
                ],
                [
                    'decided_by' => $editor->id,
                    'decision' => $recommendation,
                    'note_for_author' => $note,
                    'internal_note' => "Rekomendasi dari Section Editor {$editor->name}: {$note}",
                    'minimum_review_override_reason' => (! $isQuorumMet && ! empty($overrideReason)) ? trim($overrideReason) : null,
                    'version' => 1,
                ]
            );

            if ($recommendationChanged) {
                $editors = User::query()->where('status', 'active')->whereNotNull('email_verified_at')
                    ->whereHas('userRoles', fn ($query) => $query->where('role_code', 'editor_in_chief')
                        ->where('journal_id', $round->submission->journal_id))
                    ->pluck('email');
                foreach ($editors as $email) {
                    SendReviewNotice::dispatch(
                        $email,
                        'Rekomendasi telaah SIRIDA',
                        'Rekomendasi Editor Bagian tersedia di ruang kerja. '.route('eic.submissions.show', $round->submission_id)
                    );
                }
            }

            return $round;
        });
    }

    /** @return Collection<int, User> */
    public function getAvailableReviewers(Submission $submission): Collection
    {
        return $this->eligibleReviewers($submission)
            ->withCount([
                'reviewAssignments as active_reviews_count' => fn ($q) => $q->whereIn('status', ['invited', 'accepted', 'overdue']),
                'reviewAssignments as completed_reviews_count' => fn ($q) => $q->where('status', 'completed'),
            ])
            ->orderBy('full_name')
            ->get();
    }

    /** @return Builder<User> */
    private function eligibleReviewers(Submission $submission): Builder
    {
        return User::query()
            ->when($submission->author_id, fn ($query) => $query->where('id', '!=', $submission->author_id))
            ->where('status', 'active')
            ->whereNotNull('email_verified_at')
            ->whereNotIn('id', $submission->contributors()->select('user_id')->whereNotNull('user_id'))
            ->whereNotIn('email', $submission->contributors()->select('email')->whereNotNull('email'))
            ->whereHas('userRoles', fn ($query) => $query
                ->where('role_code', 'reviewer')
                ->where('journal_id', $submission->journal_id));
    }
}
