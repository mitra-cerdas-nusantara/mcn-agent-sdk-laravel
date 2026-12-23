# `mcn/agent-sdk` — Laravel Tenant SDK for MCN Agent

Package Laravel resmi untuk menyambungkan aplikasi tenant ke **MCN Agent** melalui protokol **MCN-Signed MCP** (spesifikasi kontrak: `docs/sdk-protocol.md` di repositori monorepo `mcn-agent-bot`).

Setiap panggilan tool dikirim oleh MCN dengan JWT ES256 yang diverifikasi terhadap JWKS MCN, sementara otorisasi data tetap ditegakkan oleh `Policy` dan `Gate` aplikasi Laravel Anda.

## Persyaratan

- PHP `>= 8.2`
- Laravel `11.x`, `12.x`, atau `13.x`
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
```

## Login user

Di dashboard MCN buka **Pengaturan App -> Login user**, klik **Buat secret**, lalu salin dua baris yang tampil ke `.env`. Nilainya hanya ditampilkan sekali.

```env
APP_URL=https://tenant.example.com
MCN_URL=https://mcn.example.com
MCN_APP_ID=8be60414-...
MCN_APP_SECRET=k_abc123.x7Yq...
```

Restart aplikasi. Tidak ada tombol yang perlu dinyalakan: membuat secret sudah membuat widget mengenali user yang login. Karena itu, sampai `.env` terpasang dan aplikasi di-restart, user yang sudah login melihat error di widget. Pengunjung yang belum login tetap bisa chat, tetapi hanya memakai [tool publik](#tool-publik-untuk-pengunjung). Tool lain butuh login.

Mencabut secret aktif terakhir membuat semua user dianggap pengunjung lagi.

Untuk mengganti secret tanpa putus: buat secret baru, pasang di `.env`, restart, lalu cabut yang lama. Siapa pun yang memegang secret bisa mengaku sebagai user mana pun di widget App itu, jadi perlakukan seperti kata sandi.

`MCN_URL` dan `MCN_ENDPOINT_URL` disalin dari form server MCP di dashboard.

## Konfigurasi

| Variabel | Wajib | Default | Keterangan |
|---|---|---|---|
| `MCN_URL` | Ya | `""` | URL dasar MCN (harus sama persis dengan `MCN_SDK_ISSUER` di server MCN) |
| `MCN_APP_ID` | Ya | `""` | Public ID aplikasi yang terdaftar di MCN |
| `MCN_APP_SECRET` | Untuk login user | `null` | `<key ID>.<secret>` dari **Pengaturan App -> Login user**. Host token ditandatangani dengan HS256 |
| `MCN_PRIVATE_KEY` | Tidak | `null` | Lanjutan: kunci privat ES256 sendiri (path atau string PEM). Diabaikan bila `MCN_APP_SECRET` terisi |
| `MCN_ENDPOINT_URL` | Tidak | `{APP_URL}/{route_prefix}/mcp` | Override URL endpoint MCP tenant (harus cocok dengan kolom **URL endpoint aplikasi** di MCN) |
| `MCN_KEY_ID` | Tidak | `default` | Lanjutan: `kid` untuk `MCN_PRIVATE_KEY`, isi dengan key ID dari MCN |
| `MCN_JWKS_URI` | Tidak | `{MCN_URL}/.well-known/mcn-sdk-jwks.json` | Override URL atau path file JWKS (mis. untuk pengujian lokal) |
| `MCN_GUARD` | Tidak | `null` | Guard autentikasi Laravel untuk `/mcn/token` |
| `MCN_CACHE_STORE` | Tidak | `null` | Cache store untuk JWKS, anti-replay `jti`, dan idempotency |
| `MCN_HANDLER_TIMEOUT` | Tidak | `25` | Batas waktu eksekusi tool (detik) |
| `MCN_MAX_RESULT_BYTES` | Tidak | `102400` | Batas ukuran hasil `tools/call` (byte) |
| `MCN_ROUTE_PREFIX` | Tidak | `mcn` | Prefix route untuk endpoint `/mcp` dan `/token` |

Verifikasi konfigurasi dengan:

```bash
php artisan mcn:doctor
```

## Lanjutan: kunci ES256 sendiri

Pakai ini bila MCN tidak boleh memegang secret penandatangan Anda. Jalankan `php artisan mcn:keys`, daftarkan kunci publiknya lewat API MCN (`POST /api/tenants/{slug}/apps/{appId}/signing-keys` dengan `alg` `ES256`), lalu isi `.env`:

```env
MCN_PRIVATE_KEY=/path/to/storage/app/mcn/host_token_private.pem
MCN_KEY_ID=k_abc123
```

`MCN_KEY_ID` adalah key ID yang dikembalikan MCN. Kosongkan `MCN_APP_SECRET`.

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

## Tool publik untuk pengunjung

Pengunjung widget yang belum login hanya ditawari tool yang ditandai `allowGuest()` (untuk kelas `McnTool`, override `allowGuest()` agar mengembalikan `true`).

```php
Mcn::tool('daftar_fakultas')
    ->describe('Daftar fakultas yang ada.')
    ->risk('read')
    ->allowGuest()
    ->handle(function (array $args) {
        return Faculty::orderBy('nama')->get(['nama', 'singkatan']);
    });
