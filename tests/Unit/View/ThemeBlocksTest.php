<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use Nolviko\Core\View\ThemeBlocks;
use Nolviko\Core\View\ThemeCompatibility;
use Nolviko\Core\View\ThemeManifest;
use PHPUnit\Framework\TestCase;

/** Theme API 1.1 (2026-12-06): stable named blocks in core templates; adding them never changes output or baselines. */
final class ThemeBlocksTest extends TestCase
{
    /** sha256 of each template before theme API 1.1 (the baselines Lumen and Kolaj 1.0.4 record). */
    private const BEFORE = [
        'layouts/page.twig' => '55a10585143f2dd040f7a675f09d8a59850024aa100da32a32dce3dcfdacc87b',
        'forums/index.twig' => '929a88a21e36d4b01c1d98e8a511c52f3a5b4b17d351b9ffdd7e2dc02cee56a8',
        'forums/discussions.twig' => 'fdfbc55ca5dbdffd5de689e1a516146ea70ece81d3827a40546321a51b287b74',
        'forums/show.twig' => 'b9aa01845f3468e148bf5de1a1f20173645df7a36c04e584774ddbfafdccdeec',
        'threads/show.twig' => 'fda9db813c2f275d7ca40cabd5de411b68939e11377984b273bd560afedacef1',
        'components/post.twig' => '93edcf5ccb6b6283fa1522ac7d2038a61edb9996c1fee8b0b0d4e0375bfa1fa5',
    ];

    public function testEveryContractBlockExistsInItsTemplate(): void
    {
        foreach (ThemeBlocks::NAMES as $template => $names) {
            $source = $this->template($template);
            foreach ($names as $name) {
                self::assertMatchesRegularExpression('/\{% block ' . $name . ' %\}/', $source, $template . ':' . $name);
            }
        }
    }

    public function testDefaultOutputUnchanged(): void
    {
        foreach (self::BEFORE as $template => $hash) {
            self::assertSame($hash, hash('sha256', ThemeBlocks::strip($this->template($template))), $template);
        }
    }

    public function testLumenAndKolajBaselinesStayCompatible(): void
    {
        $manifest = ThemeManifest::parse('{"id":"lumen","parent":"default","upstream":{"forums/index.twig":"'
            . self::BEFORE['forums/index.twig'] . '"}}', 'lumen');
        $rows = ThemeCompatibility::report($manifest, ['views/forums/index.twig' => 'override'], [
            'forums/index.twig' => $this->template('forums/index.twig')]);

        self::assertSame('compatible', $rows[0]['status']);
    }

    public function testRealChangeIsStillReported(): void
    {
        $manifest = ThemeManifest::parse('{"id":"lumen","parent":"default","upstream":{"forums/index.twig":"'
            . self::BEFORE['forums/index.twig'] . '"}}', 'lumen');
        $rows = ThemeCompatibility::report($manifest, ['views/forums/index.twig' => 'override'], [
            'forums/index.twig' => $this->template('forums/index.twig') . 'changed']);

        self::assertSame('changed', $rows[0]['status']);
    }

    private function template(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/views/' . $name);
    }
}
