<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Kegagalan sementara saat memproses pesan outbox (timeout, 5xx, rate limit pada layanan eksternal).
 * Pemroses outbox menjadwalkan ulang pesan dengan backoff alih-alih menandainya gagal permanen.
 */
class RetryableOutboxException extends RuntimeException {}
