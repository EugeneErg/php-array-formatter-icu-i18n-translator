<?php

declare(strict_types=1);

namespace EugeneErg\PhpArrayFormatterIcuI18nTranslator\Exceptions;

use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use RuntimeException;

/**
 * Not a translation file: invalid PHP, or anything beyond "return [...]" with literals.
 */
final class PhpArrayFormatException extends RuntimeException implements TranslatorExceptionInterface
{
}
