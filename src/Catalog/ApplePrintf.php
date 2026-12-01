<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator\Catalog;

use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Contracts\ICUTypeInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Number;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Pattern;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Text;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Variable;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\PrintfFormatParser\Dialect;
use EugeneErg\PrintfFormatParser\Exceptions\PrintfExceptionInterface;
use EugeneErg\PrintfFormatParser\Icu\IcuConverter;
use EugeneErg\PrintfFormatParser\PrintfParser;
use EugeneErg\PrintfFormatParser\Specifier;
use EugeneErg\XcstringsFormatterIcuI18nTranslator\Exceptions\XcstringsException;

use function count;
use function in_array;
use function is_string;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * Apple format strings ("%@", "%lld", "%1$#@files@") and ICU.
 *
 * The printf argument N is the ICU variable "argN". The ICU form of a number does not say
 * whether it was "%d", "%ld" or "%lld", and passing an Int where "%d" expects an Int32 prints
 * garbage, so a specifier other than the ones Xcode writes ("%@", "%lld", "%lf") keeps its
 * conversion in the name: "%d" is {arg1_d, number, …}, "%s" is {arg1_s}. Translators never see
 * the names: placeholders are protected.
 *
 * A string without arguments is text: "100% sure" stays "100% sure". So is a string with a
 * percent sign that cannot be a format ("50% off %@": "% o"), as Xcode would not format it.
 *
 * @internal
 */
