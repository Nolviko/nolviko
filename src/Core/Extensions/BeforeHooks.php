<?php

declare(strict_types=1);

namespace Nolviko\Core\Extensions;

use Closure;
use Throwable;

/** Synchronous, typed, ordered and bounded hooks; failures deny the write and cannot bypass core validation. */
final class BeforeHooks
{
    /** @var array<string, Closure(PostingInput): HookDecision> */
    private array $posting = [];

    /** @var array<string, Closure(RegistrationInput): HookDecision> */
    private array $registration = [];

    public function addRegistration(string $owner, Closure $hook): void
    {
        if (isset($this->registration[$owner]) || count($this->registration) >= 8) {
            throw new ExtensionFailure('extension_hook_duplicate');
        }

        $this->registration[$owner] = $hook;
    }

    /**
     * The translation key of the first refusal, or null. Runs after the built-in checks and before any account is
     * looked at; a hook may ask an outside service. A broken hook never closes registration.
     */
    public function registration(RegistrationInput $input): ?string
    {
        foreach ($this->registration as $owner => $hook) {
            try {
                $decision = $hook($input);
            } catch (Throwable) {
                continue;
            }

            if (
                $decision instanceof HookDecision && $decision->reason !== null
                && str_starts_with($decision->reason, str_replace('/', '.', $owner) . '.')
                && preg_match('/^[a-z][a-z0-9_.]{1,255}$/D', $decision->reason) === 1
            ) {
                return $decision->reason;
            }
        }

        return null;
    }

    public function add(string $owner, Closure $hook): void
    {
        if (isset($this->posting[$owner]) || count($this->posting) >= 32) {
            throw new ExtensionFailure('extension_hook_duplicate');
        }

        $this->posting[$owner] = $hook;
    }

    public function posting(PostingInput $input): string
    {
        $content = $input->content;
        foreach ($this->posting as $owner => $hook) {
            $start = hrtime(true);
            $decision = $hook(new PostingInput($input->userId, $input->forumId, $content));
            if (!$decision instanceof HookDecision || hrtime(true) - $start > 50000000) {
                throw new ExtensionFailure('extension_hook_failed');
            }

            if ($decision->reason !== null) {
                if (
                    !str_starts_with($decision->reason, str_replace('/', '.', $owner) . '.')
                    || preg_match('/^[a-z][a-z0-9_.]{1,255}$/D', $decision->reason) !== 1
                ) {
                    throw new ExtensionFailure('extension_namespace_invalid');
                }

                throw new ExtensionFailure('extension_hook_denied:' . $decision->reason);
            }

            if ($decision->replacement !== null) {
                $content = (new PostingInput($input->userId, $input->forumId, $decision->replacement))->content;
            }
        }

        return $content;
    }
}
