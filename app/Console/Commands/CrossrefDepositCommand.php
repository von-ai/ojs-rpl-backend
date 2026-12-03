<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Issue;
use App\Services\Crossref\CrossrefDepositService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class CrossrefDepositCommand extends Command
{
    protected $signature = 'crossref:deposit {issue : ID edisi} {--dry-run : Cetak XML deposit tanpa mengirim ke Crossref}';

    protected $description = 'Daftarkan ulang DOI satu edisi terbit ke Crossref, atau cetak XML-nya dengan --dry-run';

    public function handle(CrossrefDepositService $crossref): int
    {
        $issue = Issue::query()->find($this->argument('issue'));
        if (! $issue) {
            $this->error('Edisi tidak ditemukan.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            try {
                $this->line($crossref->buildXml($issue, 'dry-run-'.now()->utc()->format('YmdHis')));
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        if ($issue->status !== 'published') {
            $this->error('Hanya edisi yang sudah terbit yang dapat didepositkan.');

            return self::FAILURE;
        }
        if (! $crossref->enqueue($issue)) {
            $this->error('Tidak ada yang dijadwalkan: Crossref nonaktif/kredensial belum lengkap, atau edisi tidak memiliki artikel ber-DOI.');

            return self::FAILURE;
        }

        $this->info('Deposit dijadwalkan; worker outbox akan mengirimnya dalam satu menit.');

        return self::SUCCESS;
    }
}
