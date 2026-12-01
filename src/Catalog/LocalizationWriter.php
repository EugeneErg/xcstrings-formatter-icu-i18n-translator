<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog;

use EugeneErg\ICUMessageFormatParser\DataTransferObjects\AbstractSelect;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Plural;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Select;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Exceptions\XcstringsException;

use function count;

/**
 * An ICU message as one localization of a string, the reverse of LocalizationReader:
 * a whole-message plural becomes plural variations, a plural inside text a "%#@argN@"
 * substitution, {device, select, …} device variations.
 *
 * @internal
 */
final readonly class LocalizationWriter
{
    public function __construct(private ApplePrintf $printf = new ApplePrintf())
    {
    }

    /**
     * The variables plurals count, anywhere in the message.
     *
     * @return list<string>
     */
    private static function counted(Types $message): array
    {
        $numbers = [];

        foreach ($message->types as $type) {
            if ($type instanceof Plural) {
                $numbers[] = $type->value;
            }

            if ($type instanceof AbstractSelect) {
                foreach ($type->getOptions() as $option) {
                    $numbers = [...$numbers, ...self::counted($option)];
                }
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * A plural whose forms show its number with another argument's format still needs a substitution:
     * plural variations count the only argument of the string.
     */
    private static function hasSubstitution(Plural $plural): bool
    {
        return array_values(array_diff($plural->getAllVariables(), [$plural->value])) !== [];
    }

    /**
     * @return array{stringUnit: array{state: string, value: string}}
     */
    private static function unit(string $value, string $state): array
    {
        return ['stringUnit' => ['state' => $state, 'value' => $value]];
    }

    /**
     * @return array<string, mixed>
     */
    public function write(Types $message, string $state, string $locale): array
    {
        $substitutions = [];
        $localization = $this->node($message, $state, $substitutions, '', self::counted($message), $locale);

        if ($substitutions !== []) {
            $localization['substitutions'] = $substitutions;
        }

        return $localization;
    }

    /**
     * @param array<string, mixed> $substitutions filled with the substitutions the node uses
     * @param list<string> $numbers the variables plurals count
     *
     * @return array<string, mixed>
     */
    private function node(Types $message, string $state, array &$substitutions, string $device, array $numbers, string $locale): array
    {
        $only = count($message->types) === 1 ? $message->types[0] : null;

        if ($only instanceof Select && $only->value === LocalizationReader::DEVICE) {
            $devices = [];

            foreach ($only->getOptions() as $name => $option) {
                $devices[(string) $name] = $this->node($option, $state, $substitutions, '_' . $name, $numbers, $locale);
            }

            return ['variations' => [LocalizationReader::DEVICE => $devices]];
        }

        if ($only instanceof Plural && !self::hasSubstitution($only)) {
            return ['variations' => ['plural' => $this->forms($only, $state, false, $numbers, $locale)]];
        }
        $markers = [];

        foreach ($message->types as $position => $type) {
            if ($type instanceof Plural) {
                [$argument, $conversion] = $this->printf->argument($type->value);
                $name = 'arg' . $argument . $device;
                $markers[(int) $position] = $argument . ':' . $name;
                $substitutions[$name] = [
                    'argNum' => $argument,
                    'formatSpecifier' => $conversion ?? 'lld',
                    'variations' => ['plural' => $this->forms($type, $state, true, $numbers, $locale)],
                ];
            } elseif ($type instanceof AbstractSelect) {
                throw XcstringsException::noAppleForm((string) new Types([$type]));
            }
        }

        return self::unit($this->printf->fromIcu($message, null, $markers, $numbers), $state);
    }

    /**
     * @param bool $substitution its number is "%arg" in a substitution, the argument's own specifier in plural variations
     * @param list<string> $numbers
     *
     * @return array<string, mixed>
     */
    private function forms(Plural $plural, string $state, bool $substitution, array $numbers, string $locale): array
    {
        $zero = ZeroRule::hasZeroCategory($locale);

        if ($plural->offset !== 0 || array_keys($plural->numbers) !== ($plural->numbers === [] || $zero ? [] : [0])) {
            throw XcstringsException::noAppleForm('exact numbers other than =0, or an offset, in a plural (' . $plural . ')');
        }
        $forms = [];

        foreach ($plural->getOptions() as $category => $option) {
            $forms[$category === '=0' ? 'zero' : (string) $category] = self::unit($this->printf->fromIcu($option, $substitution ? $plural->value : null, [], $numbers), $state);
        }

        return $forms;
    }
}
