# `mcn/agent-sdk`: SDK Laravel untuk MCN Agent

Package Laravel untuk menyambungkan aplikasi Anda ke **MCN Agent** lewat protokol **MCN-Signed MCP**. Bot memanggil tool yang Anda tulis, dan izin data tetap ditegakkan oleh `Policy` serta `Gate` aplikasi Anda.

## Persyaratan

- PHP `>= 8.2`
- Laravel `11.x`, `12.x`, atau `13.x`
- Akses baca ke repositori privat `mitra-cerdas-nusantara/mcn-agent-sdk-laravel` (deploy key atau token GitHub di `auth.json` yang diberikan oleh MCN)

## Pasang

Tambahkan ke `composer.json`:

```json
{
  "repositories": [
    {
      "type": "git",
      "url": "git@github.com:mitra-cerdas-nusantara/mcn-agent-sdk-laravel.git"
    }
  ]
}
```

Blok ini memakai kunci SSH (deploy key). Bila Anda memakai token GitHub di `auth.json`, ganti `"type": "git"` menjadi `"type": "vcs"`.

```bash
composer require mcn/agent-sdk:^0.1
php artisan mcn:install
```

## Contoh tool

Di `boot()` pada `app/Providers/AppServiceProvider.php`:

```php
use App\Models\User;
use Mcn\AgentSdk\Facades\Mcn;

Mcn::tool('profil_saya')
    ->describe('Nama dan email akun yang sedang login. Pakai saat user menanyakan siapa dirinya.')
    ->risk('read')
    ->handle(function (array $args, User $user) {
        return ['name' => $user->name, 'email' => $user->email];
    });
```

```bash
php artisan mcn:tools --run=profil_saya --as=1
```

## Dokumentasi

Buka di alamat MCN Anda:

- `/docs/sdk`: mulai cepat, sampai tool pertama jalan di widget.
- `/docs/sdk-tools`: resep menulis tool.
- `/docs/sdk-reference`: masalah umum, kode error, variabel `.env`, dan login widget.

Mengembangkan paket ini: [CONTRIBUTING.md](./CONTRIBUTING.md).
