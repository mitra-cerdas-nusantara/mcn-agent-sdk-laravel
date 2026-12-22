<?php

namespace Mcn\AgentSdk\Tests;

use Mcn\AgentSdk\McnServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            McnServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'Mcn' => \Mcn\AgentSdk\Facades\Mcn::class,
        ];
    }
}
