<?php

declare(strict_types=1);

namespace Nolviko\Core\Extensions;

use SensitiveParameter;

/** What a registration hook sees (API 1.5.0, 2026-12-02): never the password. */
final readonly class RegistrationInput
{
    public function __construct(
        public string $username,
        #[SensitiveParameter] public string $email,
        public string $ip,
    ) {
    }
}
