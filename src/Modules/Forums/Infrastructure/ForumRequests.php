<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Nolviko\Core\Events\Outbox;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Modules\Admin\Infrastructure\ForumAdmin;
use Nolviko\Modules\Forums\Domain\ForumRequestRejected;
use Nolviko\Modules\Forums\Domain\ForumRuleViolation;
use Nolviko\Modules\Forums\Domain\ForumType;
use Nolviko\Modules\Permissions\Domain\SubjectPermissions;
use Nolviko\Modules\Threads\Domain\CreateThread;
use Nolviko\Modules\Threads\Infrastructure\AuditTrail;

/**
 * Community requests (2026-12-07, ADR-047): a member proposes a community, an administrator approves it (an
 * ordinary forum under the configured category) or rejects it with a note. The requester only proposes; they do
 * not own or moderate the forum. Whether the feature is switched on (ThemeFeatures) is the HTTP layer's check.
 */
final class ForumRequests
{
    public const PERMISSION = 'forum.request';

    public const MAX_DESCRIPTION = 500;

    public const MAX_REASON = 1000;

    public const MAX_NOTE = 500;

    private const QUEUE_LIMIT = 100;

    public function __construct(
        private readonly Connection $db,
        private readonly ForumAdmin $forums,
        private readonly SiteSettings $settings,
    ) {
    }

    /** @throws ForumRequestRejected */
    public function submit(SubjectPermissions $member, string $title, string $description, string $reason): int
    {
        $userId = $member->userId;
        if ($userId === null || !$member->allows(self::PERMISSION)) {
            throw new ForumRequestRejected('request_not_allowed');
        }
        $title = self::title($title);
        $description = trim($description);
        $reason = trim($reason);
        if (mb_strlen($description) > self::MAX_DESCRIPTION || mb_strlen($reason) > self::MAX_REASON) {
            throw new ForumRequestRejected('request_too_long');
        }
        $key = self::key($title);

        return (int) $this->db->transactional(function (Connection $db) use (
            $userId,
            $title,
            $key,
            $description,
            $reason
): int {
            // One member's requests are serialised on their user row, so a double click cannot add two.
            $status = $db->fetchOne('SELECT status FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($status !== 'active') {
                throw new ForumRequestRejected('request_not_allowed');
            }
            if ($db->fetchOne("SELECT 1 FROM forum_requests WHERE user_id = ? AND status = 'pending'", [$userId])) {
                throw new ForumRequestRejected('request_pending_exists');
            }
            $limit = (int) ($this->settings->get('communities.monthly_limit')
                ?? SiteSettings::DEFAULTS['communities.monthly_limit']);
            $since = self::now()->modify('-30 days')->format('Y-m-d H:i:s.u');
            if (
                (int) $db->fetchOne('SELECT COUNT(*) FROM forum_requests WHERE user_id = ? AND created_at >= ?', [
                $userId, $since]) >= $limit
            ) {
                throw new ForumRequestRejected('request_limit');
            }
            if ($this->taken($key)) {
                throw new ForumRequestRejected('request_name_taken');
            }
            $db->insert('forum_requests', ['user_id' => $userId, 'title' => $title, 'title_key' => $key,
                'description' => $description, 'reason' => $reason, 'status' => 'pending',
                'created_at' => self::now()->format('Y-m-d H:i:s.u')]);

            return (int) $db->lastInsertId();
        });
    }

