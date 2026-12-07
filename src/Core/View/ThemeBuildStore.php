<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

use Nolviko\Core\Locale\TranslatorFactory;
use Nolviko\Core\Routing\ReleaseId;
use Throwable;

/** Immutable validated snapshots and a single atomic activation pointer; a failed build cannot replace it. */
final readonly class ThemeBuildStore
{
    /** Content types of theme files (theme API 1.1). */
    private const TYPES = ['woff2' => 'font/woff2', 'webp' => 'image/webp', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml'];

    public function __construct(public string $root, public string $storage)
    {
    }

    public function directory(): string
    {
        $path = $this->storage . '/theme-builds';
        if (
            is_link($this->storage) || !is_dir($this->storage) || is_link($path)
            || (!is_dir($path) && !mkdir($path, 0700, true))
        ) {
            throw new TemplateException('theme_storage_unavailable');
        }
        ThemeCatalog::contained($this->storage, $path);
        return $path;
    }

    public function build(string $theme, array $input, int $owner): array
    {
        if ($owner < 1 || count(glob($this->directory() . '/build-*') ?: []) >= 128) {
            throw new TemplateException('theme_build_limit');
        }
        $catalog = new ThemeCatalog($this->root . '/themes');
        $chain = ThemeChain::resolve($catalog->directory, $theme);
        $core = ThemeFiles::core($this->root . '/views');
        $sources = [];
        $tokens = [];
        $assets = [];
        $warnings = [];
        $sourceBytes = 0;
        // Theme API 1.1: fonts and images by content hash; a child theme's file wins over a parent's same name.
        $fileIndex = [];
        $fileNames = [];
        $messages = [];
        $settingsSchema = [];
        $features = [];
        foreach (array_reverse($chain->themes) as $id) {
            $manifest = $catalog->manifest($id);
            if (version_compare(PHP_VERSION, $manifest->data['minimum_php'], '<')) {
                throw new TemplateException('theme_runtime_incompatible');
            }
            if (!$manifest->satisfiedBy(ThemeCompatibility::coreVersion($this->root))) {
                throw new TemplateException('theme_core_too_old');
            }
            $files = ThemeFiles::read($catalog->directory . '/' . $id);
            $sourceBytes += array_sum(array_map(strlen(...), $files));
            if ($sourceBytes > 8388608) {
                throw new TemplateException('theme_package_limit');
            }
            $sources[$id] = $files;
            $raw = isset($files['tokens.json']) ? json_decode($files['tokens.json'], true, 16) : [];
            if (!is_array($raw)) {
                throw new TemplateException('theme_tokens_invalid');
            }
            $tokens = array_replace_recursive($tokens, $raw);
            foreach ($manifest->data['translations'] as $locale) {
                foreach (self::messages($id, $files['translations/' . $locale . '.json'] ?? null) as $key => $text) {
                    $messages[$locale][$key] = $text;
                }
            }
            $features = array_merge($features, $manifest->data['features']);
            if ($id === $theme) {
                $settingsSchema = ThemeSettingsSchema::parse($manifest->data['settings'], $id);
            }
            foreach ($files as $name => $body) {
                if (ThemeFiles::isBinary($name)) {
                    $sha = hash('sha256', $body);
                    $fileIndex[$sha] = ['theme' => $id, 'name' => $name];
                    $fileNames[substr($name, 7)] = $sha . '.' . pathinfo($name, PATHINFO_EXTENSION);
                }
            }
            foreach ($manifest->data['assets'] as $asset) {
                $body = $files['assets/' . $asset] ?? throw new TemplateException('theme_asset_invalid');
                $assets[$id . '/' . $asset] = ThemeAssetBuilder::build($asset, $body, $fileNames);
            }
            foreach (ThemeCompatibility::report($manifest, $files, $core) as $row) {
                if ($row['status'] !== 'compatible') {
                    $warnings[] = ['theme' => $id] + $row;
                }
            }
        }
        $tokens = ThemeTokens::clean(array_replace_recursive($tokens, $input));
        $data = ['theme' => $theme,
            'tokens' => $tokens,
            'owner' => $owner,
            'core_hash' => ThemeFiles::fingerprint($core),
            'release' => ReleaseId::fromFile($this->root . '/config/release.php'), 'warnings' => $warnings,
            'assets' => $assets, 'source_hash' => ThemeFiles::fingerprint($sources)];
        if ($fileIndex !== []) {
            // Only themes with files get these keys, so text-only builds keep their 1.0 hash.
            $data['files'] = $fileIndex;
            $data['file_names'] = $fileNames;
        }
        if ($settingsSchema !== []) {
            $data['settings_schema'] = $settingsSchema;
        }
        if ($messages !== []) {
            $data['messages'] = $messages;
        }
        if ($features !== []) {
            // Theme API 1.3: only themes with features get the key, so other builds keep their hash.
            $features = array_values(array_unique($features));
            sort($features);
            $data['features'] = $features;
        }
        $hash = ThemeFiles::fingerprint($data);
        $final = $this->directory() . '/build-' . $hash;
        if (!is_dir($final)) {
            $stage = $this->directory() . '/stage-' . bin2hex(random_bytes(12));
            if (!mkdir($stage, 0700)) {
                throw new TemplateException('theme_storage_unavailable');
            }
            try {
                foreach ($sources as $id => $files) {
                    foreach ($files as $name => $body) {
                        self::file($stage . '/themes/' . $id . '/' . $name, $body);
                    }
                }
                foreach ($core as $name => $body) {
                    self::file($stage . '/core/' . $name, $body);
                }
                self::file($stage . '/build.json', json_encode($data, JSON_THROW_ON_ERROR));
                // Compile every effective template under the real strict policy before a pointer can reference it.
                $renderer = TwigFactory::create(
                    $this->root,
                    $stage . '/validation-no-cache',
                    TranslatorFactory::create($this->root . '/translations', 'en'),
                    activeTheme: $theme,
                    themesDirectory: $stage . '/themes',
                    coreViews: $stage . '/core',
                    cacheIdentity: $hash
                );
                $names = array_keys($core);
                foreach ($sources as $files) {
                    foreach (array_keys($files) as $name) {
                        if (str_starts_with($name, 'views/')) {
                            $names[] = substr($name, 6);
                        }
                    }
                }
                $renderer->warm(array_values(array_unique($names)));
                if (!rename($stage, $final)) {
                    throw new TemplateException('theme_build_failed');
                }
                TwigFactory::create(
                    $this->root,
                    $this->storage,
                    TranslatorFactory::create($this->root . '/translations', 'en'),
                    activeTheme: $theme,
                    themesDirectory: $final . '/themes',
                    coreViews: $final . '/core',
                    cacheIdentity: $hash
                )
                    ->warm(array_values(array_unique($names)));
            } finally {
                ThemeBuildCleanup::remove($this->directory(), $stage);
            }
        }
        foreach ($fileIndex as $sha => $entry) {
            $this->atomic('files/' . $sha . '.json', ['build' => $hash] + $entry);
        }
        $draft = ['build' => $hash, 'owner' => $owner, 'theme' => $theme, 'tokens' => $tokens,
            'base' => $this->pointer(), 'warnings' => count($warnings)];
        $this->atomic('draft-' . $owner . '.json', $draft);
        return $draft;
    }

    /**
     * A theme font or image by `<sha256>.<extension>` (theme API 1.1), or null. The index entry names the build that
     * holds it; the bytes are re-hashed before they are served, so a changed or swapped file is never returned.
     *
     * @return array{type: string, body: string}|null
     */
    public function servedFile(string $file): ?array
    {
        if (preg_match('/^([a-f0-9]{64})\.(woff2|webp|png|jpg|svg)$/D', $file, $match) !== 1) {
            return null;
        }
        $index = $this->directory() . '/files/' . $match[1] . '.json';
        $entry = is_file($index) && !is_link($index) ? json_decode((string) file_get_contents($index), true, 4) : null;
        if (
            !is_array($entry) || !is_string($entry['build'] ?? null) || !is_string($entry['theme'] ?? null)
            || !is_string($entry['name'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $entry['build']) !== 1
            || preg_match(ThemeChain::ID_PATTERN, $entry['theme']) !== 1 || !ThemeFiles::isBinary($entry['name'])
            || pathinfo($entry['name'], PATHINFO_EXTENSION) !== $match[2]
        ) {
            return null;
        }
        $path = $this->directory() . '/build-' . $entry['build'] . '/themes/' . $entry['theme'] . '/' . $entry['name'];
        if (!is_file($path) || is_link($path) || hash_file('sha256', $path) !== $match[1]) {
            return null;
        }

        return ['type' => self::TYPES[$match[2]], 'body' => (string) file_get_contents($path)];
    }

    /**
     * One theme translation file (theme API 1.1): a flat JSON object of at most 256 strings whose keys all start
     * with `theme.<id>.`, so a theme can never replace a core or extension message.
     *
     * @return array<string, string>
     */
    private static function messages(string $id, ?string $json): array
    {
        $data = $json === null || strlen($json) > 65536 ? null : json_decode($json, true, 4);
        if (!is_array($data) || ($data !== [] && array_is_list($data)) || count($data) > 256) {
            throw new TemplateException('theme_translation_invalid');
        }
        foreach ($data as $key => $text) {
            if (
                !is_string($key) || !str_starts_with($key, 'theme.' . $id . '.') || strlen($key) > 120
                || !is_string($text) || strlen($text) > 2000
            ) {
                throw new TemplateException('theme_translation_invalid');
            }
        }

        return $data;
    }

    public function draft(int $owner): ?array
    {
        return $owner < 1 ? null : $this->read('draft-' . $owner . '.json');
    }

    public function get(string $hash): array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            throw new TemplateException('theme_build_invalid');
        }
        $path = $this->directory() . '/build-' . $hash;
        ThemeCatalog::contained($this->directory(), $path . '/build.json');
        if (is_link($path) || is_link($path . '/build.json') || filesize($path . '/build.json') > 4194304) {
            throw new TemplateException('theme_build_invalid');
        }
        $data = json_decode((string) file_get_contents($path . '/build.json'), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !hash_equals($hash, ThemeFiles::fingerprint($data))) {
            throw new TemplateException('theme_build_invalid');
        }
        return $data + ['hash' => $hash, 'directory' => $path];
    }

    public function active(): ?array
    {
        try {
            $hash = $this->pointer();
            if ($hash === null) {
                return null;
            }
            $data = $this->get($hash);
            return $this->compatible($data) ? $data : $this->refresh($data);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * After a core update the published build belongs to the old release (2026-11-27, RC1 final run: a themed
     * forum came back with the default theme after every update). The same theme with the same colours is
     * built and published again for the new release, once: when the theme no longer fits the new core (it
     * overrides a template that changed) or another request is already building, the default theme is used and
     * the administrator sees the warnings in Admin > Themes as before.
     *
     * @param array<string, mixed> $old
     */
    private function refresh(array $old): ?array
    {
        $fingerprint = hash('sha256', ($old['hash'] ?? '') . '|'
            . (ReleaseId::fromFile($this->root . '/config/release.php') ?? 'dev') . '|'
            . ThemeFiles::fingerprint(ThemeFiles::core($this->root . '/views')));
        $marker = $this->directory() . '/refresh-failed-' . substr($fingerprint, 0, 32);
        if (!is_string($old['theme'] ?? null) || !is_int($old['owner'] ?? null) || file_exists($marker)) {
            return null;
        }
        $lock = @fopen($this->directory() . '/refresh.lock', 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        try {
            if ($this->pointer() !== ($old['hash'] ?? null)) {
                $current = $this->pointer() === null ? null : $this->get((string) $this->pointer());

                return $current !== null && $this->compatible($current) ? $current : null;
            }
            $tokens = is_array($old['tokens'] ?? null) ? $old['tokens'] : [];
            $draft = $this->build($old['theme'], $tokens, $old['owner']);
            if ($draft['warnings'] !== 0) {
                @touch($marker);

                return null;
            }
            $this->publish($old['owner'], $draft['build']);

            return $this->get($draft['build']);
        } catch (Throwable) {
            @touch($marker);

            return null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function compatible(array $build): bool
    {
        return array_key_exists('release', $build)
            && $build['release'] === ReleaseId::fromFile($this->root . '/config/release.php')
            && hash_equals($build['core_hash'], ThemeFiles::fingerprint(ThemeFiles::core($this->root . '/views')));
    }

    public function publish(int $owner, string $expected): void
    {
        $lockFile = $this->directory() . '/publish.lock';
        if (is_link($lockFile)) {
            throw new TemplateException('theme_path_invalid');
        }
        $lock = fopen($lockFile, 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new TemplateException('theme_publish_busy');
        }
        try {
            $draft = $this->draft($owner);
            if ($draft === null || !hash_equals($draft['build'], $expected) || $draft['base'] !== $this->pointer()) {
                throw new TemplateException('theme_draft_stale');
            }
            $build = $this->get($expected);
            if ($build['owner'] !== $owner || $build['warnings'] !== [] || !$this->compatible($build)) {
                throw new TemplateException('theme_publish_incompatible');
            }
            $this->atomic('active.json', ['build' => $expected, 'previous' => $this->pointer()]);
            $this->remember($build);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function hasPrevious(): bool
    {
        try {
            $previous = $this->read('active.json')['previous'] ?? null;
            return is_string($previous) && $this->compatible($this->get($previous));
        } catch (Throwable) {
            return false;
        }
    }

    public function rollback(string $expected): void
    {
        $lockFile = $this->directory() . '/publish.lock';
        if (is_link($lockFile)) {
            throw new TemplateException('theme_path_invalid');
        }
        $lock = fopen($lockFile, 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new TemplateException('theme_publish_busy');
        }
        try {
            $pointer = $this->read('active.json');
            $previous = $pointer['previous'] ?? null;
            if ($this->pointer() !== $expected || !is_string($previous)) {
                throw new TemplateException('theme_draft_stale');
            }
            if (!$this->compatible($this->get($previous))) {
                throw new TemplateException('theme_publish_incompatible');
            }
            $this->atomic('active.json', ['build' => $previous, 'previous' => $expected]);
            $this->remember($this->get($previous));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Last published build of each theme (beta.18 roadmap 28): members may choose among these when the site allows
     * it. A theme appears once an administrator has published it at least once.
     *
     * @return array<string, string> Theme ID => build hash.
     */
    public function memberThemes(): array
    {
        try {
            $index = $this->read('members.json') ?? [];
        } catch (Throwable) {
            return [];
        }

        return array_filter($index, static fn(mixed $hash, mixed $theme): bool => is_string($theme)
            && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash) === 1, ARRAY_FILTER_USE_BOTH);
    }

    /** The member-chosen theme's last published build, or null (then the site's build is used). */
    public function memberBuild(string $theme): ?array
    {
        $hash = $this->memberThemes()[$theme] ?? null;

        try {
            $build = $hash === null ? null : $this->get($hash);
        } catch (Throwable) {
            return null;
        }

        return $build !== null && $this->compatible($build) ? $build : null;
    }

    /** @param array<string, mixed> $build */
    private function remember(array $build): void
    {
        if (!is_string($build['theme'] ?? null) || !is_string($build['hash'] ?? null)) {
            return;
        }

        try {
            $index = $this->memberThemes();
            $index[$build['theme']] = $build['hash'];
            $this->atomic('members.json', $index);
        } catch (Throwable) {
            // The member choice list is a convenience; publishing already succeeded.
        }
    }

    public function pointer(): ?string
    {
        $data = $this->read('active.json');
        $hash = $data['build'] ?? null;
        if ($hash !== null && (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1)) {
            throw new TemplateException('theme_build_invalid');
        }
        return $hash;
    }

    private function read(string $name): ?array
    {
        $file = $this->directory() . '/' . $name;
        if (!is_file($file)) {
            return null;
        }
        if (is_link($file) || filesize($file) > 65536) {
            throw new TemplateException('theme_build_invalid');
        }
        $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        return is_array($data) ? $data : throw new TemplateException('theme_build_invalid');
    }

    private function atomic(string $name, array $data): void
    {
        $path = $this->directory() . '/' . $name;
        if (is_link($path)) {
            throw new TemplateException('theme_path_invalid');
        }
        $temporary = $path . '.' . bin2hex(random_bytes(12));
        self::file($temporary, json_encode($data, JSON_THROW_ON_ERROR));
        if (!rename($temporary, $path)) {
            throw new TemplateException('theme_activation_failed');
        }
    }

    private static function file(string $path, string $body): void
    {
        $directory = dirname($path);
        if (
            (!is_dir($directory) && !mkdir($directory, 0700, true)) || is_link($path)
            || file_put_contents($path, $body, LOCK_EX) !== strlen($body)
        ) {
            throw new TemplateException('theme_build_failed');
        }
        chmod($path, 0600);
    }
}
