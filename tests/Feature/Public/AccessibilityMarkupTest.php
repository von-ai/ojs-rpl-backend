<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Menjaga perbaikan pelanggaran axe-core WCAG 2.1 AA pada TC-56 agar tidak kembali.
 */
class AccessibilityMarkupTest extends TestCase
{
    use RefreshDatabase;

    public function test_ringkasan_statistik_beranda_tidak_memakai_daftar_definisi_tidak_valid(): void
    {
        $this->withoutVite();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringNotContainsString('<dl class="grid grid-cols-2 lg:grid-cols-4', $html);
        $this->assertStringContainsString('aria-label="Ringkasan statistik portal jurnal"', $html);
    }

    public function test_footer_dan_halaman_login_memakai_kontras_warna_yang_cukup(): void
    {
        $this->withoutVite();

        $footer = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('text-[11px] text-gray-400 space-y-0.5', $footer);

        $login = $this->get('/login')->assertOk()->getContent();
        $this->assertStringNotContainsString('font-bold text-brand-logo leading-tight tracking-tight', $login);
    }
}
