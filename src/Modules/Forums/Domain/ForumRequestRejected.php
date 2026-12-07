<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Domain;

use RuntimeException;

/**
 * A community request that the rules refuse (2026-12-07, ADR-047). The message is a reason code:
 * `request_not_allowed`, `request_pending_exists`, `request_limit`, `request_name_taken`, `request_title_invalid`,
 * `request_too_long`, `request_category_missing`, `request_not_pending`.
 */
final class ForumRequestRejected extends RuntimeException
{
}
