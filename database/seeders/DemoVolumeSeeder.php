<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\FileEntry;
use App\Models\Galley;
use App\Models\Issue;
use App\Models\IssueArticle;
use App\Models\Journal;
use App\Models\Submission;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DemoVolumeSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new \RuntimeException('Volume demonstrasi hanya tersedia untuk lingkungan demo.');
        }

        $journal = Journal::where('slug', 'sirida-makassar')->firstOrFail();
        $author = $journal->userRoles()->where('role_code', 'author')->firstOrFail()->user;
        DB::transaction(function () use ($journal, $author) {
            foreach ([1 => 'Pemetaan Waktu Tunggu Layanan Kelurahan', 2 => 'Sebaran Ruang Terbuka di Kawasan Pesisir'] as $number => $title) {
                $issue = Issue::firstOrCreate([
                    'journal_id' => $journal->id, 'volume' => 'Demo', 'number' => (string) $number, 'year' => 2026,
                ], ['title' => "Simulasi Mitra — Edisi {$number}", 'status' => 'draft']);
                $submission = Submission::firstOrCreate(['submission_number' => "DEMO-VOL-0{$number}"], [
                    'journal_id' => $journal->id, 'author_id' => $author->id, 'section_id' => $journal->sections()->firstOrFail()->id,
                    'title' => $title, 'abstract' => 'Contoh naskah untuk demonstrasi portal jurnal.', 'status' => 'in_production',
                ]);
                $path = "demo/volume-mitra/edisi-{$number}.pdf";
                $bytes = file_get_contents(__DIR__."/fixtures/volume-demo/edisi-{$number}.pdf");
                if (! Storage::disk('local')->put($path, $bytes)) {
                    throw new \RuntimeException('PDF demonstrasi gagal disimpan.');
                }
                $file = FileEntry::firstOrCreate(['storage_disk' => 'local', 'storage_path' => $path], [
                    'original_name' => basename($path), 'mime_type' => 'application/pdf', 'byte_size' => strlen($bytes),
                    'checksum_sha256' => hash('sha256', $bytes), 'virus_scan_status' => 'clean', 'created_by' => $author->id,
                ]);
                Galley::firstOrCreate(['submission_id' => $submission->id, 'file_id' => $file->id], [
                    'label' => 'Galai demonstrasi', 'format' => 'pdf', 'stage' => 'proofreading', 'status' => 'active', 'checksum_sha256' => $file->checksum_sha256, 'version' => 1,
                ]);
                IssueArticle::firstOrCreate(['issue_id' => $issue->id, 'submission_id' => $submission->id], ['position' => 1]);
            }
        });
    }
}
