<?php

namespace Workbench\App\Providers;

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Mcn\AgentSdk\Auth\BotPrincipal;
use Mcn\AgentSdk\Facades\Mcn;
use Workbench\App\Models\Submission;
use Workbench\App\Models\User;
use Workbench\App\Policies\SubmissionPolicy;

class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(Submission::class, SubmissionPolicy::class);

        $mcnUrl = env('MCN_URL');
        $hasMcnUrl = is_string($mcnUrl) && trim($mcnUrl) !== '';
        $keysPath = realpath(__DIR__ . '/../../../conformance/keys.json');

        config()->set('auth.providers.users.model', User::class);
        config()->set('mcn.issuer', $hasMcnUrl ? trim($mcnUrl) : 'https://mcn.example.test');
        config()->set('mcn.audience', env('MCN_ENDPOINT_URL') ?: 'http://127.0.0.1:8099/mcn/mcp');
        if (!$hasMcnUrl) {
            config()->set('mcn.jwks_uri', env('MCN_JWKS_URI', $keysPath ?: ''));
        }
        config()->set('mcn.app_public_id', env('MCN_APP_ID') ?: 'workbench-app');
        config()->set('mcn.cache_store', env('MCN_CACHE_STORE', 'file'));
        config()->set('mcn.user_resolver', function (string $sub) {
            if (class_exists(User::class)) {
                try {
                    $user = User::find($sub);
                    if ($user !== null) {
                        return $user->is_active ? $user : null;
                    }
                } catch (\Throwable) {
                    // DB may not be migrated in isolated unit tests
                }
            }

            if (str_starts_with($sub, 'conformance-') || str_starts_with($sub, 'user-real-')) {
                return new GenericUser(['id' => $sub, 'role' => 'staff']);
            }

            return null;
        });
        config()->set('mcn.tier_resolver', function ($user) {
            return ($user->role ?? 'staff') === 'admin' ? 'VERIFIED_STAFF' : 'CONTACT';
        });

        $this->registerTools();
    }

    protected function registerTools(): void
    {
        // Example business tool (spec section 10.2)
        Mcn::tool('cek_status_pengajuan')
            ->describe('Cek status pengajuan berdasarkan kode. Pakai saat user menanyakan progres pengajuannya.')
            ->param('kode', 'string', 'Kode pengajuan, contoh KJ-2026-001')
            ->risk('read')
            ->allowBot()
            ->handle(function (array $args, $user) {
                $submission = Submission::where('code', $args['kode'])->firstOrFail();
                if (!$user instanceof BotPrincipal) {
                    Gate::forUser($user)->authorize('view', $submission);
                }

                return $submission->only('code', 'status');
            });

        // Public tool: no login needed, so the handler takes no user.
        Mcn::tool('daftar_layanan')
            ->describe('Daftar layanan yang tersedia. Pakai saat pengunjung menanyakan layanan apa saja yang ada.')
            ->risk('read')
            ->allowGuest()
            ->handle(fn (array $args) => ['layanan' => ['Pengajuan', 'Cek status']]);

        // Conformance suite tools
        Mcn::tool('echo_user')
            ->describe('Mengembalikan ID user terverifikasi dari token.')
            ->param('user_id', 'string', 'Opsional untuk uji spoofing', required: false)
            ->param('userId', 'string', 'Opsional untuk uji spoofing', required: false)
            ->risk('read')
            ->handle(function (array $args, $user) {
                return [
                    'sub' => (string) $user?->getAuthIdentifier(),
                ];
            });

        Mcn::tool('write_once')
            ->describe('Mencatat eksekusi tulis sekali untuk uji idempotency dan jti.')
            ->param('key', 'string', 'Kunci unik eksekusi')
            ->risk('write')
            ->allowBot()
            ->handle(function (array $args) {
                $countKey = 'workbench:write_once:' . $args['key'];
                $count = Cache::store(config('mcn.cache_store', 'file'))->increment($countKey);

                return [
                    'key' => $args['key'],
                    'executions' => $count,
                ];
            });

        Mcn::tool('big_result')
            ->describe('Menghasilkan payload teks besar untuk menguji batas result_too_large.')
            ->param('bytes', 'integer', 'Jumlah byte output yang diminta', required: false)
            ->risk('read')
            ->allowGuest()
            ->handle(function (array $args) {
                $bytes = max(1, (int) ($args['bytes'] ?? 150000));
                return str_repeat('X', $bytes);
            });

        Mcn::tool('slow_write')
            ->describe('Simulasi penulisan lambat untuk menguji konflik idempotency in-flight.')
            ->param('delayMs', 'integer', 'Durasi tunda dalam milidetik', required: false)
            ->risk('write')
            ->handle(function (array $args) {
                $delayMs = max(10, min(10000, (int) ($args['delayMs'] ?? 800)));
                usleep($delayMs * 1000);

                return [
                    'completed' => true,
                    'delayMs' => $delayMs,
                ];
            });
    }
}
