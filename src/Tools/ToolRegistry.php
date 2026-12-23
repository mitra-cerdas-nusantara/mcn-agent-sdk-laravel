<?php

namespace Mcn\AgentSdk\Tools;

use Illuminate\Contracts\Foundation\Application;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

class ToolRegistry
{
    public const VALID_RISKS = ['read', 'write', 'destructive'];

    /** @var array<string, RegisteredTool> */
    protected array $tools = [];

    /** @var array<int, string> */
    protected array $validationErrors = [];

    protected bool $discovered = false;

    public function __construct(protected Application $app)
    {
    }

    public function tool(string $name): ToolBuilder
    {
        return new ToolBuilder($this, $name);
    }

    public function register(RegisteredTool $tool): void
    {
        if (isset($this->tools[$tool->name])) {
            $this->validationErrors[] = "Duplicate tool name: {$tool->name}";
        }

        $this->validationErrors = array_merge(
            $this->validationErrors,
            $this->validateTool($tool)
        );

        $this->tools[$tool->name] = $tool;
    }

    /**
     * @return array<string, RegisteredTool>
     */
    public function all(): array
    {
        $this->discover();
        return $this->tools;
    }

    public function find(string $name): ?RegisteredTool
    {
        $this->discover();
        return $this->tools[$name] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function validationErrors(): array
    {
        $this->discover();
        return array_values(array_unique($this->validationErrors));
    }

    public function toolsetVersion(): string
    {
        $definitions = array_map(
            fn (RegisteredTool $t) => $t->toMcpDefinition(),
            array_values($this->all())
        );

        usort($definitions, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return hash('sha256', json_encode($definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function clear(): void
    {
        $this->tools = [];
        $this->validationErrors = [];
        $this->discovered = false;
    }

    public function discover(?string $path = null): void
    {
        if ($this->discovered && $path === null) {
            return;
        }
        $this->discovered = true;

        $dir = $path ?? $this->app['config']->get('mcn.tools_path') ?? $this->app->path('Mcn/Tools');
        if (!is_string($dir) || !is_dir($dir)) {
            return;
        }

        $finder = (new Finder())->files()->in($dir)->name('*.php');
        foreach ($finder as $file) {
            $classesBefore = get_declared_classes();
            require_once $file->getRealPath();
            $classesAfter = get_declared_classes();

            foreach (array_diff($classesAfter, $classesBefore) as $class) {
                $ref = new ReflectionClass($class);
                if ($ref->isAbstract() || !$ref->isSubclassOf(McnTool::class)) {
                    continue;
                }

                /** @var McnTool $instance */
                $instance = $this->app->make($class);
                $this->register($instance->toRegisteredTool());
            }
        }
    }

    /**
     * @return array<int, string>
     */
    protected function validateTool(RegisteredTool $tool): array
    {
        $errors = [];

        if (!preg_match('/^[a-z][a-z0-9_]*$/', $tool->name) || strlen($tool->name) > 64) {
            $errors[] = "Tool '{$tool->name}' name must be snake_case and <= 64 characters";
        }

        if (trim($tool->description) === '') {
            $errors[] = "Tool '{$tool->name}' must have a non-empty description";
        }

        if (!in_array($tool->risk(), self::VALID_RISKS, true)) {
            $errors[] = "Tool '{$tool->name}' has invalid risk '{$tool->risk()}'";
        }

        if (($tool->annotations['guest'] ?? false) && $tool->risk() !== 'read') {
            $errors[] = "Tool '{$tool->name}' cannot use allowGuest(): only 'read' tools can be public";
        }

        $properties = $tool->inputSchema['properties'] ?? [];
        if (is_array($properties)) {
            foreach ($properties as $paramName => $schema) {
                $desc = $schema['description'] ?? '';
                if (!is_string($desc) || trim($desc) === '') {
                    $errors[] = "Tool '{$tool->name}' parameter '{$paramName}' must have a non-empty description";
                }
            }
        }

        return $errors;
    }
}
