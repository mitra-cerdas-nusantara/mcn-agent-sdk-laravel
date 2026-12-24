<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mcn\AgentSdk\Facades\Mcn;
use Mcn\AgentSdk\Tests\Concerns\MintsTestTokens;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Workbench\App\Mcn\DocsExamples;
use Workbench\App\Models\ContactMessage;
use Workbench\App\Models\Submission;
use Workbench\Database\Seeders\DatabaseSeeder;

uses(RefreshDatabase::class, WithWorkbench::class, MintsTestTokens::class);

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);

    $keys = $this->createTestKeyPair();
    $this->privatePem = $keys['privatePem'];

    config()->set('mcn.issuer', 'https://mcn.example.test');
    config()->set('mcn.audience', 'http://127.0.0.1:8099/mcn/mcp');
    config()->set('mcn.jwks_uri', $keys['jwksPath']);
    config()->set('mcn.cache_store', 'array');

    Mcn::clear();
    DocsExamples::register();

    $this->call_ = function (string $actor, string $tool, array $arguments = []) {
        [$header, $claims] = match ($actor) {
            'guest' => [['typ' => 'mcn-guest+jwt'], ['sub' => 'mcn:guest:s1']],
            'bot' => [['typ' => 'mcn-bot+jwt'], ['sub' => 'mcn:bot:b1']],
            default => [[], ['sub' => $actor]],
        };
        $token = $this->mintTestJwt($this->privatePem, $header, $claims + [
            'aud' => 'http://127.0.0.1:8099/mcn/mcp',
            'jti' => (string) Str::uuid(),
        ]);

        return $this->postJson('/mcn/mcp', [
            'jsonrpc' => '2.0',
            'id' => '1',
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => (object) $arguments],
        ], ['Authorization' => "Bearer {$token}"]);
    };
});

function docsResult($response): mixed
{
    return json_decode($response->assertOk()->json('result.content.0.text'), true);
}

test('the examples register without validation errors', function () {
    expect(Mcn::getFacadeRoot()->validationErrors())->toBe([])
        ->and(array_keys(Mcn::getFacadeRoot()->all()))
        ->toContain('profil_saya', 'cek_status_pengajuan', 'kirim_pesan_kontak', 'daftar_layanan', 'ajukan_pengajuan');
});

test('profil_saya returns the signed-in account', function () {
    expect(docsResult(($this->call_)('staff-1', 'profil_saya')))
        ->toBe(['name' => 'Staff Satu', 'email' => 'staff1@example.test']);
});

test('cek_status_pengajuan answers the owner and a bot, not another user', function () {
    $args = ['kode' => 'KJ-2026-001'];

    expect(docsResult(($this->call_)('staff-1', 'cek_status_pengajuan', $args))['status'])->toBe('approved');
    ($this->call_)('staff-2', 'cek_status_pengajuan', $args)->assertJsonPath('error.data.code', 'forbidden');
    expect(docsResult(($this->call_)('bot', 'cek_status_pengajuan', $args))['status'])->toBe('approved');
});

test('kirim_pesan_kontak stores the message with the account email', function () {
    ($this->call_)('staff-1', 'kirim_pesan_kontak', ['pesan' => 'Halo'])->assertOk();

    expect(ContactMessage::sole()->only('name', 'email', 'message'))
        ->toBe(['name' => 'Staff Satu', 'email' => 'staff1@example.test', 'message' => 'Halo']);
});

test('kirim_pesan_kontak rejects an empty message and stores nothing', function () {
    ($this->call_)('staff-1', 'kirim_pesan_kontak', ['pesan' => ''])
        ->assertJsonPath('error.data.code', 'invalid_arguments');

    expect(ContactMessage::count())->toBe(0);
});

test('daftar_layanan shows a visitor published services only, and profil_saya stays closed', function () {
    expect(docsResult(($this->call_)('guest', 'daftar_layanan')))->toBe(['Legalisir ijazah']);
    ($this->call_)('guest', 'profil_saya')->assertJsonPath('error.data.code', 'forbidden');
});

test('ajukan_pengajuan refuses a draft without payment proof', function () {
    ($this->call_)('staff-1', 'ajukan_pengajuan', ['kode' => 'KJ-2026-003'])
        ->assertJsonPath('error.data.code', 'invalid_arguments');

    expect(Submission::where('code', 'KJ-2026-003')->value('status'))->toBe('draft');
});

test('ajukan_pengajuan submits a draft with payment proof', function () {
    ($this->call_)('staff-1', 'ajukan_pengajuan', ['kode' => 'KJ-2026-004'])->assertOk();

    expect(Submission::where('code', 'KJ-2026-004')->value('status'))->toBe('submitted');
});

test('ajukan_pengajuan refuses a user who does not own the draft', function () {
    ($this->call_)('staff-2', 'ajukan_pengajuan', ['kode' => 'KJ-2026-004'])
        ->assertJsonPath('error.data.code', 'forbidden');

    expect(Submission::where('code', 'KJ-2026-004')->value('status'))->toBe('draft');
});
