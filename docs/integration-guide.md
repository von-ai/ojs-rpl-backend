# Panduan Integrasi Eksternal SIRIDA 1.0.0

Aplikasi SIRIDA mengadopsi arsitektur **Modular Monolith Laravel 13 (Blade + ViewModel Pattern OOP)**. Antarmuka pengguna internal (penyerahan naskah, review, copyedit, penerbitan) berkomunikasi langsung dengan server melalui sesi stateful web (`auth:web`) tanpa perantara REST API atau Bearer token.

Dokumen ini memuat panduan integrasi sistem terhadap antarmuka dan layanan eksternal:

---

## 1. Protokol OAI-PMH 2.0 (`/oai`)

Untuk mendukung pengindeksan artikel ilmiah otomatis oleh mesin perayap dan agregator (seperti Google Scholar, SINTA, Garuda, dan DOAJ), SIRIDA menyediakan antarmuka OAI-PMH 2.0 berbasis XML. Implementasi: `OaiPmhController`, `App\Services\Oai\OaiPmhService`, konfigurasi `config/oai.php`.

* **Transport:** HTTP GET dan POST form-encoded pada rute `/oai` (dikecualikan dari CSRF karena hanya membaca data publik; dibatasi 60 permintaan/menit per IP).
* **Format Metadata:** Dublin Core (`oai_dc`).
* **Verbs:** `Identify`, `ListMetadataFormats`, `ListSets`, `ListIdentifiers`, `ListRecords`, `GetRecord`.
* **Cakupan data:** hanya artikel berstatus `published` pada jurnal aktif (kriteria sama dengan portal publik). Satu jurnal = satu set (`setSpec` = slug jurnal). Naskah privat, `in_press`, `retracted`, dan jurnal nonaktif tidak pernah muncul. `deletedRecord` = `no`.
* **Identifier:** `oai:<OAI_REPOSITORY_IDENTIFIER>:<id artikel>`. Jangan mengubah `OAI_REPOSITORY_IDENTIFIER` setelah dipanen.
* **Datestamp:** `updated_at` artikel (UTC), granularitas `YYYY-MM-DDThh:mm:ssZ`. Argumen `from`/`until` mendukung kedua granularitas.
* **Pemaketan:** `resumptionToken` tanpa status di server (kriteria + offset, ditandatangani HMAC dengan `APP_KEY`); ukuran halaman `OAI_PAGE_SIZE` (default 100). Token yang dipalsukan atau milik verb lain ditolak dengan `badResumptionToken`.
* **Dublin Core:** `title`, `creator` (Nama Keluarga, Nama Depan), `subject` (kata kunci), `description` (abstrak), `publisher`, `date`, `type`, `format`, `identifier` (URL artikel dan `https://doi.org/<doi>` bila ada), `source` (jurnal, ISSN, volume/nomor), `rights` (lisensi).
* **Perilaku error:** sesuai OAI-PMH 2.0 §3.6, kegagalan dikembalikan sebagai `<error code="...">` dengan HTTP 200. Kode yang dipakai: `badVerb`, `badArgument`, `badResumptionToken`, `cannotDisseminateFormat`, `idDoesNotExist`, `noRecordsMatch`, `noSetHierarchy`. Argumen atau `verb` yang berulang ditolak.

---

## 2. Autentikasi Eksternal ORCID (OAuth 2.0)

SIRIDA memverifikasi kepemilikan ORCID iD dengan alur OAuth 2.0 Authorization Code (scope `/authenticate`). Implementasi: `Auth\OrcidController`, `Identity\OrcidService`, tabel `orcid_connections`.

* **Aktivasi:** isi `ORCID_CLIENT_ID`, `ORCID_CLIENT_SECRET`, `ORCID_REDIRECT_URI` (`<APP_URL>/auth/orcid/callback`), dan `ORCID_SANDBOX=true` untuk sandbox. Tanpa kredensial, tombol dan halaman tautan menampilkan bahwa integrasi belum aktif.
* **Menautkan:** pengguna masuk membuka `Akun ORCID` (`/account/orcid`) lalu `Tautkan ORCID iD`. State acak 40 karakter disimpan di sesi dan **sekali pakai**; `code` ditukar ke `/oauth/token`. Hanya ORCID iD (divalidasi format dan checksum ISO 7064 mod 11-2) dan nama tampilan yang disimpan; token akses dibuang.
* **Aturan:** satu ORCID iD hanya untuk satu akun (`409`), satu akun satu iD (menautkan ulang menggantikan), putus tautan tersedia, semua aksi masuk `audit_logs`.
* **Masuk dengan ORCID:** `/auth/orcid/login` hanya meloloskan akun yang sudah tertaut, aktif, email terverifikasi, dan tidak sedang terkunci (lockout 15 menit tetap berlaku). Sesi dicatat di `auth_sessions` seperti login biasa.
* **Validasi kontributor:** field ORCID iD pada pengajuan naskah kini memeriksa checksum, bukan hanya format. ORCID dengan checksum salah juga tidak dikirim ke Crossref.

---

## 3. Registrasi DOI Crossref (Transactional Outbox Worker)

Pendaftaran DOI dijalankan asinkron agar penerbitan edisi tidak bergantung pada Crossref. Implementasi: `Crossref\CrossrefMetadataBuilder`, `Crossref\CrossrefDepositService`, tabel `crossref_deposits`, perintah `crossref:deposit`.

