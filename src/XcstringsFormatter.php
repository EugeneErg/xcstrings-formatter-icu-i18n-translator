<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\MergingFormatterInterface;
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
final readonly class XcstringsFormatter implements MergingFormatterInterface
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

    /**
     * @return array{0: array<mixed>, 1: array<mixed>} the catalog and its strings
     */
    private static function decode(string $content): array
    {
        try {
            $catalog = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw XcstringsException::invalid('invalid JSON', $exception);
        }

        if (!is_array($catalog) || !is_array($catalog['strings'] ?? null)) {
            throw XcstringsException::invalid('no "strings"');
        }

        return [$catalog, $catalog['strings']];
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
        [$catalog, $strings] = self::decode($content);
        $source = is_string($catalog['sourceLanguage'] ?? null) ? $catalog['sourceLanguage'] : $locale;
        $trees = [$source => []];

        foreach ($strings as $key => $string) {
            $key = (string) $key;

            if (!is_array($string)) {
                throw XcstringsException::invalid('"' . $key . '" is not an object');
            }

            if (($string['shouldTranslate'] ?? true) === false) {
                continue;
            }

            $comment = is_string($string['comment'] ?? null) && $string['comment'] !== '' ? $string['comment'] : null;

            try {
                foreach ($this->messages($key, $string, $source) as $language => [$message, $machine]) {
                    // a language whose texts are not translated yet is still a language of the catalog
                    $trees[$language] ??= [];

                    if ($message !== null) {
                        $trees[$language][$key] = new Message($message, note: $comment, machine: $machine);
                    }
                }
            } catch (XcstringsException $exception) {
                throw XcstringsException::inString($key, $exception);
            }
        }

        return new TranslationFile($source, array_map(static fn (array $tree): FilePathContainer => new FilePathContainer($tree), $trees));
    }

    public function format(TranslationFile $file): string
    {
        $strings = [];

        foreach ($this->sourceMessages($file) as $key => $message) {
            $localizations = array_map(static fn (array $written): array => $written[1], $this->localizations($key, $message->types, $file));
            $strings[$key] = array_filter(
                ['comment' => $message->note, 'localizations' => $localizations === [] ? null : $localizations],
                static fn (array|string|null $value): bool => $value !== null,
            );
        }

        return JsonWriter::encode([
            'sourceLanguage' => self::language($file->sourceLocale),
            'strings' => $strings,
            'version' => $this->version,
        ]);
    }

    /**
     * The catalog as it is, with the texts of $file: a localization whose text has not changed
     * stays as it is (its state included), other languages, comments, extraction states and
     * strings not to translate stay, strings no longer in the source are removed. A string
     * without a comment gets the note of its message.
     */
    public function formatOver(TranslationFile $file, string $base): string
    {
        [$catalog, $current] = self::decode($base);
        $messages = $this->sourceMessages($file);
        $strings = [];

        foreach ([...$current, ...array_diff_key($messages, $current)] as $key => $string) {
            $key = (string) $key;
            $string = is_array($string) ? $string : [];

            if (($string['shouldTranslate'] ?? true) === false) {
                $strings[$key] = $string;
            } elseif (isset($messages[$key])) {
                $note = $messages[$key]->note;
                $string = isset($string['comment']) || $note === null ? $string : ['comment' => $note, ...$string];
                $strings[$key] = $this->merge($string, $this->localizations($key, $messages[$key]->types, $file));
            }
        }

        $catalog['strings'] = $strings;

        return JsonWriter::encode($catalog);
    }

    /**
     * @return array<string, Message>
     */
    private function sourceMessages(TranslationFile $file): array
    {
        $messages = [];

        foreach (($file->source() ?? new FilePathContainer())->children as $key => $message) {
            if (!$message instanceof Message) {
                throw XcstringsException::noAppleForm('the group "' . $key . '": a catalog has flat keys');
            }

            $messages[(string) $key] = $message;
        }

        return $messages;
    }

    /**
     * @param array<mixed> $string the string in the catalog
     * @param array<string, array{Types, array<string, mixed>, bool|null}> $written language => the message and its localization
     *
     * @return array<mixed>
     */
    private function merge(array $string, array $written): array
    {
        $localizations = is_array($string['localizations'] ?? null) ? $string['localizations'] : [];

        foreach ($written as $language => [$message, $localization, $machine]) {
            $current = $localizations[$language] ?? null;

            // a text the catalog already says stays, unless its review mark has to change
            if (
                !is_array($current)
                || !$this->says($current, $message, $language)
                || ($machine !== null && LocalizationReader::needsReview($current) !== $machine)
            ) {
                $localizations[$language] = $localization;
            }
        }

        unset($string['localizations']);

        return $localizations === [] ? $string : [...$string, 'localizations' => $localizations];
    }

    /**
     * Whether a localization of the catalog already says the message.
     *
     * @param array<mixed> $localization
     */
    private function says(array $localization, Types $message, string $language): bool
    {
        try {
            $current = $this->reader->read($localization, true, $language);

            return $current !== null && (string) $this->parseIcu($current) === (string) $message;
        } catch (XcstringsException) {
            return false; // a localization it cannot read is replaced
        }
    }

    /**
     * @param array<mixed> $string
     *
     * @return array<string, array{Types|null, bool|null}> language => the message (null when not translated
     *                                                     yet) and whether it waits for review (null for the source)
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

            $messages[(string) $language] = [
                $icu === null ? null : $this->parseIcu($icu),
                $language === $source ? null : LocalizationReader::needsReview($localization),
            ];
        }

        return $messages;
    }

    /**
     * The localizations of a string, sorted by language: none for the source of a string
     * extracted from code, whose source text is its key.
     *
     * @return array<string, array{Types, array<string, mixed>, bool|null}> language => the message and its localization
     */
    private function localizations(string $key, Types $message, TranslationFile $file): array
    {
        try {
            $localizations = [];
            $source = $this->writer->write($message, 'translated', $file->sourceLocale);

            if ($source !== ['stringUnit' => ['state' => 'translated', 'value' => $key]]) {
                $localizations[self::language($file->sourceLocale)] = [$message, $source, null];
            }

            foreach ($file->translations() as $locale => $tree) {
                $translation = $tree->children[$key] ?? null;

                if ($translation instanceof Message) {
                    $state = $translation->machine === true ? 'needs_review' : 'translated';
                    $localizations[self::language($locale)] = [$translation->types, $this->writer->write($translation->types, $state, $locale), $translation->machine];
                }
            }
        } catch (XcstringsException $exception) {
            throw XcstringsException::inString($key, $exception);
        }

        ksort($localizations, SORT_STRING);

        return $localizations;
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
