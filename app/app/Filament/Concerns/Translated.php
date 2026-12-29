<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Support\Locales;
use App\Support\TenantFeatureFlags;

/** @internal One name in the chosen language (English when not translated yet). */
final class Translated
{
    /** A menu group: "Gate" alone where the SaaS owner hid the weight scale. */
    public static function group(string $group): string
    {
        return self::text($group === 'Gate & weighbridge' && TenantFeatureFlags::hidesWeightScale() ? 'Gate' : $group);
    }

    public static function text(string $text): string
    {
        return Locales::word($text);
    }
}
