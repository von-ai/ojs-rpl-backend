<?php

declare(strict_types=1);

namespace App\Services\Oai;

use RuntimeException;

/**
 * Kesalahan protokol OAI-PMH. Kode mengikuti daftar resmi OAI-PMH 2.0 (§3.6)
 * dan dikembalikan sebagai elemen <error code="..."> dengan status HTTP 200.
 */
final class OaiException extends RuntimeException
{
    public function __construct(public readonly string $oaiCode, string $message)
    {
        parent::__construct($message);
    }
}
