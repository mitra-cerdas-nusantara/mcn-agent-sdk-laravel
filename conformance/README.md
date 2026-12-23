# Suite Kesesuaian Tenant SDK (`sdk/conformance`)

Suite ini menguji kepatuhan implementasi Tenant SDK di bahasa pemrograman apa pun terhadap kontrak protokol di [`docs/sdk-protocol.md`](../../docs/sdk-protocol.md). Suite tidak membutuhkan dependensi eksternal—hanya Node.js (`>=18`) dengan modul bawaan `node:crypto` dan `fetch`.

> **PERINGATAN:** Kunci di [`keys.json`](./keys.json) dan token di [`vectors.json`](./vectors.json) ditandai **TEST ONLY** dan hanya boleh digunakan pada lingkungan pengujian lokal/CI.

---

## Prasyarat Server Uji

Agar server SDK yang diuji dapat memverifikasi token yang dicetak oleh `run.mjs`:

1. **JWKS Issuer:** Konfigurasikan server uji agar mempercayai objek `jwks` dari `sdk/conformance/keys.json` (memuat dua kunci ES256: `test-1` dan `test-2` untuk menguji rotasi `kid`).
2. **Issuer & Audience:** Samakan konfigurasi issuer (`MCN_URL` di SDK Laravel; default workbench: `https://mcn.example.test`) dan audience/endpoint (`MCN_ENDPOINT_URL` di SDK Laravel; default: sama dengan nilai `--url`) dengan argumen yang diberikan ke `run.mjs`.
3. **Batas Ukuran Hasil:** Gunakan batas default `100 KB` (atau lebih kecil dari `150.000` byte) agar kasus `big_result` memicu `result_too_large`.
4. **Tool Uji Terdaftar:** Server uji harus mendaftarkan keempat tool uji berikut (lihat bagian kontrak di bawah).

---

## Cara Menjalankan

```bash
node sdk/conformance/run.mjs \
  --url http://127.0.0.1:8000/mcn/mcp \
  --jwks sdk/conformance/keys.json \
  --issuer https://mcn.example.test \
  --audience http://127.0.0.1:8000/mcn/mcp
```

Opsi CLI:
- `--url <MCP url>` *(wajib)*: URL endpoint MCP server tenant.
- `--jwks <path|url>` *(opsional, default `sdk/conformance/keys.json`)*: path lokal file JWKS/`keys.json` atau URL HTTP JWKS.
- `--issuer <iss>` *(opsional, default `https://mcn.example.test`)*: nilai klaim `iss`.
- `--audience <aud>` *(opsional, default sama dengan `--url`)*: nilai klaim `aud`.

Kode keluar:
- `0`: seluruh kasus `PASS`.
- `1`: satu atau lebih kasus `FAIL`.
- `2`: argumen tidak valid atau URL server tidak terjangkau (`server tidak terjangkau`).

---

## Kontrak Tool Uji

Suite `run.mjs` memanggil empat tool khusus untuk menguji isolasi identitas, panggilan bot, replay `jti`, idempotensi, konflik in-flight, batas ukuran hasil, dan akses tamu.

`write_once` wajib dibuka untuk bot (`annotations.bot: true`) dan `echo_user` tertutup. Token bot (`mcn-bot+jwt`) yang memanggil `echo_user` harus dijawab `forbidden`, dan yang memanggil `write_once` harus mendapat hasil.

`big_result` wajib dibuka untuk tamu (`annotations.guest: true`) dan `echo_user` tertutup. Token tamu (`mcn-guest+jwt`) yang memanggil `echo_user` harus dijawab `forbidden`, dan yang memanggil `big_result` dengan `bytes` kecil harus mendapat hasil.

| Nama Tool | `annotations.risk` | Argumen (`inputSchema`) | Perilaku yang Diharapkan |
|---|---|---|---|
| `echo_user` | `read` | `{ user_id?: string, userId?: string }` (opsional, untuk uji spoofing) | Mengembalikan ID user terverifikasi dari token (`sub`) dalam teks hasil. Argumen `user_id`/`userId` dan header `X-AnythingLLM-*` **wajib diabaikan**. |
| `write_once` | `write` | `{ key: string }` | Mencatat eksekusi untuk `key`. Wajib menegakkan `jti` sekali pakai dan idempotensi `idempotencyKey` (panggilan ulang mengembalikan hasil sama dengan `_meta.idempotentReplay: true` tanpa menjalankan handler lagi). |
| `slow_write` | `write` | `{ delayMs?: number }` | Menunggu sekitar `delayMs` (misalnya 800 ms) sebelum selesai, sehingga panggilan kedua yang bersamaan dengan `idempotencyKey` sama dapat diuji menghasilkan `conflict`. |
| `big_result` | `read` | `{ bytes?: number }` | Menghasilkan payload teks sebesar `bytes` (suite mengirim `150000` byte) untuk memicu penolakan `result_too_large` dari SDK. |

---

## Vektor Statis & Verifikasi Jest

- **Regenerasi vektor statis (`vectors.json`):**
  ```bash
  node sdk/conformance/gen-vectors.mjs
  ```
- **Jalankan tes Jest Tahap 1:**
  ```bash
  yarn test server/__tests__/sdk
  ```
  Tes ini memverifikasi seluruh 23 vektor token di `vectors.json` menggunakan verifikator referensi `node:crypto` dan memastikan `run.mjs` keluar dengan kode `2` serta pesan `server tidak terjangkau` saat diarahkan ke URL kosong (`http://127.0.0.1:1`).
