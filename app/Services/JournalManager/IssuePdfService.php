<?php

declare(strict_types=1);

namespace App\Services\JournalManager;

use App\Models\Issue;
use App\Services\PrivateFileService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;

class IssuePdfService
{
    public function __construct(private PrivateFileService $files) {}

    public function download(Issue $issue, bool $wholeVolume): BinaryFileResponse
    {
        $issues = Issue::where('journal_id', $issue->journal_id)
            ->when($wholeVolume, fn ($query) => $query->where('volume', $issue->volume),
                fn ($query) => $query->whereKey($issue->id))
            ->with('issueArticles.submission.activeGalley.file')
            ->get()->sortBy('number', SORT_NATURAL);

        $dir = sys_get_temp_dir().'/sirida-'.Str::uuid();
        File::makeDirectory($dir, 0700);
        try {
            $inputs = [];
            foreach ($issues as $edition) {
                foreach ($edition->issueArticles as $entry) {
                    $submission = $entry->submission;
                    abort_unless($submission && $submission->journal_id === $issue->journal_id, 409);
                    $galley = $submission->activeGalley;
                    abort_unless($galley?->format === 'pdf' && $galley->file, 409,
                        "Galai PDF untuk {$submission->title} belum tersedia.");
                    $file = $galley->file;
                    $stream = $this->files->verifiedDisk($file)->readStream($file->storage_path);
                    abort_unless(is_resource($stream), 404);
                    $path = $dir.'/'.count($inputs).'.pdf';
                    try {
                        abort_unless(fread($stream, 5) === '%PDF-', 409, 'Isi berkas galai bukan PDF.');
                        abort_if(file_put_contents($path, '%PDF-') === false, 503);
                        abort_if(file_put_contents($path, $stream, FILE_APPEND) === false, 503);
                    } finally {
                        fclose($stream);
                    }
                    abort_unless(hash_equals((string) $galley->checksum_sha256, hash_file('sha256', $path)), 409);
                    $inputs[] = $path;
                }
            }

            abort_if($inputs === [], 409, 'Daftar isi masih kosong.');
            $output = tempnam($dir, 'hasil-');
            abort_if($output === false, 503);
            $process = new Process(['gs', '-dSAFER', '-dBATCH', '-dNOPAUSE', '-dPDFSTOPONERROR', '-sDEVICE=pdfwrite', '-sOutputFile='.$output, ...$inputs]);
            $process->setTimeout(120)->run();
            abort_unless($process->isSuccessful() && filesize($output) > 0, 503, 'PDF gabungan belum dapat dibuat.');
            $name = Str::slug('volume-'.$issue->volume.($wholeVolume ? '' : '-nomor-'.$issue->number)).'.pdf';
            $response = response()->download($output, $name, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
            $response->deleteFileAfterSend();
            register_shutdown_function(static function () use ($dir) {
                File::deleteDirectory($dir);
            });

            return $response;
        } catch (\Throwable $exception) {
            File::deleteDirectory($dir);
            throw $exception;
        }
    }
}
