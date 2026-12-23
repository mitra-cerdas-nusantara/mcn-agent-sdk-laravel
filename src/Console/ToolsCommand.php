<?php

namespace Mcn\AgentSdk\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Auth;
use Mcn\AgentSdk\Auth\UserResolver;
use Mcn\AgentSdk\Tools\ToolExecutionException;
use Mcn\AgentSdk\Tools\ToolExecutor;
use Mcn\AgentSdk\Tools\ToolRegistry;

class ToolsCommand extends Command
{
    protected $signature = 'mcn:tools
        {--run= : Execute a registered tool by name}
        {--as= : Tenant user ID (sub) to execute as}
        {--args= : JSON object of tool arguments}';

    protected $description = 'List registered MCN tools or run a tool locally through the production pipeline';

    public function handle(ToolRegistry $registry, ToolExecutor $executor, UserResolver $userResolver): int
    {
        $runName = $this->option('run');
        if ($runName !== null && $runName !== '') {
            return $this->runTool($registry, $executor, $userResolver, (string) $runName);
        }

        $tools = $registry->all();
        if ($tools === []) {
            $this->warn('No MCN tools registered.');
        } else {
            $rows = [];
            foreach ($tools as $tool) {
                $rows[] = [
                    $tool->name,
                    $tool->risk(),
                    $tool->allowsBot() ? 'yes' : 'no',
                    $tool->allowsGuest() ? 'yes' : 'no',
                    $tool->annotations['version'] ?? '1.0.0',
                    $tool->description,
                ];
            }
            $this->table(['Name', 'Risk', 'Bot', 'Guest', 'Version', 'Description'], $rows);
            $this->line('toolsetVersion: ' . $registry->toolsetVersion());
        }

        $errors = $registry->validationErrors();
        if ($errors !== []) {
            $this->line('');
            $this->error('Validation warnings:');
            foreach ($errors as $error) {
                $this->warn(" - {$error}");
            }
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function runTool(
        ToolRegistry $registry,
        ToolExecutor $executor,
        UserResolver $userResolver,
        string $name,
    ): int {
        $tool = $registry->find($name);
        if ($tool === null) {
            $this->error("Tool '{$name}' not found.");
            return self::FAILURE;
        }

        $as = $this->option('as');
        $user = null;
        if ($as !== null && $as !== '') {
            $user = $userResolver->resolve((string) $as);
            if ($user === null) {
                $this->error("User '{$as}' not found or inactive (forbidden).");
                return self::FAILURE;
            }
            Auth::setUser($user);
        }

        $rawArgs = (string) ($this->option('args') ?: '{}');
        $args = json_decode($rawArgs, true);
        if (!is_array($args)) {
            $this->error('Invalid JSON in --args.');
            return self::FAILURE;
        }

        try {
            $result = $executor->execute($tool, $args, $user);
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        } catch (ToolExecutionException $e) {
            $this->error("[{$e->errorCode}] {$e->getMessage()}");
            return self::FAILURE;
        }
    }
}
