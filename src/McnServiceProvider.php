<?php

namespace Mcn\AgentSdk;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Mcn\AgentSdk\Auth\JwksProvider;
use Mcn\AgentSdk\Auth\TokenVerifier;
use Mcn\AgentSdk\Auth\UserResolver;
use Mcn\AgentSdk\Http\Middleware\VerifyMcnToken;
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

        $this->app->singleton(JwksProvider::class, function ($app) {
            $config = $app['config']->get('mcn', []);
            $issuer = rtrim((string) ($config['issuer'] ?? ''), '/');
            $jwksUri = $config['jwks_uri'] ?: ($issuer !== '' ? "{$issuer}/.well-known/mcn-sdk-jwks.json" : '');

            return new JwksProvider(
                $this->resolveCache($app),
                (string) $jwksUri,
            );
        });

        $this->app->singleton(TokenVerifier::class, function ($app) {
            $config = $app['config']->get('mcn', []);

            return new TokenVerifier(
                $app->make(JwksProvider::class),
                $this->resolveCache($app),
                (string) ($config['issuer'] ?? ''),
                (string) ($config['audience'] ?? ''),
            );
        });
        $this->app->singleton(UserResolver::class, function ($app) {
            return new UserResolver($app);
        });
    }

    protected function resolveCache($app): CacheRepository
    {
        $store = $app['config']->get('mcn.cache_store');
        return $app['cache']->store($store ?: null);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/mcn.php' => config_path('mcn.php'),
            ], 'mcn-config');

            $this->commands([
                Console\InstallCommand::class,
                Console\KeysCommand::class,
                Console\ToolsCommand::class,
                Console\DoctorCommand::class,
            ]);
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
                'formatter' => \Monolog\Formatter\JsonFormatter::class,
            ]);
        }
    }

    protected function registerRoutes(): void
    {
        /** @var Router $router */
        $router = $this->app['router'];
        $router->aliasMiddleware('mcn.verify', VerifyMcnToken::class);
        $prefix = trim((string) $this->app['config']->get('mcn.route_prefix', 'mcn'), '/');

        $router->prefix($prefix)->group(function (Router $router) {
            $router->post('/mcp', [Http\Controllers\McpController::class, 'handle'])
                ->middleware('mcn.verify')
                ->name('mcn.mcp');

            $router->get('/token', [Http\Controllers\HostTokenController::class, 'issue'])
                ->middleware($this->hostTokenMiddleware())
                ->name('mcn.token');
        });
    }

    /**
     * A session guard can only see the login cookie behind the `web` group.
     *
     * @return list<string>
     */
    protected function hostTokenMiddleware(): array
    {
        $config = $this->app['config'];
        $guard = $config->get('mcn.guard') ?: $config->get('auth.defaults.guard');

        return $config->get("auth.guards.{$guard}.driver") === 'session' ? ['web'] : [];
    }
}