final readonly class ApplePrintf
{
    private const MARKER = '/%(?:([1-9]\\d*)\\$)?#@([A-Za-z0-9_]+)@/';

    private const NAME = '/\\Aarg([1-9]\\d*)(?:_([a-zA-Z]+))?\\z/';

    private PrintfParser $printf;

    private IcuConverter $converter;

    public function __construct(private Parser $icu = new Parser())
    {
        $this->printf = new PrintfParser(Dialect::ObjC);
        $this->converter = new IcuConverter(Dialect::ObjC, $icu);
    }

    /**
     * The variable name of an argument and its specifier.
     */
    public static function name(int $position, Specifier $specifier): string
    {
        $conversion = $specifier->length . $specifier->conversion;

        return in_array($conversion, ['@', 'lld', 'lf'], true) ? 'arg' . $position : 'arg' . $position . '_' . $conversion;
    }

    private static function specifier(string $specifier, bool $natural): string
    {
        return $natural ? (string) preg_replace('/\\A%\\d+\\$/', '%', $specifier) : $specifier;
    }

    /**
     * @param string $marker "argument:name"
     */
    private static function marker(string $marker, bool $natural): string
    {
        [$argument, $name] = explode(':', $marker, 2);

        return $natural ? '%#@' . $name . '@' : '%' . $argument . '$#@' . $name . '@';
    }

    /**
     * The argument of each "%#@name@" substitution: its own index, or its place among the arguments.
     *
     * @return array<string, int>
     */
    public function substitutionArguments(string $format): array
    {
        $arguments = [];

        foreach ($this->slots($format) ?? [] as $slot) {
            if (is_string($slot['marker'])) {
                $arguments[$slot['marker']] = $slot['position'];
            }
        }

        return $arguments;
    }

    /**
     * ICU source of a format; each "%#@name@" becomes the ICU source given for it.
     *
     * @param array<string, string> $substitutions name => ICU source
     */
    public function toIcu(string $format, array $substitutions = []): string
    {
        $slots = $this->slots($format);

        if ($slots === null) {
            return $this->icu->quote($format);
        }
        $source = '';

        foreach ($slots as $slot) {
            if (is_string($slot['marker'])) {
                $source .= $substitutions[$slot['marker']] ?? throw XcstringsException::invalid('"%#@' . $slot['marker'] . '@" has no substitution');
            } else {
                $source .= $this->segmentToIcu($slot['text'], $slot['specifiers']);
            }
        }

        return $source;
    }

    /**
     * A plural form of a substitution: "%arg" is the substituted argument.
     */
    public function formToIcu(string $form, int $argument, string $formatSpecifier): string
    {
        $this->argumentName($argument, $formatSpecifier); // checks the specifier

        return $this->toIcu(str_replace('%arg', '%' . $argument . '$' . $formatSpecifier, $form));
    }

    /**
     * Apple format of ICU text and placeholders. In a plural form of $plural, its number is "%arg".
     *
     * @param array<int, string> $markers position in $types => "%#@name@" substitution written there, by its argument
     * @param list<string> $numbers variables a plural counts: a bare {argN} of them is a number, not "%@"
     */
    public function fromIcu(Types $types, string|null $plural = null, array $markers = [], array $numbers = []): string
    {
        $tokens = [];

        foreach ($types->types as $position => $type) {
            $tokens[] = isset($markers[$position]) ? ['marker' => $markers[$position]] : $this->token($type, $plural, $numbers);
        }
        $isFormat = array_filter($tokens, static fn (array $token): bool => !isset($token['text'])) !== [];
        $order = [];

        foreach ($tokens as $token) {
            if (isset($token['argument'])) {
                $order[] = $token['argument'];
            } elseif (isset($token['marker'])) {
                $order[] = (int) explode(':', $token['marker'], 2)[0];
            }
        }
        $natural = $order === range(1, max(1, count($order))) || $order === [];
        $format = '';

        foreach ($tokens as $token) {
            $format .= match (true) {
                isset($token['text']) => $isFormat ? str_replace('%', '%%', $token['text']) : $token['text'],
                isset($token['marker']) => self::marker($token['marker'], $natural),
                isset($token['specifier']) => self::specifier($token['specifier'], $natural),
                default => '%arg',
            };
        }

        return $format;
    }

    /**
     * The printf argument an ICU variable stands for, and the conversion it keeps in its name.
     *
     * @return array{int<1, max>, string|null}
     */
    public function argument(string $name): array
    {
        if (preg_match(self::NAME, $name, $match) !== 1) {
            throw XcstringsException::noAppleForm('the placeholder {' . $name . '}: arguments are named arg1, arg2…');
        }

        return [max(1, (int) $match[1]), ($match[2] ?? '') === '' ? null : $match[2]];
    }

    /**
     * The variable name of argument $position written with $formatSpecifier ("lld", "@").
     */
    public function argumentName(int $position, string $formatSpecifier): string
    {
        try {
            $parts = $this->printf->parse('%' . $formatSpecifier);
        } catch (PrintfExceptionInterface $exception) {
            throw XcstringsException::invalid('"' . $formatSpecifier . '" is not a format specifier', $exception);
        }

        if (count($parts) !== 1 || !$parts[0] instanceof Specifier || !$parts[0]->takesArgument()) {
            throw XcstringsException::invalid('"' . $formatSpecifier . '" is not a format specifier');
        }

        return self::name($position, $parts[0]);
    }

    /**
     * The format split at its substitutions, with every argument numbered; null for text.
     *
     * @return list<array{marker: string|null, position: int, text: string, specifiers: list<Specifier>}>|null
     */
    private function slots(string $format): array|null
    {
        $pieces = preg_split(self::MARKER, $format, -1, PREG_SPLIT_DELIM_CAPTURE);
        $pieces = $pieces === false ? [$format] : $pieces;
        $next = 1;
        $slots = [];
        $arguments = 0;

        for ($index = 0; $index < count($pieces); $index += 3) {
            try {
                $parts = $this->printf->parse($pieces[$index]);
            } catch (PrintfExceptionInterface) {
                return null;
            }
            $text = [];
            $specifiers = [];

            foreach ($parts as $part) {
                if ($part instanceof Specifier && $part->takesArgument()) {
                    if (str_contains($part->flags, ' ')) {
                        return null; // "100% sure": a percent sign, not a format
                    }
                    $position = max(1, $part->index ?? $next);
                    $next = $position + 1;
                    $part = new Specifier($part->conversion, $position, $part->flags, $part->width, $part->precision, $part->length);
                    $specifiers[] = $part;
                    ++$arguments;
                }
                $text[] = $part;
            }
            $slots[] = ['marker' => null, 'position' => 0, 'text' => $this->printf->build($text), 'specifiers' => $specifiers];

            if (isset($pieces[$index + 2])) {
                $position = max(1, $pieces[$index + 1] === '' ? $next : (int) $pieces[$index + 1]);
                $next = $position + 1;
                $slots[] = ['marker' => $pieces[$index + 2], 'position' => $position, 'text' => '', 'specifiers' => []];
                ++$arguments;
            }
        }

        return $arguments === 0 ? null : $slots;
    }

    /**
     * @param list<Specifier> $specifiers in the order they appear
     */
    private function segmentToIcu(string $format, array $specifiers): string
    {
        if ($format === '') {
            return '';
        }

        try {
            $types = $this->icu->parse($this->converter->toIcu($format));
        } catch (PrintfExceptionInterface $exception) {
            throw XcstringsException::invalid($exception->getMessage(), $exception);
        }
        $names = array_map(static fn (Specifier $specifier): string => self::name((int) $specifier->index, $specifier), $specifiers);

        return (string) $types->map(static function (ICUTypeInterface $type) use (&$names): ICUTypeInterface {
            if ($type instanceof Variable) {
                return new Variable((string) array_shift($names));
            }

            if ($type instanceof Number) {
                return new Number((string) array_shift($names), $type->options, $type->fromExplicitSkeleton);
            }

            return $type;
        });
    }

    /**
     * @param list<string> $numbers
     *
     * @return array{text?: string, specifier?: string, argument?: int, arg?: true}
     */
    private function token(ICUTypeInterface $type, string|null $plural, array $numbers): array
    {
        if ($type instanceof Pattern || $type instanceof Text) {
            return ['text' => $type->value];
        }

        if (!$type instanceof Variable && !$type instanceof Number) {
            throw XcstringsException::noAppleForm((string) new Types([$type]));
        }

        if ($plural !== null && ($type->value === $plural || $type->value === '#')) {
            return ['arg' => true];
        }
        [$position, $conversion] = $this->argument($type->value);

        if ($type instanceof Variable && in_array($type->value, $numbers, true)) {
            $conversion ??= 'lld';

            return ['specifier' => '%' . $position . '$' . $conversion, 'argument' => $position];
        }

        try {
            $parts = $this->printf->parse($this->converter->fromIcu(new Types([$type]), [$type->value => $position]));
        } catch (PrintfExceptionInterface $exception) {
            throw XcstringsException::noAppleForm($exception->getMessage(), $exception);
        }
        $specifier = $parts[0] ?? null;

        if (!$specifier instanceof Specifier) {
            throw XcstringsException::noAppleForm((string) new Types([$type])); // @codeCoverageIgnore
        }
        $conversion ??= match ($specifier->conversion) {
            'd' => 'lld',
            'f' => 'lf',
            default => $specifier->conversion,
        };
        $written = (string) new Specifier(substr($conversion, -1), $position, $specifier->flags, $specifier->width, $specifier->precision, substr($conversion, 0, -1));

        return ['specifier' => $written, 'argument' => $position];
    }
}
