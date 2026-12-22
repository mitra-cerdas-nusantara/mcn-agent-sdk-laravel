<?php

namespace Mcn\AgentSdk\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \Mcn\AgentSdk\Tools\ToolBuilder tool(string $name)
 * @method static array all()
 * @method static \Mcn\AgentSdk\Tools\RegisteredTool|null find(string $name)
 * @method static string toolsetVersion()
 */
class Mcn extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'mcn';
    }
}
