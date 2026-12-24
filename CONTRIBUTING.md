# Kontribusi ke `mcn/agent-sdk`

Contoh kode di halaman `/docs/sdk` MCN berasal dari `workbench/app/Mcn/DocsExamples.php` dan diuji di `tests/Feature/DocsExamplesTest.php`. Ubah keduanya bersama halaman itu.

## Menjalankan workbench

Workbench adalah aplikasi Laravel contoh di dalam repo ini. Jalankan lewat skrip, bukan `testbench serve`:

```powershell
# Windows PowerShell
$env:MCN_URL="http://localhost:3001"
$env:MCN_ENDPOINT_URL="http://127.0.0.1:8099/mcn/mcp"
.\scripts\serve-workbench.ps1            # -Port 8099, -NoSeed untuk mempertahankan data
```

```bash
# Linux / macOS
MCN_URL=http://localhost:3001 scripts/serve-workbench.sh   # --port 8099, --no-seed
```

Skrip menjalankan `migrate:fresh` + seeder ke `storage/workbench.sqlite` (di-gitignore), lalu `php -S` dengan `variables_order=EGPCS`. Alasannya: dengan `variables_order=GPCS` (bawaan banyak `php.ini`), `env()` kosong di request HTTP sehingga `MCN_URL` diam-diam diabaikan, dan database default testbench (SQLite `:memory:`) hilang sebelum server jalan.

Buka `http://127.0.0.1:8099/` untuk melihat `issuer`, `audience`, `jwks_uri`, dan koneksi database yang **benar-benar dipakai server HTTP** (hanya tampil saat `app.debug`). `mcn:doctor` hanya memeriksa jalur CLI. Kosongkan `MCN_URL` untuk memakai nilai default suite kesesuaian.

## Menjalankan Tes Pest & Suite Kesesuaian

Pasang dependensi dev lalu jalankan tes Pest:

```bash
composer install
vendor/bin/pest
```

Menjalankan suite kesesuaian (`conformance/run.mjs`, di-pin ke protokol versi `1` sesuai `conformance/PROTOCOL_VERSION`) terhadap workbench Orchestra Testbench:

```bash
# Jendela tanpa MCN_URL. Skrip .sh sudah memakai PHP_CLI_SERVER_WORKERS=4
# agar uji idempotency-inflight-conflict berjalan paralel.
scripts/serve-workbench.sh          # Windows: .\scripts\serve-workbench.ps1

# Di terminal lain dari root repo SDK
node conformance/run.mjs --url http://127.0.0.1:8099/mcn/mcp --jwks conformance/keys.json
```

> **Catatan Windows:** `php -S` bawaan di Windows berjalan single-threaded (`PHP_CLI_SERVER_WORKERS` hanya didukung di POSIX), sehingga kasus `idempotency-inflight-conflict` pada suite kesesuaian dapat gagal saat dijalankan terhadap satu proses server. Untuk mengujinya secara paralel, jalankan suite di Linux/macOS atau WSL.

## Kontrak Protokol & Sinkronisasi Suite Kesesuaian

- **Kontrak protokol:** Lihat berkas `docs/sdk-protocol.md` di repositori monorepo `mcn-agent-bot` (versi protokol saat ini: `1`, tercatat di `conformance/PROTOCOL_VERSION`).
- **Sinkronisasi suite kesesuaian:** Repositori ini menyimpan salinan suite kesesuaian di `conformance/`. Untuk menyinkronkan ulang dari sumber kebenaran di monorepo `mcn-agent-bot`, jalankan dari root monorepo:

```bash
node scripts/sync-sdk-conformance.mjs /path/to/mcn-agent-sdk-laravel
```
