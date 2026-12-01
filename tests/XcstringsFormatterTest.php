<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Exceptions\XcstringsException;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\XcstringsFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_array;

use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class XcstringsFormatterTest extends TestCase
{
    private const INTEGER = '::precision-integer ,_';

    /**
     * @return array<array-key, string>
     */
    private static function plain(FilePathContainer $tree): array
    {
        return array_map(static fn (Message $child): string => (string) $child->types, array_filter($tree->children, static fn (FilePathContainer|Message $child): bool => $child instanceof Message));
    }

    private static function dig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    #[Test]
    public function languages(): void
    {
        $this->assertSame(FileLanguages::All, (new XcstringsFormatter())->languages());
    }

    #[Test]
    public function aCatalogIsReadAsIcu(): void
    {
        $file = (new XcstringsFormatter())->parse($this->fixture('Localizable.xcstrings'), 'de');
        $number = static fn (string $name): string => '{' . $name . ', number, ' . self::INTEGER . '}';

        $this->assertSame('en', $file->sourceLocale);
        $this->assertSame([
            '%@ and %lld more' => '{arg1} and ' . $number('arg2') . ' more',
            '%lld items' => '{arg1, plural, one {' . $number('arg1') . ' item} other {' . $number('arg1') . ' items}}',
            '100% sure' => '100% sure',
            'files_in_folders' => '{arg1, plural, one {' . $number('arg1') . ' file} other {' . $number('arg1') . ' files}} in '
                . '{arg2_d, plural, one {' . $number('arg2_d') . ' folder} other {' . $number('arg2_d') . ' folders}}',
            'search' => '{device, select, mac {Search with ⌘F} other {Search}}',
        ], self::plain($file->trees['en']));
        // "Brand" is not to be translated, the Russian "search" is not translated yet
        $this->assertSame(['%@ and %lld more', '%lld items'], array_keys($file->trees['ru']->children));
    }

    #[Test]
    public function theCommentOfAStringIsTheNoteOfItsMessages(): void
    {
        $json = (string) json_encode(['sourceLanguage' => 'en', 'strings' => [
            'Save' => ['comment' => 'A button', 'localizations' => ['ru' => ['stringUnit' => ['state' => 'translated', 'value' => 'Сохранить']]]],
            'Open' => ['comment' => ''],
        ]]);
        $file = (new XcstringsFormatter())->parse($json, 'en');

        foreach (['en', 'ru'] as $locale) {
            $save = $file->trees[$locale]->children['Save'] ?? null;
            $this->assertInstanceOf(Message::class, $save);
            $this->assertSame('A button', $save->note);
        }

        $open = $file->trees['en']->children['Open'] ?? null;
        $this->assertInstanceOf(Message::class, $open);
        $this->assertNull($open->note);
    }

    #[Test]
    public function aCatalogIsWrittenAsXcodeWritesIt(): void
    {
        $formatter = new XcstringsFormatter();

        $this->assertSame(
            $this->fixture('Localizable.expected.xcstrings'),
            $formatter->format($formatter->parse($this->fixture('Localizable.xcstrings'), 'en')),
        );
    }

    #[Test]
    #[DataProvider('provideFormatsComeBackAsTheyWereCases')]
    public function formatsComeBackAsTheyWere(string $format): void
    {
        $this->assertSame($format, $this->roundTrip(['stringUnit' => ['state' => 'translated', 'value' => $format]], 'en'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFormatsComeBackAsTheyWereCases(): iterable
    {
        yield 'Xcode defaults' => ['%@ has %lld items for %lf'];

        yield 'other conversions keep their type' => ['%s and %u, %lu, %d, %i, %qd, %zd'];

        yield 'positions' => ['%2$@ owes %1$@'];

        yield 'one argument twice' => ['%1$@ and %1$@ again'];

        yield 'precision and grouping' => ["%.2f%% done, %'lld"];

        yield 'a percent sign in text' => ['100% sure'];

        yield 'a percent sign that is not a format' => ['50% off %@'];

        yield 'ICU syntax characters' => ["It's {%@} #1"];

        yield 'a trailing percent sign' => ['Discount 50%'];
    }

    #[Test]
    public function substitutionsWithoutArgNumTakeTheirPlace(): void
    {
        $localization = [
            'stringUnit' => ['state' => 'translated', 'value' => '%@ has %#@count@'],
            'substitutions' => ['count' => [
                'formatSpecifier' => 'ld',
                'variations' => ['plural' => [
                    'one' => ['stringUnit' => ['state' => 'translated', 'value' => '%arg file']],
                    'other' => ['stringUnit' => ['state' => 'translated', 'value' => '%arg files']],
                ]],
            ]],
        ];

        $this->assertSame(
            '{arg1} has {arg2_ld, plural, one {{arg2_ld, number, ' . self::INTEGER . '} file} other {{arg2_ld, number, ' . self::INTEGER . '} files}}',
            $this->icu($localization, 'en'),
        );
    }

    #[Test]
    #[DataProvider('provideAppleZeroFormCases')]
    public function appleZeroForm(string $locale, string $icu, string $apple): void
    {
        $this->assertNotSame('', $icu);
        $localization = ['variations' => ['plural' => [
            'zero' => ['stringUnit' => ['state' => 'translated', 'value' => 'none']],
            'one' => ['stringUnit' => ['state' => 'translated', 'value' => '%lld file']],
            'other' => ['stringUnit' => ['state' => 'translated', 'value' => '%lld files']],
        ]]];

        $this->assertStringStartsWith($icu, $this->icu($localization, $locale));
        $this->assertSame(
            ['variations' => ['plural' => [
                'one' => ['stringUnit' => ['state' => 'translated', 'value' => '%lld file']],
                'other' => ['stringUnit' => ['state' => 'translated', 'value' => '%lld files']],
                $apple => ['stringUnit' => ['state' => 'translated', 'value' => 'none']],
            ]]],
            $this->localization($this->icu($localization, $locale), $locale),
        );
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideAppleZeroFormCases(): iterable
    {
        yield 'English: zero is exactly 0' => ['en', '{arg1, plural, =0 {none} one {', 'zero'];

        yield 'Latvian has a zero category' => ['lv', '{arg1, plural, zero {none} one {', 'zero'];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('provideIcuOfTranslatorsIsWrittenAsAppleCases')]
    public function icuOfTranslatorsIsWrittenAsApple(string $icu, array $expected): void
    {
        $this->assertSame($expected, $this->localization($icu, 'en'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideIcuOfTranslatorsIsWrittenAsAppleCases(): iterable
    {
        $unit = static fn (string $value): array => ['stringUnit' => ['state' => 'translated', 'value' => $value]];

        yield 'a plural with #' => [
            '{arg1, plural, one {# file} other {# files}}',
            ['variations' => ['plural' => ['one' => $unit('%lld file'), 'other' => $unit('%lld files')]]],
        ];

        yield 'a plural in text' => [
            'You have {arg1, plural, one {# file} other {# files}} in {arg2}',
            [...$unit('You have %#@arg1@ in %@'), 'substitutions' => ['arg1' => [
                'argNum' => 1,
                'formatSpecifier' => 'lld',
                'variations' => ['plural' => ['one' => $unit('%arg file'), 'other' => $unit('%arg files')]],
            ]]],
        ];

        yield 'a plural with another argument in its forms' => [
            '{arg1, plural, one {# file of {arg2}} other {# files of {arg2}}}',
            [...$unit('%#@arg1@'), 'substitutions' => ['arg1' => [
                'argNum' => 1,
                'formatSpecifier' => 'lld',
                'variations' => ['plural' => ['one' => $unit('%arg file of %2$@'), 'other' => $unit('%arg files of %2$@')]],
            ]]],
        ];

        yield 'devices, the counted argument stays a number' => [
            '{device, select, iphone {{arg1, plural, one {# x} other {# xs}}} other {{arg1} y}}',
            ['variations' => ['device' => [
                'iphone' => ['variations' => ['plural' => ['one' => $unit('%lld x'), 'other' => $unit('%lld xs')]]],
                'other' => $unit('%lld y'),
            ]]],
        ];

        yield 'substitutions of each device' => [
            '{device, select, mac {In {arg1, plural, one {# file} other {# files}}} other {{arg1, plural, one {# f} other {# fs}}!}}',
            [
                'substitutions' => [
                    'arg1_mac' => ['argNum' => 1, 'formatSpecifier' => 'lld', 'variations' => ['plural' => ['one' => $unit('%arg file'), 'other' => $unit('%arg files')]]],
                    'arg1_other' => ['argNum' => 1, 'formatSpecifier' => 'lld', 'variations' => ['plural' => ['one' => $unit('%arg f'), 'other' => $unit('%arg fs')]]],
                ],
                'variations' => ['device' => ['mac' => $unit('In %#@arg1_mac@'), 'other' => $unit('%#@arg1_other@!')]],
            ],
        ];
    }

    #[Test]
    #[DataProvider('provideIcuWithoutAppleFormIsRefusedCases')]
    public function icuWithoutAppleFormIsRefused(string $icu, string $message): void
    {
        $this->expectException(XcstringsException::class);
        $this->expectExceptionMessage($message);

        (new XcstringsFormatter())->format(new TranslationFile('en', ['en' => new FilePathContainer(['key' => new Message((new Parser())->parse($icu))])]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideIcuWithoutAppleFormIsRefusedCases(): iterable
    {
        yield 'a named placeholder' => ['Hi {name}', 'arguments are named arg1'];

        yield 'a select' => ['{arg1, select, a {b} other {c}}', 'no form for {arg1, select'];

        yield 'exact numbers' => ['{arg1, plural, =5 {five} other {#}}', 'exact numbers'];

        yield 'an offset' => ['{arg1, plural, offset:1 other {#}}', 'an offset'];

        yield 'a date' => ['{arg1, date}', 'no form'];

        yield 'a nested plural' => ['{arg1, plural, other {{arg2, plural, other {#}}}}', 'no form'];

        yield 'space padding' => ['{arg1, number, ::precision-integer integer-width/*00 sign-always scale/2}', 'no form'];
    }

    #[Test]
    public function groupsAreRefused(): void
    {
        $this->expectException(XcstringsException::class);
        $this->expectExceptionMessage('flat keys');

        (new XcstringsFormatter())->format(new TranslationFile('en', ['en' => new FilePathContainer(['group' => new FilePathContainer()])]));
    }

    #[Test]
    #[DataProvider('provideInvalidCatalogsAreRefusedCases')]
    public function invalidCatalogsAreRefused(string $json, string $message): void
    {
        $this->expectException(XcstringsException::class);
        $this->expectExceptionMessage($message);

        (new XcstringsFormatter())->parse($json, 'en');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidCatalogsAreRefusedCases(): iterable
    {
        $string = static fn (mixed $localization): string => (string) json_encode(['sourceLanguage' => 'en', 'strings' => ['key' => ['localizations' => ['en' => $localization]]]]);
        $unit = static fn (string $value): array => ['stringUnit' => ['state' => 'translated', 'value' => $value]];

        yield 'not JSON' => ['{', 'invalid JSON'];

        yield 'no strings' => ['{"version": "1.0"}', 'no "strings"'];

        yield 'a string that is not an object' => ['{"strings": {"a": 1}}', '"a" is not an object'];

        yield 'localizations that are not an object' => ['{"strings": {"a": {"localizations": 1}}}', '"localizations" is not an object'];

        yield 'a localization that is not an object' => [$string(1), 'the "en" localization is not an object'];

        yield 'no value' => [$string(['stringUnit' => ['state' => 'new']]), 'without a value'];

        yield 'unknown variations' => [$string(['variations' => ['width' => []]]), 'unknown variations "width"'];

        yield 'devices without other' => [$string(['variations' => ['device' => ['mac' => $unit('a')]]]), 'without "other"'];

        yield 'plural without other' => [$string(['variations' => ['plural' => ['one' => $unit('%lld')]]]), 'without "other"'];

        yield 'plural over two arguments' => [$string(['variations' => ['plural' => ['other' => $unit('%lld of %lld')]]]), 'exactly one argument'];

        yield 'a missing substitution' => [$string($unit('%#@n@')), '"%#@n@" has no substitution'];

        yield 'an invalid format specifier' => [$string([...$unit('%#@n@'), 'substitutions' => ['n' => ['formatSpecifier' => 'BIRDS', 'variations' => ['plural' => ['other' => $unit('%arg')]]]]]), '"BIRDS" is not a format specifier'];

        yield 'an invalid argNum' => [$string([...$unit('%#@n@'), 'substitutions' => ['n' => ['argNum' => 0, 'variations' => ['plural' => ['other' => $unit('%arg')]]]]]), 'invalid argNum'];

        yield 'a format ICU cannot print' => [$string($unit('%x')), 'Not a valid String Catalog'];

        yield 'variations that are not an object' => [$string(['variations' => 1]), '"variations" is not an object'];

        yield 'a format specifier without an argument' => [$string([...$unit('%#@n@'), 'substitutions' => ['n' => ['formatSpecifier' => '%', 'variations' => ['plural' => ['other' => $unit('%arg')]]]]]), '"%" is not a format specifier'];

        yield 'an unknown plural form' => [$string(['variations' => ['plural' => ['some' => $unit('%lld'), 'other' => $unit('%lld')]]]), '"key"'];
    }

    /**
     * @param array<string, mixed> $localization
     */
    #[Test]
    #[DataProvider('provideATranslationWithAnUntranslatedPartIsNotTakenCases')]
    public function aTranslationWithAnUntranslatedPartIsNotTaken(array $localization): void
    {
        $json = (string) json_encode(['sourceLanguage' => 'en', 'strings' => ['%lld' => ['localizations' => ['ru' => $localization]]]]);

        $file = (new XcstringsFormatter())->parse($json, 'en');

        $this->assertSame(['ru'], $file->targetLocales(), 'Russian is a language of the catalog');
        $this->assertSame([], $file->trees['ru']->children, 'with nothing translated');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideATranslationWithAnUntranslatedPartIsNotTakenCases(): iterable
    {
        $new = ['stringUnit' => ['state' => 'new', 'value' => '%lld']];
        $done = ['stringUnit' => ['state' => 'translated', 'value' => '%lld']];

        yield 'a device' => [['variations' => ['device' => ['mac' => $done, 'other' => $new]]]];

        yield 'a plural form' => [['variations' => ['plural' => ['one' => $done, 'other' => $new]]]];

        yield 'a substitution form' => [[
            'stringUnit' => ['state' => 'translated', 'value' => '%#@n@'],
            'substitutions' => ['n' => ['variations' => ['plural' => ['one' => $done, 'other' => $new]]]],
        ]];
    }

    #[Test]
    public function theGivenLocaleIsTheSourceWhenTheCatalogNamesNone(): void
    {
        $file = (new XcstringsFormatter(version: '1.1'))->parse('{"strings": {"Hello": {}}}', 'fr');

        $this->assertSame('fr', $file->sourceLocale);
        $this->assertStringContainsString('"version" : "1.1"', (new XcstringsFormatter(version: '1.1'))->format($file));
    }

    #[Test]
    public function theTranslatorReadsEveryLanguageAndWritesTheOnesAskedFor(): void
    {
        $memory = new InMemoryTranslator(['xcstrings' => new XcstringsFormatter()], ['Search' => 'Suchen', 'Search with ⌘F' => 'Mit ⌘F suchen', '100% sure' => '100 % sicher']);
        $memory->translator->addFile('xcstrings', 'Localizable', $this->fixture('Localizable.xcstrings'), 'en');

        $catalog = json_decode($memory->translator->getFile('xcstrings', 'Localizable', 'de', 'ru'), true, 512, JSON_THROW_ON_ERROR);
        $unit = ['stringUnit', 'value'];

        $this->assertSame(['de', 'en', 'ru'], array_keys((array) self::dig($catalog, 'strings', 'search', 'localizations')));
        $this->assertSame('Mit ⌘F suchen', self::dig($catalog, 'strings', 'search', 'localizations', 'de', 'variations', 'device', 'mac', ...$unit));
        $this->assertSame('%@ и ещё %lld', self::dig($catalog, 'strings', '%@ and %lld more', 'localizations', 'ru', ...$unit));
        $this->assertSame('100 % sicher', self::dig($catalog, 'strings', '100% sure', 'localizations', 'de', ...$unit));
    }

    /**
     * @param array<string, mixed> $localization
     */
    private function roundTrip(array $localization, string $locale): string
    {
        $value = self::dig($this->localization($this->icu($localization, $locale), $locale), 'stringUnit', 'value');
        $this->assertIsString($value);

        return $value;
    }

    /**
     * @param array<string, mixed> $localization
     */
    private function icu(array $localization, string $locale): string
    {
        $json = (string) json_encode(['sourceLanguage' => $locale, 'strings' => ['key' => ['localizations' => [$locale => $localization]]]]);
        $message = (new XcstringsFormatter())->parse($json, $locale)->trees[$locale]->children['key'] ?? null;
        $this->assertInstanceOf(Message::class, $message);

        return (string) $message->types;
    }

    /**
     * @return array<mixed>
     */
    private function localization(string $icu, string $locale): array
    {
        $json = (new XcstringsFormatter())->format(new TranslationFile($locale, [$locale => new FilePathContainer(['key' => new Message((new Parser())->parse($icu))])]));
        $localization = self::dig(json_decode($json, true, 512, JSON_THROW_ON_ERROR), 'strings', 'key', 'localizations', $locale);
        $this->assertIsArray($localization);

        return $localization;
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/' . $name);
    }
}
