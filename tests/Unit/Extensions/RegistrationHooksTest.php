<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\Extensions;

use Nolviko\Core\Extensions\BeforeHooks;
use Nolviko\Core\Extensions\ExtensionFailure;
use Nolviko\Core\Extensions\HookDecision;
use Nolviko\Core\Extensions\RegistrationInput;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RegistrationHooksTest extends TestCase
{
    public function testBrokenAndForeignHooksNeverRefuse(): void
    {
        $hooks = new BeforeHooks();
        $hooks->addRegistration('acme/broken', static fn(): HookDecision => throw new RuntimeException('x'));
        $hooks->addRegistration('acme/foreign', static fn(): HookDecision => HookDecision::deny('other.ext.no'));
        $input = new RegistrationInput('a', 'a@example.test', '192.0.2.1');

        self::assertNull($hooks->registration($input));
        $hooks->addRegistration('acme/spam', static fn(): HookDecision => HookDecision::deny('acme.spam.refused'));
        self::assertSame('acme.spam.refused', $hooks->registration($input));
    }

    public function testOneHookPerExtension(): void
    {
        $hooks = new BeforeHooks();
        $hooks->addRegistration('acme/spam', static fn(): HookDecision => HookDecision::allow());

        $this->expectException(ExtensionFailure::class);
        $hooks->addRegistration('acme/spam', static fn(): HookDecision => HookDecision::allow());
    }
}
