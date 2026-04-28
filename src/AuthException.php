<?php

declare(strict_types=1);

namespace InfraForge;

class AuthException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $pending = false)
    {
        parent::__construct($message);
    }
}
