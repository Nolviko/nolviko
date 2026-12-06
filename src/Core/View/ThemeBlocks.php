<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

/**
 * Theme API 1.1 (2026-12-06): the stable named blocks of core templates. A theme extends `@core/<template>` and
 * replaces one block instead of copying the file. Like slot IDs these names are a contract: renaming or removing one
 * is a breaking change. Blocks added in 1.1 use named end tags (`{% endblock <name> %}`) and wrap existing markup
 * on the same lines, so the default output is byte-identical; strip() removes exactly those tags, which lets themes
 * that recorded a 1.0 baseline of a template stay compatible (ThemeCompatibility).
 */
final class ThemeBlocks
{
    public const VERSION = 1;

    /** Template => block names a theme may override. */
    public const NAMES = [
        'layouts/page.twig' => ['head', 'header', 'primary_nav', 'user_menu', 'content', 'sidebar', 'footer'],
        'forums/index.twig' => ['category', 'forum_row'],
        'forums/show.twig' => ['thread_row'],
        'forums/discussions.twig' => ['discussion_row'],
        'threads/show.twig' => ['thread_header', 'thread_solution', 'post_list'],
        'components/post.twig' => ['post_author', 'post_header', 'post_body', 'post_footer'],
    ];

    /** Blocks introduced by theme API 1.1 (the others existed in 1.0). */
    public const ADDED = ['primary_nav', 'user_menu', 'sidebar', 'category', 'forum_row', 'thread_row',
        'discussion_row', 'thread_header', 'post_list', 'post_author', 'post_header', 'post_body', 'post_footer',
        // Theme API 1.2 (2026-12-07): an empty slot before the post list for the accepted answer.
        'thread_solution'];

    /** The template source without the block tags added in 1.1 and 1.2: what it was before they were added. */
    public static function strip(string $source): string
    {
        $names = implode('|', self::ADDED);

        return (string) preg_replace('/\{% (?:block|endblock) (?:' . $names . ') %\}/', '', $source);
    }
}
