<?php

namespace Mcn\AgentSdk;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Mcn\AgentSdk\Tools\ToolRegistry;

class McnServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/mcn.php', 'mcn');

        $this->app->singleton(ToolRegistry::class, function ($app) {
            return new ToolRegistry($app);
        });

        $this->app->alias(ToolRegistry::class, 'mcn');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/mcn.php' => config_path('mcn.php'),
            ], 'mcn-config');
        }

        $this->registerLoggingChannel();
        $this->registerRoutes();
    }

    protected function registerLoggingChannel(): void
    {
        $config = $this->app['config'];
        if (!$config->has('logging.channels.mcn')) {
            $config->set('logging.channels.mcn', [
                'driver' => 'single',
                'path' => storage_path('logs/mcn.log'),
                'level' => 'info',
            ]);
        }
    }

    protected function registerRoutes(): void
    {
        /** @var Router $router */
        $router = $this->app['router'];
        $prefix = trim((string) $this->app['config']->get('mcn.route_prefix', 'mcn'), '/');

        $router->prefix($prefix)->group(function (Router $router) {
            $router->post('/mcp', [Http\Controllers\McpController::class, 'handle'])
                ->name('mcn.mcp');

            $router->get('/token', [Http\Controllers\HostTokenController::class, 'issue'])
                ->name('mcn.token');
        });
    }
}
