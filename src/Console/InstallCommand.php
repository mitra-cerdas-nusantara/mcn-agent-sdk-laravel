<?php

namespace Mcn\AgentSdk\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class InstallCommand extends Command
{
    protected $signature = 'mcn:install {--force : Overwrite existing config}';

    protected $description = 'Install MCN Agent SDK config and scaffold app/Mcn/Tools';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'mcn-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $toolsDir = config('mcn.tools_path') ?: app_path('Mcn/Tools');
        if (!File::isDirectory($toolsDir)) {
            File::makeDirectory($toolsDir, 0755, true);
        }

        $examplePath = rtrim($toolsDir, '/\\') . DIRECTORY_SEPARATOR . 'ExampleStatusTool.php';
        if (!File::exists($examplePath)) {
            File::put($examplePath, $this->exampleToolStub());
            $this->info("Created example tool: {$examplePath}");
        }

        $this->info('MCN Agent SDK installed.');

        return self::SUCCESS;
    }

    protected function exampleToolStub(): string
    {
        return <<<'PHP'
<?php

namespace App\Mcn\Tools;

use Mcn\AgentSdk\Tools\McnTool;

class ExampleStatusTool extends McnTool
{
    public function name(): string
    {
        return 'example_status';
    }

    public function description(): string
    {
        return 'Check application status for the authenticated user.';
    }

    public function risk(): string
    {
        return 'read';
    }

    public function handle(array $args, mixed $user): mixed
    {
        return [
            'status' => 'ok',
            'user_id' => $user?->getAuthIdentifier(),
        ];
    }
}
PHP;
    }
}