* **Penetapan DOI:** DOI artikel dibentuk saat artikel masuk edisi (`<doi_prefix edisi>.<nomor urut>`, prefix harus berformat `10.NNNN/...`) dan disimpan di `issue_articles.doi`.
* **Pemicu:** `publishIssue` mencatat pesan `crossref.deposit` ke `outbox_messages` dalam transaksi yang sama dengan penerbitan (hanya bila `CROSSREF_ENABLED=true`, kredensial lengkap, dan ada artikel ber-DOI).
* **Worker:** `ProcessOutboxJob` (tiap menit) menyusun XML Crossref 5.3.1 (jurnal, edisi, artikel, kontributor, ORCID, abstrak JATS, lisensi AccessIndicators, halaman, `doi_data`) lalu POST multipart `doMDUpload` ke `https://test.crossref.org/servlet/deposit` (`CROSSREF_TEST_MODE=true`) atau `https://doi.crossref.org/servlet/deposit`.
* **Retry:** timeout, kegagalan koneksi, HTTP 5xx/408/429 dijadwalkan ulang (backoff 5 dan 10 menit, maksimal 3 percobaan). HTTP 401/403 (kredensial) dan 4xx lain, DOI tidak sah, atau edisi tanpa artikel layak gagal permanen tanpa diulang. DOI selalu sama antarpercobaan; `batch_id` baru per percobaan. Riwayat tiap percobaan ada di `crossref_deposits` (status, HTTP status, kutipan respons; kredensial tidak pernah disimpan).
* **Isolasi kegagalan:** gagalnya deposit tidak membatalkan atau mengubah status terbit artikel.
* **Operasi manual:** `php artisan crossref:deposit <id-edisi> --dry-run` mencetak XML tanpa akun Crossref; tanpa `--dry-run` menjadwalkan deposit ulang.
* **Makna `submitted`:** Crossref menerima berkas (HTTP 2xx). Hasil pemrosesan akhir (DOI terdaftar atau galat skema) dikirim Crossref ke email depositor dan **belum** dibaca otomatis oleh SIRIDA.

---

## Batasan pengujian dan verifikasi

Semua tes berjalan otomatis tanpa jaringan (`composer test`). Yang terbukti dan yang belum:

| Integrasi | Terbukti oleh tes otomatis | Belum terbukti (butuh akun/izin di luar kapasitas proyek) |
| --- | --- | --- |
| OAI-PMH | Seluruh verb dan kode error; respons divalidasi terhadap XSD resmi OAI-PMH 2.0, `oai_dc`, dan `oai-identifier` (fixture di `tests/Fixtures/oai`); pemaketan, filter, tidak ada kebocoran data privat | Pemanenan oleh agregator sungguhan (Google Scholar, SINTA, Garuda, DOAJ) dan validator OAI publik terhadap instance yang dapat diakses internet |
| ORCID | Logika OAuth kita dengan HTTP palsu: URL otorisasi, state sekali pakai, penukaran kode, penolakan, unik per akun, kelayakan login, audit | Alur sungguhan ke `orcid.org` atau `sandbox.orcid.org`: butuh client ID/secret yang didaftarkan dan redirect URI yang sah. Bentuk respons ORCID diasumsikan dari dokumentasi publik ORCID |
| Crossref | XML valid terhadap XSD Crossref 5.3.1 (fixture di `tests/Fixtures/crossref`), isi berkas multipart yang dikirim, retry/backoff, kegagalan permanen, antrean outbox saat publikasi | Deposit sungguhan: butuh keanggotaan atau sponsor Crossref (berbayar), DOI prefix, dan akun deposit, bahkan untuk `test.crossref.org`. Penerimaan XML oleh server Crossref, hasil pemrosesan, dan registrasi DOI nyata belum pernah diuji |

Karena itu, status fitur Crossref dan ORCID adalah **diimplementasikan dan diuji terhadap spesifikasi publik, belum diuji terhadap layanan asli**. Sebelum produksi, jalankan satu deposit ke `test.crossref.org` dan satu alur ORCID sandbox dengan kredensial institusi.

---

## 4. Penyimpanan Berkas & Direct Upload Azure Blob Storage

Untuk efisiensi bandwidth server dan penanganan berkas manuskrip/galai hingga 20 MiB:

* **Generasi SAS URL:** Pengguna meminta izin upload untuk berkas naskah. Server memvalidasi hak akses dan menghasilkan Shared Access Signature (SAS) URL yang memiliki masa berlaku terbatas (15 menit) dan izin tulis privat (`sp=w`).
* **Direct Upload:** Browser mengunggah byte berkas langsung ke Azure Blob Storage melalui protokol HTTPS PUT ke SAS URL.
* **Validasi & Pemindaian:**
  * Microsoft Defender for Storage memindai malware secara near real-time di lingkungan Azure.
  * Server Laravel memverifikasi checksum SHA-256 dan ukuran berkas setelah unggahan selesai.
  * Berkas dengan deteksi ancaman diberi status `quarantine` dan dilarang masuk ke alur review.
* **Lingkungan Lokal:** Menggunakan emulator Azurite pada port 10000 dengan adapter Flysystem lokal.

---

## 5. Email Transaksional (SMTP)

* **Produksi:** Azure Communication Services (ACS) Email melalui protokol SMTP TLS Port 587.
* **Lokal / Pengujian:** Mailpit Container pada port SMTP 1025 dan Web UI port 8025 untuk inspeksi email registrasi dan verifikasi.
* **Ketahanan Antrean:** Email dimasukkan ke antrean database `identity` dalam satu transaksi pendaftaran (`beforeCommit`) sehingga kegagalan proses tidak menyebabkan data email hilang.
