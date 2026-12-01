<?php

declare(strict_types=1);

namespace EugeneErg\XcstringsFormatterIcuI18nTranslator\Exceptions;

use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use RuntimeException;
use Throwable;

/**
 * Not a String Catalog, or a message a String Catalog cannot hold.
 */
final class XcstringsException extends RuntimeException implements TranslatorExceptionInterface
{
    public static function invalid(string $why, Throwable|null $previous = null): self
    {
        return new self('Not a valid String Catalog: ' . $why . '.', 0, $previous);
    }

    public static function noAppleForm(string $what, Throwable|null $previous = null): self
    {
        return new self('A String Catalog has no form for ' . $what . '.', 0, $previous);
    }

    public static function inString(string $key, self $exception): self
    {
        return new self('"' . $key . '": ' . $exception->getMessage(), 0, $exception);
    }
}
