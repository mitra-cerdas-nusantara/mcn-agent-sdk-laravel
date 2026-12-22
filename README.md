# `mcn/agent-sdk` — Laravel Tenant SDK for MCN Agent

Package Laravel resmi untuk menyambungkan aplikasi tenant ke **MCN Agent** melalui protokol **MCN-Signed MCP** (spesifikasi kontrak: `docs/sdk-protocol.md` di repositori monorepo `mcn-agent-bot`).

Setiap panggilan tool dikirim oleh MCN dengan JWT ES256 yang diverifikasi terhadap JWKS MCN, sementara otorisasi data tetap ditegakkan oleh `Policy` dan `Gate` aplikasi Laravel Anda.

## Persyaratan

- PHP `>= 8.2`
- Laravel `11.x` atau `12.x`
- Akses baca ke repositori privat `mitra-cerdas-nusantara/mcn-agent-sdk-laravel` (deploy key atau token GitHub di `auth.json` yang diberikan oleh MCN)

## Instalasi via Composer VCS

Tambahkan blok `repositories` ke `composer.json` proyek Laravel Anda:

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "git@github.com:mitra-cerdas-nusantara/mcn-agent-sdk-laravel.git"
    }
  ]
}
```

Lalu pasang paket dan jalankan perintah setup:

```bash
composer require mcn/agent-sdk:^0.1
php artisan mcn:install
php artisan mcn:keys
```

Atur variabel lingkungan di `.env`:

```env
MCN_ISSUER=https://mcn.example.com
MCN_AUDIENCE=https://tenant.example.com/mcn/mcp
MCN_APP_PUBLIC_ID=app_xxx
MCN_HOST_TOKEN_KEY=/path/to/storage/app/mcn/host_token_private.pem
MCN_CACHE_STORE=redis
MCN_GUARD=web
```

Verifikasi konfigurasi dengan:

```bash
php artisan mcn:doctor
```

## Menulis Tool Pertama

Daftarkan tool menggunakan `Mcn::tool()` (misalnya di `AppServiceProvider::boot`) atau buat kelas turunan `Mcn\AgentSdk\Tools\McnTool` di `app/Mcn/Tools/`:

```php
use App\Models\Submission;
use Illuminate\Support\Facades\Gate;
use Mcn\AgentSdk\Facades\Mcn;

Mcn::tool('cek_status_pengajuan')
    ->describe('Cek status pengajuan berdasarkan kode.')
    ->param('kode', 'string', 'Kode pengajuan, contoh KJ-2026-001')
    ->risk('read')
    ->handle(function (array $args, $user) {
        $submission = Submission::where('code', $args['kode'])->firstOrFail();
        Gate::forUser($user)->authorize('view', $submission);
        return $submission->only('code', 'status');
    });
```

Uji lokal melalui jalur produksi (termasuk Policy):

```bash
php artisan mcn:tools
php artisan mcn:tools --run=cek_status_pengajuan --as=1 --args='{"kode":"KJ-2026-001"}'
```

## Menjalankan Tes Pest & Suite Kesesuaian

Pasang dependensi dev lalu jalankan tes Pest:

```bash
composer install
vendor/bin/pest
```

Menjalankan suite kesesuaian (`conformance/run.mjs`, di-pin ke protokol versi `1` sesuai `conformance/PROTOCOL_VERSION`) terhadap workbench Orchestra Testbench:

```bash
# Linux / macOS (aktifkan worker agar uji idempotency-inflight-conflict berjalan paralel)
PHP_CLI_SERVER_WORKERS=4 php vendor/bin/testbench serve --host=127.0.0.1 --port=8099

# Di terminal lain dari root repo SDK
node conformance/run.mjs --url http://127.0.0.1:8099/mcn/mcp --jwks conformance/keys.json
```

> **Catatan Windows:** `php -S` bawaan di Windows berjalan single-threaded (`PHP_CLI_SERVER_WORKERS` hanya didukung di POSIX), sehingga kasus `idempotency-inflight-conflict` pada suite kesesuaian dapat gagal saat dijalankan terhadap satu proses `testbench serve`. Untuk mengujinya secara paralel di Windows, jalankan dua instance `testbench serve` di balik reverse proxy lokal.

## Kontrak Protokol & Sinkronisasi Suite Kesesuaian

- **Kontrak protokol:** Lihat berkas `docs/sdk-protocol.md` di repositori monorepo `mcn-agent-bot` (versi protokol saat ini: `1`, tercatat di `conformance/PROTOCOL_VERSION`).
- **Sinkronisasi suite kesesuaian:** Repositori ini menyimpan salinan suite kesesuaian di `conformance/`. Untuk menyinkronkan ulang dari sumber kebenaran di monorepo `mcn-agent-bot`, jalankan dari root monorepo:

```bash
node scripts/sync-sdk-conformance.mjs /path/to/mcn-agent-sdk-laravel
```
