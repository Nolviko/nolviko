<?php

declare(strict_types=1);

namespace Nolviko\Tests\Support;

use Nolviko\Core\View\TemplateRenderer;

/** Keeps the context of each render so tests can check the data a theme receives (theme API 1.2). */
final class CapturingRenderer implements TemplateRenderer
{
    /** @var array<string, array<string, mixed>> Template name => context of its last render. */
    public array $contexts = [];

    public function __construct(private readonly ?TemplateRenderer $inner = null)
    {
    }

    public function render(string $name, array $context = []): string
    {
        $this->contexts[$name] = $context;

        return $this->inner?->render($name, $context) ?? '';
    }
}
