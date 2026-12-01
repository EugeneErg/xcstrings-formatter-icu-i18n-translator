<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog;

use MessageFormatter;

/**
 * Apple's "zero" plural form: in a language whose CLDR rules have a "zero" category
 * (Arabic, Latvian, Welsh…) it is that category; in any other language Foundation uses it
 * for exactly 0, which in ICU is "=0".
 *
 * @internal
 */
final class ZeroRule
{
    /**
     * @var array<string, bool>
     */
    private static array $languages = [];

    public static function hasZeroCategory(string $locale): bool
    {
        if (!isset(self::$languages[$locale])) {
            $formatter = MessageFormatter::create(str_replace('-', '_', $locale), '{n, plural, zero {z} other {o}}');
            $zero = false;

            foreach ([0, 1, 10, 11, 20, 100] as $number) {
                $zero = $zero || $formatter->format(['n' => $number]) === 'z';
            }
            self::$languages[$locale] = $zero;
        }

        return self::$languages[$locale];
    }

    /**
     * The ICU key of an Apple plural form.
     */
    public static function toIcu(string $category, string $locale): string
    {
        return $category === 'zero' && !self::hasZeroCategory($locale) ? '=0' : $category;
    }
}