```

**Data yang dikembalikan tool publik terbuka untuk siapa saja**, sama seperti endpoint publik tanpa login. Jangan tandai tool yang membaca data milik seseorang.

- Hanya untuk `risk('read')`. Tool `write` atau `destructive` yang diberi `allowGuest()` tetap tertutup, dan `mcn:tools` melaporkannya sebagai kesalahan.
- Handler cukup `function (array $args)`. Kalau menerima user, tipenya harus `?User`: pengunjung mendapat `null`, dan `Auth::user()` kosong. Handler bertipe `User` tanpa `?` dijawab `forbidden` dan dicatat sebagai `mcn.guest_type_error`.
- Bot platform juga boleh memanggil tool publik. Tanpa `allowBot()` ia mendapat `null` seperti pengunjung.
- User yang login tetap diterima sebagai `User`, jadi Policy Anda tetap bisa dipakai.

## Tool untuk chat platform

Anggota tim MCN yang chat di dashboard tidak punya akun di aplikasi Anda. Panggilan mereka datang sebagai bot, dan SDK menolaknya dengan `forbidden` kecuali tool ditandai `allowBot()` atau `allowGuest()` (untuk kelas `McnTool`, override `allowBot()` agar mengembalikan `true`).

```php
use Illuminate\Support\Facades\Gate;
use Mcn\AgentSdk\Auth\BotPrincipal;

Mcn::tool('cek_status_pengajuan')
    ->describe('Cek status pengajuan berdasarkan kode.')
    ->param('kode', 'string', 'Kode pengajuan')
    ->risk('read')
    ->allowBot()
    ->handle(function (array $args, User|BotPrincipal $user) {
        $submission = Submission::where('code', $args['kode'])->firstOrFail();

        if (! $user instanceof BotPrincipal) {
            Gate::forUser($user)->authorize('view', $submission);
        }

        return $submission->only('code', 'status');
    });
```

- Semua anggota yang boleh chat dengan bot mendapat akses ke tool yang ditandai `allowBot()`, apa pun jabatannya di aplikasi Anda. Pembatasnya ada di MCN: akses ke bot, tool yang aktif, dan mode persetujuan.
- `BotPrincipal` menyediakan `id()` (`mcn:bot:<id>`), `name()`, `isBot()`, dan `requestedBy()` (`['id' => ..., 'username' => ...]`, anggota yang meminta). `requestedBy()` hanya untuk catatan, jangan dipakai untuk keputusan izin.
- Saat bot bertindak, `Auth::user()` dan `Auth::id()` bernilai `null`.
- Policy, `Gate::before`, atau handler bertipe `User` melempar `TypeError` untuk bot. SDK menjawab `forbidden` dan mencatat `mcn.bot_type_error` di log channel `mcn`.
- Widget tidak berubah: user yang login tetap diperiksa Policy aplikasi.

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
