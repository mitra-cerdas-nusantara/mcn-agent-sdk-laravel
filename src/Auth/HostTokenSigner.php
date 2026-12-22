<?php

namespace Mcn\AgentSdk\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use RuntimeException;

class HostTokenSigner
{
    public const TTL_SECONDS = 300;

    public function __construct(protected Container $container)
    {
    }

    public function sign(Authenticatable $user, ?int $now = null): string
    {
        $now ??= time();

        $appPublicId = (string) $this->container['config']->get('mcn.app_public_id', '');
        if ($appPublicId === '') {
            throw new RuntimeException('MCN app_public_id is not configured');
        }

        $privatePem = $this->resolvePrivateKey();
        $kid = (string) ($this->container['config']->get('mcn.host_token_kid') ?: 'default');

        $header = [
            'alg' => 'ES256',
            'typ' => 'JWT',
            'kid' => $kid,
        ];

        $payload = [
            'sub' => (string) $user->getAuthIdentifier(),
            'aud' => $appPublicId,
            'iat' => $now,
            'exp' => $now + self::TTL_SECONDS,
            'jti' => (string) Str::uuid(),
            'tier' => $this->resolveTier($user),
        ];

        $encodedHeader = JwkConverter::base64UrlEncode((string) json_encode($header));
        $encodedPayload = JwkConverter::base64UrlEncode((string) json_encode($payload));
        $signingInput = $encodedHeader . '.' . $encodedPayload;

        $key = openssl_pkey_get_private($privatePem);
        if ($key === false) {
            throw new RuntimeException('Invalid host_token_key');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign host token');
        }

        $p1363 = JwkConverter::derToP1363($derSig);

        return $signingInput . '.' . JwkConverter::base64UrlEncode($p1363);
    }

    protected function resolvePrivateKey(): string
    {
        $configured = (string) $this->container['config']->get('mcn.host_token_key', '');
        if ($configured === '') {
            throw new RuntimeException('MCN host_token_key is not configured');
        }

        if (!str_contains($configured, 'BEGIN ') && is_file($configured)) {
            $contents = file_get_contents($configured);
            if ($contents !== false) {
                return $contents;
            }
        }

        return str_replace('\n', "\n", $configured);
    }

    protected function resolveTier(Authenticatable $user): string
    {
        $resolver = $this->container['config']->get('mcn.tier_resolver');
        $tier = null;

        if (is_callable($resolver)) {
            $tier = $resolver($user);
        } elseif (is_string($resolver) && class_exists($resolver)) {
            $instance = $this->container->make($resolver);
            $tier = is_callable($instance) ? $instance($user) : null;
        }

        return in_array($tier, ['CONTACT', 'VERIFIED_STAFF'], true) ? $tier : 'CONTACT';
    }
}
