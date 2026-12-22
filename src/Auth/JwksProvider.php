<?php

namespace Mcn\AgentSdk\Auth;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

class JwksProvider
{
    private const CACHE_TTL_SECONDS = 600;       // 10 minutes
    private const FALLBACK_TTL_SECONDS = 86400;  // 24 hours
    private const REFRESH_COOLDOWN_SECONDS = 60; // 1 per minute

    public function __construct(
        protected CacheRepository $cache,
        protected string $jwksUri,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getKeys(bool $forceRefresh = false): array
    {
        if ($this->jwksUri === '') {
            return [];
        }

        // Local file path (for conformance tests and workbench)
        if (!preg_match('/^https?:\/\//i', $this->jwksUri)) {
            return $this->loadFromFile($this->jwksUri);
        }

        $cacheKey = $this->cacheKey('fresh');
        $fallbackKey = $this->cacheKey('fallback');

        if (!$forceRefresh) {
            $cached = $this->cache->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        if ($forceRefresh) {
            $cooldownKey = $this->cacheKey('refresh_cooldown');
            if (!$this->cache->add($cooldownKey, 1, self::REFRESH_COOLDOWN_SECONDS)) {
                $cached = $this->cache->get($cacheKey) ?? $this->cache->get($fallbackKey);
                return is_array($cached) ? $cached : [];
            }
        }

        try {
            $response = Http::timeout(5)->acceptJson()->get($this->jwksUri);
            if ($response->successful()) {
                $data = $response->json();
                $keys = $this->extractKeys($data);
                if ($keys !== []) {
                    $this->cache->put($cacheKey, $keys, self::CACHE_TTL_SECONDS);
                    $this->cache->put($fallbackKey, $keys, self::FALLBACK_TTL_SECONDS);
                    return $keys;
                }
            }
        } catch (\Throwable) {
            // Fall through to stale 24h fallback cache
        }

        $fallback = $this->cache->get($fallbackKey);
        return is_array($fallback) ? $fallback : [];
    }

    public function findKey(string $kid): ?array
    {
        $keys = $this->getKeys(false);
        foreach ($keys as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return $key;
            }
        }

        // Unknown kid triggers one rate-limited refresh per minute
        $refreshed = $this->getKeys(true);
        foreach ($refreshed as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return $key;
            }
        }

        return null;
    }

    protected function loadFromFile(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $this->extractKeys($data) : [];
    }

    protected function extractKeys(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }

        $keys = $data['jwks']['keys'] ?? $data['keys'] ?? [];
        return is_array($keys) ? $keys : [];
    }

    protected function cacheKey(string $suffix): string
    {
        return 'mcn:jwks:' . sha1($this->jwksUri) . ':' . $suffix;
    }
}
