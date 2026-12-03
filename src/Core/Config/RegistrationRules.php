<?php

declare(strict_types=1);

namespace Nolviko\Core\Config;

/**
 * Registration settings (M02.03a). Modes: `open` (active at once), `verify` (email confirmation, the default),
 * `approval` (email confirmation, then an administrator approves) and `closed`. Every form has a honeypot and a
 * minimum fill time; the challenge is `none` (default) or `question` (built in, no external service); accepted
 * forms are limited per client network.
 */
final readonly class RegistrationRules
{
    public const OPEN = 'open';

    public const VERIFY = 'verify';

    public const APPROVAL = 'approval';

    public const CLOSED = 'closed';

    public const MODES = [self::OPEN, self::VERIFY, self::APPROVAL, self::CLOSED];

    public const CHALLENGE_NONE = 'none';

    public const CHALLENGE_QUESTION = 'question';

    /** Proof of work with the sum question as fallback (ADR-035). */
    public const CHALLENGE_WORK = 'work';

    public const CHALLENGES = [self::CHALLENGE_NONE, self::CHALLENGE_QUESTION, self::CHALLENGE_WORK];

    public const DEFAULT_MIN_SECONDS = 3;

    public const DEFAULT_NETWORK_SECONDS = 120;

    /** [minimum, maximum] of the integer settings. */
    public const RANGES = [
        'registration.min_seconds' => [0, 60],
        'registration.ip_interval_seconds' => [0, 86400],
    ];

    /** Settings edited in Admin > Registration (2026-11-29, owner rule: every setting from the panel). */
    public const SETTING_KEYS = ['registration.mode', 'registration.challenge', 'registration.min_seconds',
        'registration.ip_interval_seconds'];

    public function __construct(
        public string $mode = self::VERIFY,
        public int $minSeconds = self::DEFAULT_MIN_SECONDS,
        public int $networkSeconds = self::DEFAULT_NETWORK_SECONDS,
        public string $challenge = self::CHALLENGE_NONE,
    ) {
    }

    /**
     * Settings this object (from `config/local.php`) sets to something other than the built-in default, with their
     * value. They win over the values stored in the panel and are shown read-only there.
     *
     * @return array<string, string>
     */
    public function pinnedSettings(): array
    {
        $pinned = [];

        if ($this->mode !== self::VERIFY) {
            $pinned['registration.mode'] = $this->mode;
        }
        if ($this->challenge !== self::CHALLENGE_NONE) {
            $pinned['registration.challenge'] = $this->challenge;
        }
        if ($this->minSeconds !== self::DEFAULT_MIN_SECONDS) {
            $pinned['registration.min_seconds'] = (string) $this->minSeconds;
        }
        if ($this->networkSeconds !== self::DEFAULT_NETWORK_SECONDS) {
            $pinned['registration.ip_interval_seconds'] = (string) $this->networkSeconds;
        }

        return $pinned;
    }

    /**
     * The effective rules: a value stored in the panel fills each setting this object leaves at the default; an
     * invalid stored value is ignored.
     *
     * @param array<string, string> $stored Stored settings by key (SiteSettings::values()).
     */
    public function withStored(array $stored): self
    {
        $pinned = $this->pinnedSettings();
        $value = static fn(string $key): ?string => isset($pinned[$key]) ? null : ($stored[$key] ?? null);
        $int = static function (?string $raw, string $key, int $fallback): int {
            [$minimum, $maximum] = self::RANGES[$key];

            return $raw !== null && preg_match('/^[0-9]{1,6}$/D', $raw) === 1 && (int) $raw >= $minimum
                && (int) $raw <= $maximum ? (int) $raw : $fallback;
        };
        $mode = $value('registration.mode');
        $challenge = $value('registration.challenge');

        return new self(
            $mode !== null && in_array($mode, self::MODES, true) ? $mode : $this->mode,
            $int($value('registration.min_seconds'), 'registration.min_seconds', $this->minSeconds),
            $int($value('registration.ip_interval_seconds'), 'registration.ip_interval_seconds', $this->networkSeconds),
            $challenge !== null && in_array($challenge, self::CHALLENGES, true) ? $challenge : $this->challenge,
        );
    }
}
