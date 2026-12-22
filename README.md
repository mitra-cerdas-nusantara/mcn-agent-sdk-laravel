# `mcn/agent-sdk` — Laravel Tenant SDK for MCN Agent

Package Laravel resmi untuk menyambungkan aplikasi tenant ke **MCN Agent** melalui protokol **MCN-Signed MCP** (`docs/sdk-protocol.md`).

> **Panduan lengkap langkah demi langkah:** lihat [`docs/sdk-laravel-quickstart.md`](../../docs/sdk-laravel-quickstart.md).

## Instalasi

```bash
composer require mcn/agent-sdk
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
```

Verifikasi konfigurasi dengan:

```bash
php artisan mcn:doctor
```

## Menulis Tool Pertama

Gunakan `Mcn::tool()` (misalnya di `AppServiceProvider::boot`) atau buat kelas turunan `Mcn\AgentSdk\Tools\McnTool` di `app/Mcn/Tools/`:

```php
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
php artisan mcn:tools --run=cek_status_pengajuan --as=staff-1 --args='{"kode":"KJ-2026-001"}'
```

## Menjalankan Tes Paket & Suite Kesesuaian

Tes Pest paket:

```bash
cd sdk/laravel
php vendor/bin/pest
```

Menjalankan suite kesesuaian (`sdk/conformance/run.mjs`) terhadap workbench Orchestra Testbench:

```bash
# Linux / macOS (aktifkan worker agar uji idempotency-inflight-conflict berjalan paralel)
cd sdk/laravel
PHP_CLI_SERVER_WORKERS=4 php vendor/bin/testbench serve --host=127.0.0.1 --port=8099

# Dari root repo
node sdk/conformance/run.mjs --url http://127.0.0.1:8099/mcn/mcp --jwks sdk/conformance/keys.json
```

> Catatan Windows: `php -S` bawaan di Windows berjalan single-threaded (`PHP_CLI_SERVER_WORKERS` hanya didukung di POSIX), sehingga untuk menguji `idempotency-inflight-conflict` secara paralel di Windows jalankan dua instance `testbench serve` di balik reverse proxy lokal.
