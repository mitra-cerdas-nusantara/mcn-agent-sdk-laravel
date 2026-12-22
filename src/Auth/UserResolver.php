<?php

namespace Mcn\AgentSdk\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Auth;

class UserResolver
{
    public function __construct(protected Container $container)
    {
    }

    public function resolve(string $sub, array $claims = []): ?Authenticatable
    {
        $custom = $this->container['config']->get('mcn.user_resolver');
        $user = null;

        if (is_callable($custom)) {
            $user = $custom($sub, $claims);
        } elseif (is_string($custom) && class_exists($custom)) {
            $instance = $this->container->make($custom);
            $user = is_callable($instance) ? $instance($sub, $claims) : null;
        } else {
            $guard = $this->container['config']->get('mcn.guard');
            $provider = Auth::guard($guard)->getProvider();
            $user = $provider?->retrieveById($sub);
        }

        if (!$user instanceof Authenticatable) {
            return null;
        }

        if ($this->isInactive($user)) {
            return null;
        }

        return $user;
    }

    protected function isInactive(Authenticatable $user): bool
    {
        if (method_exists($user, 'isActive') && !$user->isActive()) {
            return true;
        }

        if (isset($user->is_active) && !$user->is_active) {
            return true;
        }

        if (isset($user->active) && !$user->active) {
            return true;
        }

        return false;
    }
}
