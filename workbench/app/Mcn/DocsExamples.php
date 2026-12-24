<?php

namespace Workbench\App\Mcn;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Mcn\AgentSdk\Auth\BotPrincipal;
use Mcn\AgentSdk\Facades\Mcn;
use Workbench\App\Http\Requests\ContactMessageStoreRequest;
use Workbench\App\Models\Service;
use Workbench\App\Models\Submission;
use Workbench\App\Models\User;
use Workbench\App\Services\ContactMessageService;
use Workbench\App\Services\SubmissionService;

/** The code shown on the MCN /docs/sdk pages; change both together. */
class DocsExamples
{
    public static function register(): void
    {
        Mcn::tool('profil_saya')
            ->describe('Nama dan email akun yang sedang login. Pakai saat user menanyakan siapa dirinya.')
            ->risk('read')
            ->handle(function (array $args, User $user) {
                return ['name' => $user->name, 'email' => $user->email];
            });

        Mcn::tool('cek_status_pengajuan')
            ->describe('Cek status pengajuan berdasarkan kode. Pakai saat user menanyakan progres pengajuannya.')
            ->param('kode', 'string', 'Kode pengajuan, contoh KJ-2026-001')
            ->risk('read')
            ->allowBot()
            ->handle(function (array $args, User|BotPrincipal $user) {
                $submission = Submission::where('code', $args['kode'])->firstOrFail();

                if (! $user instanceof BotPrincipal) {
                    Gate::forUser($user)->authorize('view', $submission);
                }

                return $submission->only('code', 'status');
            });

        Mcn::tool('kirim_pesan_kontak')
            ->describe('Kirim pesan ke tim lewat formulir kontak. Pakai setelah user menyetujui isi pesannya.')
            ->param('pesan', 'string', 'Isi pesan yang akan dikirim')
            ->risk('write')
            ->handle(function (array $args, User $user) {
                $data = Validator::make([
                    'name' => $user->name,
                    'email' => $user->email,
                    'message' => $args['pesan'],
                ], (new ContactMessageStoreRequest)->rules())->validate();

                app(ContactMessageService::class)->create($data);

                return ['terkirim' => true];
            });

        Mcn::tool('daftar_layanan')
            ->describe('Daftar layanan yang tersedia. Pakai saat pengunjung menanyakan layanan apa saja yang ada.')
            ->risk('read')
            ->allowGuest()
            ->handle(function (array $args) {
                return Service::where('published', true)->orderBy('name')->pluck('name');
            });

        Mcn::tool('ajukan_pengajuan')
            ->describe('Ajukan draf pengajuan milik user. Pakai saat user meminta drafnya diajukan.')
            ->param('kode', 'string', 'Kode pengajuan, contoh KJ-2026-001')
            ->risk('write')
            ->handle(function (array $args, User $user) {
                $submission = Submission::where('code', $args['kode'])->firstOrFail();
                Gate::forUser($user)->authorize('submit', $submission);

                $submission = app(SubmissionService::class)->submit($submission);

                return $submission->only('code', 'status');
            });
    }
}
