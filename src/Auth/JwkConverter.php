<?php

namespace Mcn\AgentSdk\Auth;

class JwkConverter
{
    // ASN.1 DER SubjectPublicKeyInfo header for EC P-256 (prime256v1)
    private const P256_SPKI_PREFIX = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00\x04";

    public static function base64UrlDecode(string $input): string
    {
        $remainder = strlen($input) % 4;
        if ($remainder !== 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($input, '-_', '+/'), true);
        if ($decoded === false) {
            throw TokenVerificationException::unauthorized('Invalid base64url encoding');
        }

        return $decoded;
    }

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function ecJwkToPem(array $jwk): string
    {
        if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256') {
            throw TokenVerificationException::unauthorized('Unsupported JWK key type or curve');
        }

        $x = self::base64UrlDecode((string) ($jwk['x'] ?? ''));
        $y = self::base64UrlDecode((string) ($jwk['y'] ?? ''));

        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw TokenVerificationException::unauthorized('Invalid EC P-256 coordinate length');
        }

        $der = self::P256_SPKI_PREFIX . $x . $y;

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    public static function ecPrivateJwkToPem(array $jwk): string
    {
        if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256') {
            throw new \RuntimeException('Unsupported JWK key type or curve');
        }

        $d = str_pad(self::base64UrlDecode((string) ($jwk['d'] ?? '')), 32, "\x00", STR_PAD_LEFT);
        $x = str_pad(self::base64UrlDecode((string) ($jwk['x'] ?? '')), 32, "\x00", STR_PAD_LEFT);
        $y = str_pad(self::base64UrlDecode((string) ($jwk['y'] ?? '')), 32, "\x00", STR_PAD_LEFT);

        $body = "\x02\x01\x01"
            . "\x04\x20" . $d
            . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
            . "\xa1\x44\x03\x42\x00\x04" . $x . $y;

        $der = "\x30" . chr(strlen($body)) . $body;

        return "-----BEGIN EC PRIVATE KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END EC PRIVATE KEY-----\n";
    }

    /**
     * Convert 64-byte IEEE-P1363 (r || s) ECDSA signature to ASN.1 DER for OpenSSL.
     */
    public static function p1363ToDer(string $signature): string
    {
        if (strlen($signature) !== 64) {
            throw TokenVerificationException::unauthorized('Invalid ES256 signature length');
        }

        $r = self::encodeDerInteger(substr($signature, 0, 32));
        $s = self::encodeDerInteger(substr($signature, 32, 32));
        $body = $r . $s;

        return "\x30" . chr(strlen($body)) . $body;
    }

    /**
     * Convert ASN.1 DER ECDSA signature from OpenSSL to 64-byte IEEE-P1363 (r || s).
     */
    public static function derToP1363(string $der): string
    {
        $offset = 0;
        if (ord($der[$offset] ?? '') !== 0x30) {
            throw new \RuntimeException('Invalid DER sequence');
        }
        $offset += 2; // skip 0x30 and sequence length

        $r = self::readDerInteger($der, $offset);
        $s = self::readDerInteger($der, $offset);

        return str_pad($r, 32, "\x00", STR_PAD_LEFT)
            . str_pad($s, 32, "\x00", STR_PAD_LEFT);
    }

    private static function encodeDerInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . chr(strlen($bytes)) . $bytes;
    }

    private static function readDerInteger(string $der, int &$offset): string
    {
        if (ord($der[$offset] ?? '') !== 0x02) {
            throw new \RuntimeException('Invalid DER integer');
        }
        $offset++;
        $length = ord($der[$offset]);
        $offset++;
        $bytes = substr($der, $offset, $length);
        $offset += $length;

        return ltrim($bytes, "\x00");
    }
}
