<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * ORCID iD: 16 karakter (empat blok) dengan digit terakhir berupa checksum
 * ISO 7064 mod 11-2 ('X' mewakili 10). Format yang salah ditangani aturan regex pemanggil.
 */
final class OrcidId implements ValidationRule
{
    public static function isValid(string $orcid): bool
    {
        if (! preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $orcid)) {
            return false;
        }

        $digits = str_replace('-', '', $orcid);
        $total = 0;
        foreach (str_split(substr($digits, 0, 15)) as $digit) {
            $total = ($total + (int) $digit) * 2;
        }
        $check = (12 - $total % 11) % 11;

        return $digits[15] === ($check === 10 ? 'X' : (string) $check);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Nilai kosong/format salah dilaporkan oleh aturan lain agar pesan tidak ganda.
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $value)) {
            return;
        }

        if (! self::isValid($value)) {
            $fail('ORCID iD tidak valid: digit pemeriksa (checksum) tidak cocok. Periksa kembali nomor Anda di orcid.org.');
        }
    }
}
