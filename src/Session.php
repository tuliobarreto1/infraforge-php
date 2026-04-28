<?php

declare(strict_types=1);

namespace InfraForge;

final class Session
{
    public function __construct(
        public readonly User $user,
        public readonly string $token,
    ) {
    }
}
