<?php

declare(strict_types=1);

namespace App\Domain\Security;

use App\Domain\Settings\SettingsService;
use App\Domain\Shared\BusinessRuleViolation;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * "Testing mode" (Platform → Settings): stops the extra sign-in checks while the system is being tested: 2FA, the
 * first sign-in, new networks and devices, the IP list, "only inside the mill", and the compulsory e-mail and mobile.
 * Passwords, lockouts, rights and the separation of the mills always stay.
 *
 * It exists only on a test computer (APP_ENV local, testing or staging). With APP_ENV=production it cannot be switched
 * on, and a value left in a copied database does nothing. It ends by itself after HOURS.
 *
 * One instance per request (scoped), so the setting is read once.
 */
final class TestingMode
{
    public const HOURS = 8;

    private const ENVIRONMENTS = ['local', 'testing', 'staging'];

    private bool $read = false;

    private ?CarbonImmutable $until = null;

    public function __construct(private readonly SettingsService $settings) {}

    public static function available(): bool
    {
        return app()->environment(self::ENVIRONMENTS);
    }

    /** The extra sign-in checks are stopped now. */
    public static function active(): bool
    {
        return self::available() && app(self::class)->until() !== null;
    }

    /** When it ends; null when it is off. */
    public function until(): ?CarbonImmutable
    {
        if (! self::available()) {
            return null;
        }
        if (! $this->read) {
            $value = (string) $this->settings->get(SettingsService::TESTING_MODE_UNTIL);
            try {
                $this->until = $value === '' ? null : CarbonImmutable::parse($value);
            } catch (Throwable) {
                $this->until = null;
            }
            $this->read = true;
        }

        // Never longer than HOURS, whatever is stored.
        return $this->until !== null && $this->until->isFuture() && $this->until->lessThanOrEqualTo(now()->addHours(self::HOURS)) ? $this->until : null;
    }

    /** Only the platform admin (or the server's command) may switch it; SettingsService checks and the audit log keeps it. */
    public function switch(bool $on): void
    {
        if ($on && ! self::available()) {
            throw new BusinessRuleViolation('Testing mode cannot be used on the live system.');
        }
        $this->settings->put(SettingsService::TESTING_MODE_UNTIL, $on ? now()->addHours(self::HOURS)->toIso8601ZuluString() : '');
        $this->read = false;
    }
}
