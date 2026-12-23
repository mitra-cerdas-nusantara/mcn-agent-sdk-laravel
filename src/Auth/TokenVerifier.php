<?php

namespace Mcn\AgentSdk\Auth;

use Illuminate\Contracts\Cache\Repository as CacheRepository;

class TokenVerifier
{
    public const LEEWAY_SECONDS = 30;
    public const MAX_TTL_SECONDS = 60;
    public const TYP_SERVICE = 'mcn-service+jwt';
    public const TYP_USER = 'mcn-user+jwt';
    public const TYP_BOT = 'mcn-bot+jwt';
    public const TYP_GUEST = 'mcn-guest+jwt';
    public const GUEST_SUB_PREFIX = 'mcn:guest:';

    public function __construct(
        protected JwksProvider $jwks,
        protected CacheRepository $cache,
        protected string $issuer,
        protected string $audience,
    ) {
    }

    /**
     * Verify a MCN -> Tenant JWT according to docs/sdk-protocol.md section 2.3 (rules 1-6).
     *
     * @return array{header: array<string, mixed>, claims: array<string, mixed>, kind: string}
     */
    public function verify(string $token, string $method, ?int $now = null, bool $enforceJti = true): array
    {
        $now ??= time();

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw TokenVerificationException::unauthorized('Malformed JWT');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;

        $header = json_decode(JwkConverter::base64UrlDecode($encodedHeader), true);
        $claims = json_decode(JwkConverter::base64UrlDecode($encodedPayload), true);

        if (!is_array($header) || !is_array($claims)) {
            throw TokenVerificationException::unauthorized('Invalid JWT JSON');
        }

        // Rule 1: Only ES256 is allowed; kid must be present and known; signature must verify.
        if (($header['alg'] ?? null) !== 'ES256') {
            throw TokenVerificationException::unauthorized('Unsupported JWT algorithm');
        }

        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            throw TokenVerificationException::unauthorized('Missing JWT kid');
        }

        $jwk = $this->jwks->findKey($kid);
        if ($jwk === null) {
            throw TokenVerificationException::unauthorized('Unknown JWT kid');
        }

        $pem = JwkConverter::ecJwkToPem($jwk);
        $rawSig = JwkConverter::base64UrlDecode($encodedSignature);
        $derSig = JwkConverter::p1363ToDer($rawSig);

        $signingInput = $encodedHeader . '.' . $encodedPayload;
        $verified = openssl_verify($signingInput, $derSig, $pem, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            throw TokenVerificationException::unauthorized('Invalid JWT signature');
        }

        // Rule 2: Exact iss & aud match.
        if (($claims['iss'] ?? null) !== $this->issuer || $this->issuer === '') {
            throw TokenVerificationException::unauthorized('Invalid JWT issuer');
        }

        if (($claims['aud'] ?? null) !== $this->audience || $this->audience === '') {
            throw TokenVerificationException::unauthorized('Invalid JWT audience');
        }

        // Rule 3: Time & TTL (leeway 30s, exp - iat <= 60s).
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        if (!is_int($iat) && !is_float($iat)) {
            throw TokenVerificationException::unauthorized('Missing or invalid iat');
        }
        if (!is_int($exp) && !is_float($exp)) {
            throw TokenVerificationException::unauthorized('Missing or invalid exp');
        }

        $iat = (int) $iat;
        $exp = (int) $exp;

        if ($exp <= $iat || ($exp - $iat) > self::MAX_TTL_SECONDS) {
            throw TokenVerificationException::unauthorized('JWT TTL exceeds 60 seconds');
        }

        if ($now > $exp + self::LEEWAY_SECONDS) {
            throw TokenVerificationException::unauthorized('JWT expired');
        }

        if ($iat > $now + self::LEEWAY_SECONDS) {
            throw TokenVerificationException::unauthorized('JWT issued in the future');
        }

        if (isset($claims['nbf'])) {
            $nbf = (int) $claims['nbf'];
            if ($now + self::LEEWAY_SECONDS < $nbf) {
                throw TokenVerificationException::unauthorized('JWT not yet valid');
            }
        }

        // Rule 4 & 5: typ, scope, and sub consistency with method.
        $typ = $header['typ'] ?? null;
        $scope = $claims['scope'] ?? null;

        if ($typ === self::TYP_SERVICE) {
            if ($scope !== 'tools:list') {
                throw TokenVerificationException::unauthorized('Invalid scope for service token');
            }
            if ($method === 'tools/call') {
                throw TokenVerificationException::forbidden('Service token cannot invoke tools/call');
            }
            if (!in_array($method, ['initialize', 'notifications/initialized', 'tools/list'], true)) {
                throw TokenVerificationException::forbidden('Method not allowed for service token');
            }
            $kind = 'service';
        } elseif ($typ === self::TYP_USER) {
            if ($scope !== 'tools:call') {
                throw TokenVerificationException::unauthorized('Invalid scope for user token');
            }
            $sub = $claims['sub'] ?? null;
            if (!is_string($sub) || trim($sub) === '') {
                throw TokenVerificationException::unauthorized('Missing sub in user token');
            }
            if (str_starts_with($sub, BotPrincipal::SUB_PREFIX)) {
                throw TokenVerificationException::unauthorized('User token sub uses the reserved bot prefix');
            }
            if (str_starts_with($sub, self::GUEST_SUB_PREFIX)) {
                throw TokenVerificationException::unauthorized('User token sub uses the reserved guest prefix');
            }
            $kind = 'user';
        } elseif ($typ === self::TYP_BOT) {
            if ($scope !== 'tools:call') {
                throw TokenVerificationException::unauthorized('Invalid scope for bot token');
            }
            $sub = $claims['sub'] ?? null;
            if (!is_string($sub)
                || !str_starts_with($sub, BotPrincipal::SUB_PREFIX)
                || trim(substr($sub, strlen(BotPrincipal::SUB_PREFIX))) === '') {
                throw TokenVerificationException::unauthorized('Invalid sub in bot token');
            }
            $kind = 'bot';
        } elseif ($typ === self::TYP_GUEST) {
            if ($scope !== 'tools:call') {
                throw TokenVerificationException::unauthorized('Invalid scope for guest token');
            }
            $sub = $claims['sub'] ?? null;
            if (!is_string($sub)
                || !str_starts_with($sub, self::GUEST_SUB_PREFIX)
                || trim(substr($sub, strlen(self::GUEST_SUB_PREFIX))) === '') {
                throw TokenVerificationException::unauthorized('Invalid sub in guest token');
            }
            $kind = 'guest';
        } else {
            throw TokenVerificationException::unauthorized('Invalid JWT typ');
        }

        // Rule 6: jti anti-replay within exp window.
        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || trim($jti) === '') {
            throw TokenVerificationException::unauthorized('Missing jti');
        }

        if ($enforceJti) {
            $ttl = max(1, ($exp - $now) + self::LEEWAY_SECONDS);
            $jtiKey = 'mcn:jti:' . sha1($jti);
            if (!$this->cache->add($jtiKey, 1, $ttl)) {
                throw TokenVerificationException::unauthorized('JWT jti replay detected');
            }
        }

        return [
            'header' => $header,
            'claims' => $claims,
            'kind' => $kind,
        ];
    }
}
