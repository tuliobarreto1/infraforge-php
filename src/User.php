<?php

declare(strict_types=1);

namespace InfraForge;

final class User
{
    /**
     * @param array<string, mixed>|null $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $email,
        public readonly string $role,
        public readonly ?array $metadata = null,
        public readonly ?string $createdAt = null,
    ) {
    }
}
