<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\FormatterInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\Exceptions\ExceptionInterface;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog\JsonWriter;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog\LocalizationReader;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog\LocalizationWriter;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Exceptions\XcstringsException;
use JsonException;

use function is_array;
use function is_string;

use const JSON_THROW_ON_ERROR;
use const SORT_STRING;

/**
 * Apple String Catalogs (.xcstrings): every language of an app in one file.
 *
 * A string's source is its source-language localization or, for strings Xcode extracted
 * from code, its key. Strings marked "shouldTranslate": false are left out. Format strings,
 * plural and device variations and substitutions become ICU and come back as Xcode writes them.
 */
final readonly class XcstringsFormatter implements FormatterInterface
{
    public function __construct(
        private string $version = '1.0',
        private LocalizationReader $reader = new LocalizationReader(),
        private LocalizationWriter $writer = new LocalizationWriter(),
        private Parser $icu = new Parser(),
    ) {
    }

    private static function language(string $locale): string
    {
        return str_replace('_', '-', $locale);
    }

    public function languages(): FileLanguages
    {
        return FileLanguages::All;
    }

    /**
     * @param string $locale the source language when the catalog does not name one
     */
    public function parse(string $content, string $locale): TranslationFile
    {
        try {
            $catalog = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw XcstringsException::invalid('invalid JSON', $exception);
        }

        if (!is_array($catalog) || !is_array($catalog['strings'] ?? null)) {
            throw XcstringsException::invalid('no "strings"');
        }
        $source = is_string($catalog['sourceLanguage'] ?? null) ? $catalog['sourceLanguage'] : $locale;
        $trees = [$source => []];

        foreach ($catalog['strings'] as $key => $string) {
            $key = (string) $key;

            if (!is_array($string)) {
                throw XcstringsException::invalid('"' . $key . '" is not an object');
            }

            if (($string['shouldTranslate'] ?? true) === false) {
                continue;
            }

            try {
                foreach ($this->messages($key, $string, $source) as $language => $message) {
                    $trees[$language][$key] = $message;
                }
            } catch (XcstringsException $exception) {
                throw XcstringsException::inString($key, $exception);
            }
        }

        return new TranslationFile($source, array_map(static fn (array $tree): FilePathContainer => new FilePathContainer($tree), $trees));
    }

    public function format(TranslationFile $file): string
    {
        $source = $file->source() ?? new FilePathContainer();
        $strings = [];

        foreach ($source->children as $key => $message) {
            $key = (string) $key;

            if (!$message instanceof Types) {
                throw XcstringsException::noAppleForm('the group "' . $key . '": a catalog has flat keys');
            }

            try {
                $strings[$key] = $this->string($key, $message, $file);
            } catch (XcstringsException $exception) {
                throw XcstringsException::inString($key, $exception);
            }
        }

        return JsonWriter::encode([
            'sourceLanguage' => self::language($file->sourceLocale),
            'strings' => $strings,
            'version' => $this->version,
        ]);
    }

    /**
     * @param array<mixed> $string
     *
     * @return array<string, Types> language => message
     */
    private function messages(string $key, array $string, string $source): array
    {
        $localizations = $string['localizations'] ?? [];

        if (!is_array($localizations)) {
            throw XcstringsException::invalid('"localizations" is not an object');
        }
        $localizations[$source] ??= ['stringUnit' => ['state' => 'translated', 'value' => $key]];
        $messages = [];

        foreach ($localizations as $language => $localization) {
            if (!is_array($localization)) {
                throw XcstringsException::invalid('the "' . $language . '" localization is not an object');
            }
            $icu = $this->reader->read($localization, $language === $source, (string) $language);

            if ($icu !== null) {
                $messages[(string) $language] = $this->parseIcu($icu);
            }
        }

        return $messages;
    }

    /**
     * @return array<string, mixed>
     */
    private function string(string $key, Types $message, TranslationFile $file): array
    {
        $localizations = [];
        $source = $this->writer->write($message, 'translated', $file->sourceLocale);

        // a string extracted from code has its source text as its key and no source localization
        if ($source !== ['stringUnit' => ['state' => 'translated', 'value' => $key]]) {
            $localizations[self::language($file->sourceLocale)] = $source;
        }

        foreach ($file->translations() as $locale => $tree) {
            $translation = $tree->children[$key] ?? null;

            if ($translation instanceof Types) {
                $localizations[self::language($locale)] = $this->writer->write($translation, 'translated', $locale);
            }
        }
        ksort($localizations, SORT_STRING);

        return $localizations === [] ? [] : ['localizations' => $localizations];
    }

    private function parseIcu(string $source): Types
    {
        try {
            return $this->icu->parse($source);
        } catch (ExceptionInterface $exception) {
            throw XcstringsException::invalid($exception->getMessage(), $exception);
        }
    }
}
