<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

use MessageFormatter;
use Nolviko\Core\Locale\MessageTranslator;

/**
 * Theme translations (theme API 1.1) over the core translator: a theme's own `theme.<id>.*` keys in the current
 * locale, then in English; every other key, and any key the theme lacks, goes to the core catalog. Messages use
 * the same ICU MessageFormat as the core.
 */
final readonly class ThemeMessages implements MessageTranslator
{
    /** @param array<string, array<string, string>> $messages Locale => key => message. */
    public function __construct(private MessageTranslator $inner, private array $messages)
    {
    }

    public function translate(string $id, array $parameters = []): string
    {
        $message = $this->message($id);
        if ($message === null) {
            return $this->inner->translate($id, $parameters);
        }
        if ($parameters === []) {
            return $message;
        }
        $formatted = MessageFormatter::formatMessage($this->inner->locale(), $message, $parameters);

        return is_string($formatted) ? $formatted : $message;
    }

    public function has(string $id): bool
    {
        return $this->message($id) !== null || $this->inner->has($id);
    }

    public function locale(): string
    {
        return $this->inner->locale();
    }

    private function message(string $id): ?string
    {
        return $this->messages[$this->inner->locale()][$id] ?? $this->messages['en'][$id] ?? null;
    }
}
