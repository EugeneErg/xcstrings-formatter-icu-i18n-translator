<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog;

use function is_array;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * JSON as Xcode writes a String Catalog: two-space indent, " : " between a key and its value,
 * "{\n\n}" for an empty object, slashes and Unicode unescaped. Keys are sorted, as Xcode sorts them,
 * except the strings, which keep the order of the file they came from.
 *
 * @internal
 */
final class JsonWriter
{
    /**
     * @param array<array-key, mixed> $object
     */
    public static function encode(array $object): string
    {
        return self::value($object, '', true) . "\n";
    }

    private static function value(mixed $value, string $indent, bool $sort): string
    {
        if (!is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        }

        if ($value === []) {
            return "{\n\n" . $indent . '}';
        }

        if ($sort) {
            ksort($value, SORT_STRING);
        }
        $inner = $indent . '  ';
        $members = [];

        foreach ($value as $key => $member) {
            $members[] = $inner . self::value($key, $inner, true) . ' : ' . self::value($member, $inner, $indent !== '' || $key !== 'strings');
        }

        return "{\n" . implode(",\n", $members) . "\n" . $indent . '}';
    }
}
