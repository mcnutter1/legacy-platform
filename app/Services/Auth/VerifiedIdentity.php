<?php

namespace App\Services\Auth;

final class VerifiedIdentity
{
    /** @param list<string> $roles @param list<string> $amr */
    public function __construct(
        public readonly string $principalType,
        public readonly string $principalId,
        public readonly ?string $email,
        public readonly ?string $name,
        public readonly ?string $username,
        public readonly array $roles,
        public readonly ?string $sessionToken,
        public readonly int $expiresAt,
        public readonly ?int $issuedAt = null,
        public readonly array $amr = [],
        public readonly ?int $authTime = null,
    ) {}

    public function withAuthMethods(array $amr, ?int $authTime): self
    {
        return new self($this->principalType, $this->principalId, $this->email, $this->name, $this->username, $this->roles,
            $this->sessionToken, $this->expiresAt, $this->issuedAt, $amr, $authTime);
    }
}
