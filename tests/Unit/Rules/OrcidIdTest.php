<?php

declare(strict_types=1);

namespace Tests\Unit\Rules;

use App\Rules\OrcidId;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrcidIdTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function orcidProvider(): array
    {
        return [
            'contoh resmi ORCID' => ['0000-0002-1825-0097', true],
            'contoh resmi lain' => ['0000-0001-5109-3700', true],
            'checksum X' => ['0000-0002-1694-233X', true],
            'checksum salah' => ['0000-0002-1825-0098', false],
            'semua nol salah' => ['0000-0000-0000-0000', false],
            'tanpa tanda hubung' => ['0000000218250097', false],
            'huruf kecil x' => ['0000-0002-1694-233x', false],
            'terlalu pendek' => ['0000-0002-1825-009', false],
            'kosong' => ['', false],
        ];
    }

    #[DataProvider('orcidProvider')]
    public function test_checksum_orcid(string $orcid, bool $expected): void
    {
        $this->assertSame($expected, OrcidId::isValid($orcid));
    }

    public function test_aturan_melaporkan_satu_pesan_saja_per_kegagalan(): void
    {
        $rules = ['orcid' => ['nullable', 'string', 'regex:/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', new OrcidId]];

        $this->assertTrue(Validator::make(['orcid' => '0000-0002-1825-0097'], $rules)->passes());
        $this->assertTrue(Validator::make(['orcid' => ''], $rules)->passes());
        $this->assertCount(1, Validator::make(['orcid' => '0000-0002-1825-0098'], $rules)->errors()->get('orcid'));
        $this->assertCount(1, Validator::make(['orcid' => 'bukan-orcid'], $rules)->errors()->get('orcid'));
    }
}
