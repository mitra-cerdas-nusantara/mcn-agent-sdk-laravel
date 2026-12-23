<?php

namespace Mcn\AgentSdk\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use RuntimeException;

class HostTokenSigner
{
    public const TTL_SECONDS = 300;

    public const APP_SECRET_FORMAT_ERROR = 'MCN_APP_SECRET must be <key ID>.<secret>, exactly as MCN shows it';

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

        $appSecret = (string) $this->container['config']->get('mcn.app_secret', '');
        if ($appSecret !== '') {
            [$kid, $secret] = self::parseAppSecret($appSecret)
                ?? throw new RuntimeException(self::APP_SECRET_FORMAT_ERROR);
            $alg = 'HS256';
        } else {
            $privatePem = $this->resolvePrivateKey();
            $kid = (string) ($this->container['config']->get('mcn.host_token_kid') ?: 'default');
            $alg = 'ES256';
        }

        $header = [
            'alg' => $alg,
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

        if ($alg === 'HS256') {
            // MCN verifies with the secret text itself, so it must not be base64-decoded here.
            $mac = hash_hmac('sha256', $signingInput, $secret, true);

            return $signingInput . '.' . JwkConverter::base64UrlEncode($mac);
        }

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

    /**
     * @return array{0: string, 1: string}|null key ID and secret, null when malformed
     */
    public static function parseAppSecret(#[\SensitiveParameter] string $value): ?array
    {
        $parts = explode('.', $value);

        return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? $parts : null;
    }

    protected function resolvePrivateKey(): string
    {
        $configured = (string) $this->container['config']->get('mcn.host_token_key', '');
        if ($configured === '') {
            throw new RuntimeException('Set MCN_APP_SECRET, or MCN_PRIVATE_KEY (mcn.host_token_key) to use your own ES256 key');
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
