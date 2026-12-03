<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\Config;

use InvalidArgumentException;
use Nolviko\Core\Config\RegistrationRules;
use Nolviko\Core\Settings\SiteSettings;
use PHPUnit\Framework\TestCase;

/**
 * 2026-11-29 (owner rule: every setting from the panel): Admin > Registration stores mode, challenge, minimum fill
 * time and network interval; a value that `config/local.php` sets (other than the default) wins and is pinned.
 */
final class RegistrationSettingsTest extends TestCase
{
    public function testEveryRegistrationSettingIsAStoredSetting(): void
    {
        foreach (RegistrationRules::SETTING_KEYS as $key) {
            self::assertArrayHasKey($key, SiteSettings::KEYS, $key);
        }
    }

    public function testDefaultRulesPinNothing(): void
    {
        self::assertSame([], (new RegistrationRules())->pinnedSettings());
    }

    public function testNonDefaultConfigValuesArePinned(): void
    {
        $rules = new RegistrationRules(RegistrationRules::CLOSED, 0, 600, RegistrationRules::CHALLENGE_WORK);

        self::assertSame([
            'registration.mode' => 'closed',
            'registration.challenge' => 'work',
            'registration.min_seconds' => '0',
            'registration.ip_interval_seconds' => '600',
        ], $rules->pinnedSettings());
    }

    public function testStoredValuesFillEverySettingLeftAtTheDefault(): void
    {
        $rules = (new RegistrationRules())->withStored([
            'registration.mode' => 'approval',
            'registration.challenge' => 'question',
            'registration.min_seconds' => '10',
            'registration.ip_interval_seconds' => '0',
        ]);

        self::assertSame(RegistrationRules::APPROVAL, $rules->mode);
        self::assertSame(RegistrationRules::CHALLENGE_QUESTION, $rules->challenge);
        self::assertSame(10, $rules->minSeconds);
        self::assertSame(0, $rules->networkSeconds, '0 switches the network limit off');
    }

    public function testConfigWinsOverStoredValues(): void
    {
        $rules = (new RegistrationRules(RegistrationRules::OPEN, 5, 300))->withStored([
            'registration.mode' => 'closed',
            'registration.min_seconds' => '20',
            'registration.ip_interval_seconds' => '0',
            'registration.challenge' => 'question',
        ]);

        self::assertSame(RegistrationRules::OPEN, $rules->mode);
        self::assertSame(5, $rules->minSeconds);
        self::assertSame(300, $rules->networkSeconds);
        self::assertSame(RegistrationRules::CHALLENGE_QUESTION, $rules->challenge, 'left at the default in config');
    }

    public function testInvalidStoredValuesAreIgnored(): void
    {
        $rules = (new RegistrationRules())->withStored([
            'registration.mode' => 'anyone',
            'registration.challenge' => 'captcha',
            'registration.min_seconds' => '61',
            'registration.ip_interval_seconds' => '-1',
        ]);

        self::assertEquals(new RegistrationRules(), $rules);
    }

    public function testTheNetworkIntervalIsValidatedOnSave(): void
    {
        self::assertSame('0', SiteSettings::normalize('registration.ip_interval_seconds', '0'));
        self::assertSame('86400', SiteSettings::normalize('registration.ip_interval_seconds', ' 86400 '));
        self::assertNull(SiteSettings::normalize('registration.ip_interval_seconds', ''), 'empty: built-in default');

        foreach (['86401', '-5', '1.5', 'often'] as $raw) {
            try {
                SiteSettings::normalize('registration.ip_interval_seconds', $raw);
                self::fail($raw);
            } catch (InvalidArgumentException $failure) {
                self::assertSame('setting_invalid:registration.ip_interval_seconds', $failure->getMessage());
            }
        }
    }
}
