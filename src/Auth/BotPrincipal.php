<?php

namespace Mcn\AgentSdk\Auth;

use Illuminate\Contracts\Auth\Authenticatable;

/** An MCN bot acting on its own behalf. It has no row in the tenant's users table. */
class BotPrincipal implements Authenticatable
{
    public const SUB_PREFIX = 'mcn:bot:';

    public function __construct(
        protected string $id,
        protected ?string $name = null,
        protected ?string $requesterId = null,
        protected ?string $requesterUsername = null,
    ) {
    }

    public static function fromClaims(array $claims): self
    {
        $act = is_array($claims['act'] ?? null) ? $claims['act'] : [];
        $string = fn (mixed $value): ?string => is_scalar($value) && (string) $value !== '' ? (string) $value : null;

        return new self(
            (string) ($claims['sub'] ?? ''),
            $string($act['bot_name'] ?? null),
            $string($act['mcn_user'] ?? null),
            $string($act['mcn_username'] ?? null),
        );
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name ?? $this->id;
    }

    public function isBot(): bool
    {
        return true;
    }

    /**
     * The MCN team member who asked. For records only, never for authorization.
     *
     * @return array{id: ?string, username: ?string}
     */
    public function requestedBy(): array
    {
        return ['id' => $this->requesterId, 'username' => $this->requesterUsername];
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): string
    {
        return '';
    }

    public function setRememberToken($value): void
    {
    }

    public function getRememberTokenName(): string
    {
        return '';
    }
}
