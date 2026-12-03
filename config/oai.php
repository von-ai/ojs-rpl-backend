<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | OAI-PMH 2.0 (endpoint /oai)
    |--------------------------------------------------------------------------
    |
    | Identifier repositori dipakai pada skema oai-identifier
    | (oai:<repository_identifier>:<id artikel>). Gunakan nama domain yang
    | stabil karena identifier ini tidak boleh berubah setelah dipanen.
    |
    */

    'repository_name' => env('OAI_REPOSITORY_NAME', 'SIRIDA - Sistem Informasi Riset dan Publikasi BRIDA Kota Makassar'),

    'repository_identifier' => env('OAI_REPOSITORY_IDENTIFIER', (string) parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),

    'admin_email' => env('OAI_ADMIN_EMAIL', env('MAIL_FROM_ADDRESS', 'no-reply@example.test')),

    // Jumlah rekaman maksimum per halaman ListRecords/ListIdentifiers.
    'page_size' => (int) env('OAI_PAGE_SIZE', 100),

];
