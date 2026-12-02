<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog;

use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Exceptions\XcstringsException;

use function count;
use function is_array;
use function is_int;
use function is_string;

/**
 * One localization of a string as ICU source.
 *
 * - "stringUnit" is a format string ("%@", "%lld");
 * - "variations.plural" is {argN, plural, …} over the one argument of the forms, "zero" being
 *   "=0" in a language without a CLDR zero category (see ZeroRule);
 * - "variations.device" is {device, select, iphone {…} other {…}};
 * - "%#@name@" with its "substitutions" entry is {argN, plural, …} in place, "%arg" being argN.
 *
 * @internal
 */
final readonly class LocalizationReader
{
    public const DEVICE = 'device';

    public function __construct(private ApplePrintf $printf = new ApplePrintf(), private Parser $icu = new Parser())
    {
    }

    /**
     * Whether a text of the localization waits for review (state "needs_review", as Xcode marks
     * a translation to check): the mark of a machine translation.
     *
     * @param array<mixed> $node
     */
    public static function needsReview(array $node): bool
    {
        foreach ($node as $key => $value) {
            if ($key === 'stringUnit' && is_array($value) && ($value['state'] ?? null) === 'needs_review') {
                return true;
            }

            if (is_array($value) && self::needsReview($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, string> $forms category => ICU source
     */
    private static function pluralSource(string $variable, array $forms): string
    {
        if (!isset($forms['other'])) {
            throw XcstringsException::invalid('plural variations without "other"');
        }
        $options = [];

        foreach ($forms as $category => $form) {
            $options[] = $category . ' {' . $form . '}';
        }

        return '{' . $variable . ', plural, ' . implode(' ', $options) . '}';
    }

    /**
     * @return array<mixed>
     */
    private static function object(mixed $value, string $what): array
    {
        if (!is_array($value)) {
            throw XcstringsException::invalid('"' . $what . '" is not an object');
        }

        return $value;
    }

    /**
     * @param array<mixed> $localization
     *
     * @return string|null null when a text of it is not translated yet (state "new" or empty)
     */
    public function read(array $localization, bool $source, string $locale): string|null
    {
        $substitutions = self::object($localization['substitutions'] ?? [], 'substitutions');

        return $this->node($localization, $substitutions, $source, $locale);
    }

    /**
     * @param array<mixed> $node
     * @param array<mixed> $substitutions
     */
    private function node(array $node, array $substitutions, bool $source, string $locale): string|null
    {
        $variations = self::object($node['variations'] ?? [], 'variations');

        if (isset($variations[self::DEVICE])) {
            return $this->select(self::object($variations[self::DEVICE], 'device'), $substitutions, $source, $locale);
        }

        if (isset($variations['plural'])) {
            return $this->plural(self::object($variations['plural'], 'plural'), $source, $locale);
        }

        if ($variations !== []) {
            throw XcstringsException::invalid('unknown variations "' . implode('", "', array_keys($variations)) . '"');
        }
        $value = $this->unit($node, $source);

        return $value === null ? null : $this->format($value, $substitutions, $source, $locale);
    }

    /**
     * @param array<mixed> $devices
     * @param array<mixed> $substitutions
     */
    private function select(array $devices, array $substitutions, bool $source, string $locale): string|null
    {
        if (!isset($devices['other'])) {
            throw XcstringsException::invalid('device variations without "other"');
        }
        $options = [];

        foreach ($devices as $device => $node) {
            $option = $this->node(self::object($node, (string) $device), $substitutions, $source, $locale);

            if ($option === null) {
                return null;
            }
            $options[] = $device . ' {' . $option . '}';
        }

        return '{' . self::DEVICE . ', select, ' . implode(' ', $options) . '}';
    }

    /**
     * Plural variations of a string: they count its one argument.
     *
     * @param array<mixed> $forms
     */
    private function plural(array $forms, bool $source, string $locale): string|null
    {
        $sources = [];
        $variables = [];

        foreach ($forms as $category => $node) {
            $value = $this->unit(self::object($node, (string) $category), $source);

            if ($value === null) {
                return null;
            }
            $sources[ZeroRule::toIcu((string) $category, $locale)] = $form = $this->printf->toIcu($value);
            $variables = [...$variables, ...$this->icu->parse($form)->getAllVariables()];
        }
        $variables = array_values(array_unique($variables));

        if (count($variables) !== 1) {
            throw XcstringsException::invalid('plural variations need exactly one argument, use substitutions for more');
        }

        return self::pluralSource($variables[0], $sources);
    }

    /**
     * @param array<mixed> $substitutions
     */
    private function format(string $value, array $substitutions, bool $source, string $locale): string|null
    {
        $sources = [];

        foreach ($this->printf->substitutionArguments($value) as $name => $position) {
            $substitution = self::object($substitutions[$name] ?? throw XcstringsException::invalid('"%#@' . $name . '@" has no substitution'), $name);
            $argument = $substitution['argNum'] ?? $position;
            $specifier = $substitution['formatSpecifier'] ?? 'lld';

            if (!is_int($argument) || $argument < 1 || !is_string($specifier)) {
                throw XcstringsException::invalid('substitution "' . $name . '" has an invalid argNum or formatSpecifier');
            }
            $forms = [];

            foreach (self::object(self::object($substitution['variations'] ?? [], 'variations')['plural'] ?? null, 'plural') as $category => $node) {
                $form = $this->unit(self::object($node, (string) $category), $source);

                if ($form === null) {
                    return null;
                }
                $forms[ZeroRule::toIcu((string) $category, $locale)] = $this->printf->formToIcu($form, $argument, $specifier);
            }
            $sources[$name] = self::pluralSource($this->printf->argumentName($argument, $specifier), $forms);
        }

        return $this->printf->toIcu($value, $sources);
    }

    /**
     * @param array<mixed> $node
     */
    private function unit(array $node, bool $source): string|null
    {
        $unit = self::object($node['stringUnit'] ?? null, 'stringUnit');
        $value = $unit['value'] ?? null;

        if (!is_string($value)) {
            throw XcstringsException::invalid('a stringUnit without a value');
        }

        if (!$source && ($value === '' || ($unit['state'] ?? null) === 'new')) {
            return null;
        }

        return $value;
    }
}
