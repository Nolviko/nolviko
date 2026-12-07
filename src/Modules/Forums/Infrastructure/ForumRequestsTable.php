<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Infrastructure;

use Nolviko\Core\Database\Migration\Migration;
use Nolviko\Core\Database\Migration\MigrationException;
use Nolviko\Core\Database\Migration\MigrationPhase;

/**
 * 0086 (2026-12-07, ADR-047): community requests. A member proposes a community; an administrator approves it (an
 * ordinary forum is created) or rejects it with a note. `title_key` is the normalised title for duplicate checks.
 * `forum.request` is allowed by default (PermissionCatalog); the feature stays dormant until a theme switches it on.
 */
final class ForumRequestsTable implements Migration
{
    public function id(): string
    {
        return '0086_forum_requests';
    }

    public function phase(): MigrationPhase
    {
        return MigrationPhase::Expand;
    }

    public function statements(string $backend): array
    {
        if ($backend !== 'mysql') {
            throw new MigrationException('migration_backend_unsupported:' . $backend);
        }

        return [
            'CREATE TABLE forum_requests (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id BIGINT NOT NULL, '
                . 'title VARCHAR(100) NOT NULL, title_key VARCHAR(100) NOT NULL, description VARCHAR(500) NOT NULL '
                . "DEFAULT '', reason VARCHAR(1000) NOT NULL DEFAULT '', status VARCHAR(10) CHARACTER SET ascii "
                . 'COLLATE ascii_bin NOT NULL, forum_id BIGINT NULL, decided_by BIGINT NULL, decided_at '
                . "DATETIME(6) NULL, note VARCHAR(500) NOT NULL DEFAULT '', created_at DATETIME(6) NOT NULL, "
                . 'INDEX ix_forum_requests_queue (status, created_at), INDEX ix_forum_requests_user (user_id, '
                . 'created_at), INDEX ix_forum_requests_title (title_key, status), CONSTRAINT '
                . 'fk_forum_requests_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE, CONSTRAINT '
                . 'fk_forum_requests_forum FOREIGN KEY (forum_id) REFERENCES forums (id) ON DELETE SET NULL, '
                . 'CONSTRAINT fk_forum_requests_decider FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE '
                . 'SET NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }
}