    /**
     * @return list<array{id: int, title: string, status: string, forum_url: null, forum_id: ?int, note: string,
     *     created_at: string}>
     */
    public function mine(int $userId): array
    {
        return array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'title' => (string) $row['title'],
            'status' => (string) $row['status'], 'forum_url' => null,
            'forum_id' => $row['forum_id'] === null ? null : (int) $row['forum_id'], 'note' => (string) $row['note'],
            'created_at' => (string) $row['created_at']], $this->db->fetchAllAssociative(
                'SELECT id, title, status, forum_id, note, created_at FROM forum_requests WHERE user_id = ? '
                    . 'ORDER BY id DESC LIMIT 50',
                [$userId],
            ));
    }

    /**
     * Pending requests, oldest first, with the title of an existing forum that looks the same (letters and digits).
     *
     * @return list<array{id: int, user_id: int, username: string, title: string, description: string,
     *     reason: string, similar: ?string, created_at: string}>
     */
    public function queue(): array
    {
        $forums = [];
        foreach ($this->db->fetchFirstColumn("SELECT title FROM forums WHERE type <> 'link'") as $title) {
            $forums[self::loose((string) $title)] ??= (string) $title;
        }

        return array_map(
            static fn(array $row): array => ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id'],
            'username' => (string) $row['username'], 'title' => (string) $row['title'],
            'description' => (string) $row['description'], 'reason' => (string) $row['reason'],
            'similar' => self::similar((string) $row['title'], $forums), 'created_at' => (string) $row['created_at']],
            $this->db->fetchAllAssociative(
                'SELECT r.id, r.user_id, u.username, r.title, r.description, r.reason, r.created_at FROM '
                    . "forum_requests r INNER JOIN users u ON u.id = r.user_id WHERE r.status = 'pending' "
                    . 'ORDER BY r.created_at, r.id LIMIT ' . self::QUEUE_LIMIT,
            )
        );
    }

    public function pendingCount(): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM forum_requests WHERE status = 'pending'");
    }

    /**
     * Creates the forum (title and description as the administrator edited them) and closes the request.
     *
     * @throws ForumRequestRejected `request_not_pending`, `request_category_missing`, `request_title_invalid`,
     *     `request_too_long`.
     */
    public function approve(int $adminId, int $id, string $title, string $description): int
    {
        $title = self::title($title);
        $description = trim($description);
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new ForumRequestRejected('request_too_long');
        }

        return (int) $this->db->transactional(function (Connection $db) use (
            $adminId,
            $id,
            $title,
            $description
): int {
            $request = $this->pending($db, $id);
            $category = (int) ($this->settings->get('communities.category') ?? 0);
            if ($category < 1 || $db->fetchOne("SELECT type FROM forums WHERE id = ?", [$category]) !== 'category') {
                throw new ForumRequestRejected('request_category_missing');
            }
            // Review fix: a forum may have taken the name since the request was sent; an address already in use
            // gets the request id appended, so the administrator never meets an error page.
            if ($this->forumNamed(self::key($title))) {
                throw new ForumRequestRejected('request_name_taken');
            }
            $slug = CreateThread::slug($title) ?: 'community';
            if ($db->fetchOne('SELECT 1 FROM forums WHERE slug = ?', [$slug])) {
                $slug .= '-' . $request['id'];
            }
            try {
                $forum = $this->forums->create($adminId, ForumType::Forum, $title, $slug, $category);
            } catch (ForumRuleViolation) {
                throw new ForumRequestRejected('request_name_taken');
            }
            if ($description !== '') {
                $this->forums->update($adminId, $forum->id, $forum->title, $forum->slug, $description);
            }
            $this->decide($db, $request, 'approved', $adminId, $forum->id, '');

            return $forum->id;
        });
    }

    /** @throws ForumRequestRejected `request_not_pending`, `request_too_long`. */
    public function reject(int $adminId, int $id, string $note): void
    {
        $note = trim($note);
        if (mb_strlen($note) > self::MAX_NOTE) {
            throw new ForumRequestRejected('request_too_long');
        }
        $this->db->transactional(function (Connection $db) use ($adminId, $id, $note): void {
            $this->decide($db, $this->pending($db, $id), 'rejected', $adminId, null, $note);
        });
    }

    /** @return array{id: int, user_id: int, title: string} */
    private function pending(Connection $db, int $id): array
    {
        $row = $db->fetchAssociative('SELECT id, user_id, title, status FROM forum_requests WHERE id = ? FOR UPDATE', [
            $id]);
        if ($row === false || $row['status'] !== 'pending') {
            throw new ForumRequestRejected('request_not_pending');
        }

        return ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id'], 'title' => (string) $row['title']];
    }

    /** @param array{id: int, user_id: int, title: string} $request */
    private function decide(
        Connection $db,
        array $request,
        string $status,
        int $adminId,
        ?int $forum,
        string $note,
    ): void {
        $at = self::now()->format('Y-m-d H:i:s.u');
        $db->update('forum_requests', ['status' => $status, 'forum_id' => $forum, 'decided_by' => $adminId,
            'decided_at' => $at, 'note' => $note], ['id' => $request['id']]);
        $action = $status === 'approved' ? 'approve' : 'reject';
        (new AuditTrail($db, new Outbox($db)))->record(
            'forum_request.' . $action,
            'forum_request.' . $status,
            'forum_request',
            $request['id'],
            $adminId,
            $note === '' ? null : $note,
            $at,
            [
            'title' => $request['title'],
            'forum_id' => $forum]
        );
        $db->insert('member_notifications', ['user_id' => $request['user_id'], 'actor_id' => $adminId,
            'kind' => $status === 'approved' ? 'community_ok' : 'community_no',
            'dedupe_key' => 'community_request:' . $request['id'], 'created_at' => $at]);
    }

    /** @throws ForumRequestRejected `request_title_invalid` */
    private static function title(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '' || mb_strlen($title) > ForumAdmin::MAX_TITLE || !mb_check_encoding($title, 'UTF-8')) {
            throw new ForumRequestRejected('request_title_invalid');
        }

        return $title;
    }

    private static function key(string $title): string
    {
        return mb_strtolower($title);
    }

    /** Letters and digits only, for "looks the same" hints. */
    private static function loose(string $title): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title));
    }

    /** @param array<string, string> $forums loose title => title */
    private static function similar(string $title, array $forums): ?string
    {
        $loose = self::loose($title);
        foreach ($forums as $key => $name) {
            if ($key !== '' && ($key === $loose || str_starts_with($loose, $key) || str_starts_with($key, $loose))) {
                return $name;
            }
        }

        return null;
    }

    private function taken(string $key): bool
    {
        if ($this->db->fetchOne("SELECT 1 FROM forum_requests WHERE title_key = ? AND status = 'pending'", [$key])) {
            return true;
        }

        return $this->forumNamed($key);
    }

    /** Whether an existing forum has this name (case and spacing ignored). */
    private function forumNamed(string $key): bool
    {
        foreach ($this->db->fetchFirstColumn('SELECT title FROM forums') as $existing) {
            if (self::key(trim((string) preg_replace('/\s+/u', ' ', (string) $existing))) === $key) {
                return true;
            }
        }

        return false;
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
