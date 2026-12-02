<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\XcstringsFormatter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_array;

use const JSON_THROW_ON_ERROR;

/**
 * Writing into the catalog as it is: what the translator does not store stays.
 *
 * @internal
 */
final class FormatOverTest extends TestCase
{
    /**
     * @param array<string, mixed> $localizations
     */
    private static function catalog(array $localizations): string
    {
        return (string) json_encode(['sourceLanguage' => 'en', 'strings' => ['Hello' => ['localizations' => $localizations]], 'version' => '1.0']);
    }

    private static function file(string $russian, bool|null $machine = null): TranslationFile
    {
        return new TranslationFile('en', [
            'en' => new FilePathContainer(['Hello' => new Message((new Parser())->parse('Hello'))]),
            'ru' => new FilePathContainer(['Hello' => new Message((new Parser())->parse($russian), machine: $machine)]),
        ]);
    }

    private static function message(TranslationFile $file, string $locale): Message
    {
        $message = $file->trees[$locale]->children['Hello'] ?? null;
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    private static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<mixed>|mixed
     */
    private static function dig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    #[Test]
    public function everythingTheTranslatorDoesNotStoreStays(): void
    {
        $base = (string) file_get_contents(__DIR__ . '/fixtures/Localizable.xcstrings');
        $memory = new InMemoryTranslator(['xcstrings' => new XcstringsFormatter()], ['Search' => 'Suchen', 'Search with ⌘F' => 'Mit ⌘F suchen']);
        $memory->translator->addFile('xcstrings', 'Localizable', $base, 'en');

        $catalog = self::decode($memory->translator->updateFile('xcstrings', 'Localizable', $base, 'de'));
        $before = self::decode($base);

        $this->assertSame(array_keys((array) self::dig($before, 'strings')), array_keys((array) self::dig($catalog, 'strings')), 'no string lost, none moved');
        $this->assertSame(['shouldTranslate' => false], self::dig($catalog, 'strings', 'Brand'));
        $this->assertSame('Two plurals in one sentence', self::dig($catalog, 'strings', 'files_in_folders', 'comment'));
        $this->assertSame('manual', self::dig($catalog, 'strings', 'search', 'extractionState'));
        $this->assertSame(['state' => 'new', 'value' => ''], self::dig($catalog, 'strings', 'search', 'localizations', 'ru', 'stringUnit'), 'Russian was not asked for');
        $this->assertSame('Suchen', self::dig($catalog, 'strings', 'search', 'localizations', 'de', 'variations', 'device', 'other', 'stringUnit', 'value'));
        // the substitution names of the file stay as they were: the source text did not change
        $this->assertSame(self::dig($before, 'strings', 'files_in_folders', 'localizations', 'en'), self::dig($catalog, 'strings', 'files_in_folders', 'localizations', 'en'));
    }

    #[Test]
    public function aLocalizationThatSaysTheSameKeepsItsState(): void
    {
        $base = self::catalog(['ru' => ['stringUnit' => ['state' => 'needs_review', 'value' => 'Привет']]]);

        $catalog = self::decode((new XcstringsFormatter())->formatOver(self::file('Привет'), $base));

        $this->assertSame('needs_review', self::dig($catalog, 'strings', 'Hello', 'localizations', 'ru', 'stringUnit', 'state'));
    }

    #[Test]
    public function aChangedTextIsWritten(): void
    {
        $base = self::catalog(['ru' => ['stringUnit' => ['state' => 'needs_review', 'value' => 'Здрасьте']]]);

        $catalog = self::decode((new XcstringsFormatter())->formatOver(self::file('Привет'), $base));

        $this->assertSame(['state' => 'translated', 'value' => 'Привет'], self::dig($catalog, 'strings', 'Hello', 'localizations', 'ru', 'stringUnit'));
    }

    #[Test]
    public function anUnreadableLocalizationIsReplaced(): void
    {
        $base = self::catalog(['ru' => ['variations' => ['width' => []]]]);

        $catalog = self::decode((new XcstringsFormatter())->formatOver(self::file('Привет'), $base));

        $this->assertSame(['stringUnit' => ['state' => 'translated', 'value' => 'Привет']], self::dig($catalog, 'strings', 'Hello', 'localizations', 'ru'));
    }

    #[Test]
    public function stringsNoLongerInTheSourceGoAndNewOnesComeLast(): void
    {
        $base = (string) json_encode(['sourceLanguage' => 'en', 'strings' => ['Old' => ['comment' => 'gone'], 'Hello' => ['comment' => 'kept']], 'version' => '1.1']);
        $file = new TranslationFile('en', ['en' => new FilePathContainer(['New' => new Message((new Parser())->parse('New')), 'Hello' => new Message((new Parser())->parse('Hello'))])]);

        $catalog = self::decode((new XcstringsFormatter())->formatOver($file, $base));

        $this->assertSame(['Hello' => ['comment' => 'kept'], 'New' => []], self::dig($catalog, 'strings'));
        $this->assertSame('1.1', self::dig($catalog, 'version'), 'the version of the file stays');
    }

    #[Test]
    public function aCommentStaysAndAStringWithoutOneGetsTheNote(): void
    {
        $base = (string) json_encode(['sourceLanguage' => 'en', 'strings' => ['Hello' => ['comment' => 'kept']], 'version' => '1.1']);
        $file = new TranslationFile('en', ['en' => new FilePathContainer([
            'Hello' => new Message((new Parser())->parse('Hello'), note: 'stored'),
            'New' => new Message((new Parser())->parse('New'), note: 'A button'),
        ])]);

        $catalog = self::decode((new XcstringsFormatter())->formatOver($file, $base));

        $this->assertSame(['Hello' => ['comment' => 'kept'], 'New' => ['comment' => 'A button']], self::dig($catalog, 'strings'));
    }

    #[Test]
    public function withoutLanguagesTheOnesOfTheCatalogAreUpdated(): void
    {
        $base = self::catalog(['ru' => ['stringUnit' => ['state' => 'new', 'value' => '']]]);
        $memory = new InMemoryTranslator(['xcstrings' => new XcstringsFormatter()], ['Hello' => 'Привет']);
        $memory->translator->addFile('xcstrings', 'app', $base, 'en');

        $catalog = self::decode($memory->translator->updateFile('xcstrings', 'app', $base));

        $this->assertSame(['state' => 'needs_review', 'value' => 'Привет'], self::dig($catalog, 'strings', 'Hello', 'localizations', 'ru', 'stringUnit'), 'a provider\'s');
    }

    #[Test]
    public function theReviewMarkFollowsWhoMadeTheTranslation(): void
    {
        $base = self::catalog(['ru' => ['stringUnit' => ['state' => 'needs_review', 'value' => 'Привет']]]);
        $approved = self::decode((new XcstringsFormatter())->formatOver(self::file('Привет', false), $base));
        $marked = self::decode((new XcstringsFormatter())->formatOver(self::file('Привет', true), self::catalog(['ru' => ['stringUnit' => ['state' => 'translated', 'value' => 'Привет']]])));

        $this->assertSame('translated', self::dig($approved, 'strings', 'Hello', 'localizations', 'ru', 'stringUnit', 'state'));
        $this->assertSame('needs_review', self::dig($marked, 'strings', 'Hello', 'localizations', 'ru', 'stringUnit', 'state'));
    }

    #[Test]
    public function needsReviewIsReadAsAMachineTranslation(): void
    {
        $file = (new XcstringsFormatter())->parse(self::catalog(['ru' => ['variations' => ['plural' => [
            'one' => ['stringUnit' => ['state' => 'translated', 'value' => '%lld один']],
            'other' => ['stringUnit' => ['state' => 'needs_review', 'value' => '%lld много']],
        ]]], 'de' => ['stringUnit' => ['state' => 'translated', 'value' => 'Hallo']]]), 'en');

        $this->assertTrue(self::message($file, 'ru')->machine, 'a form waits for review');
        $this->assertFalse(self::message($file, 'de')->machine);
        $this->assertNull(self::message($file, 'en')->machine, 'the source');
    }
}
