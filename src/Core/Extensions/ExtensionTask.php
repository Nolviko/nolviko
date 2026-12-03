<?php

declare(strict_types=1);

namespace Nolviko\Core\Extensions;

use Closure;
use Doctrine\DBAL\Connection;
use Nolviko\Core\Mail\Mailer;

/** What a background task of an extension works with (API 1.5.0, 2026-12-03). */
final readonly class ExtensionTask
{
    /**
     * @param Connection $db The extension's guarded connection.
     * @param Closure(): Mailer $mailer Reads the mail settings on first use.
     * @param string $siteUrl The configured site address, empty when unset.
     * @param int $deadline hrtime(true) value after which the task should stop.
     */
    public function __construct(
        public Connection $db,
        public Closure $mailer,
        public string $siteUrl,
        public int $deadline,
    ) {
    }
}
