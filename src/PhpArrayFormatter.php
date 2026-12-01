<?php

declare(strict_types=1);

namespace EugeneErg\PhpArrayFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\FormatterInterface;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\Exceptions\PhpArrayFormatException;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Parser;
use PhpParser\ParserFactory;

use function is_int;

/**
 * PHP array translation files, as Laravel keeps them in lang/en/*.php:
 *
 *     <?php
 *
 *     return [
 *         'welcome' => 'Hello, :name!',
 *         'cart' => ['items' => 'apple|apples'],
 *     ];
 *
 * The file is parsed, never executed: a translation file can come from anyone, and
 * including it would run its code. Only "return [...]" of string literals, nested
 * arrays and string or integer keys is accepted (and concatenation of literals);
 * anything else — a function call, a constant, a variable in a string — is refused.
 *
 * The messages are ICU by default; give LaravelSyntax for Laravel's own ":name" and "a|b".
 */
final readonly class PhpArrayFormatter implements FormatterInterface
{
    private Parser $php;

    /**
     * @param MessageSyntaxInterface $syntax how the messages are written
     * @param bool $strictTypes write declare(strict_types=1); Laravel's own files have none
     */
    public function __construct(
        private MessageSyntaxInterface $syntax = new IcuSyntax(),
        private bool $strictTypes = false,
    ) {
        $this->php = (new ParserFactory())->createForNewestSupportedVersion();
    }

    private static function text(Node $value, string $name): string
    {
        return match (true) {
            $value instanceof String_ => $value->value,
            $value instanceof Concat => self::text($value->left, $name) . self::text($value->right, $name),
            default => throw self::refused($value, "\"{$name}\": a message is a string literal"),
        };
    }

    private static function quote(string $text): string
    {
        return "'" . strtr($text, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    private static function refused(Node $node, string $why): PhpArrayFormatException
    {
        return new PhpArrayFormatException("{$why} (line {$node->getStartLine()}).");
    }

    public function languages(): FileLanguages
    {
        return FileLanguages::One;
    }

    public function parse(string $content, string $locale): TranslationFile
    {
        try {
            $statements = $this->php->parse($content) ?? [];
        } catch (Error $error) {
            throw new PhpArrayFormatException('Invalid PHP: ' . $error->getMessage(), previous: $error);
        }

        $return = null;

        foreach ($statements as $statement) {
            if ($statement instanceof Nop || ($statement instanceof Declare_ && $statement->stmts === null)) {
                continue;
            }

            if (!$statement instanceof Return_ || $return !== null) {
                throw self::refused($statement, 'a translation file only returns an array');
            }

            $return = $statement;
        }

        if (!$return?->expr instanceof Array_) {
            throw new PhpArrayFormatException('A translation file returns an array: return [...];');
        }

        return TranslationFile::single($locale, $this->container($return->expr, '', $locale));
    }

    public function format(TranslationFile $file): string
    {
        return "<?php\n\n"
            . ($this->strictTypes ? "declare(strict_types=1);\n\n" : '')
            . 'return ' . $this->export($file->first(), '', $file->firstLocale()) . ";\n";
    }

    private function container(Array_ $array, string $path, string $locale): FilePathContainer
    {
        $children = [];
        $next = 0;

        foreach ($array->items as $item) {
            if ($item->byRef || $item->unpack) {
                throw self::refused($item, "\"{$path}\": only plain items");
            }

            $key = match (true) {
                $item->key === null => $next,
                $item->key instanceof String_ => $item->key->value,
                $item->key instanceof Int_ => $item->key->value,
                default => throw self::refused($item->key, "\"{$path}\": a key is a string or an integer"),
            };

            if (is_int($key) || preg_match('/^(0|-?[1-9]\\d*)$/', $key) === 1) {
                $next = max($next, (int) $key + 1); // PHP turns "5" into 5 and continues after it
            }

            $name = $path . $key;
            $children[$key] = $item->value instanceof Array_
                ? $this->container($item->value, $name . '.', $locale)
                : $this->message(self::text($item->value, $name), $name, $locale);
        }

        return new FilePathContainer($children);
    }

    private function message(string $text, string $name, string $locale): Message
    {
        try {
            return new Message($this->syntax->toIcu($text, $locale));
        } catch (TranslatorExceptionInterface $exception) {
            throw new PhpArrayFormatException("\"{$name}\": {$exception->getMessage()}", previous: $exception);
        }
    }

    private function export(FilePathContainer $container, string $indent, string $locale): string
    {
        if ($container->children === []) {
            return '[]';
        }

        $list = array_is_list($container->children);
        $inner = $indent . '    ';
        $lines = '';

        foreach ($container->children as $key => $child) {
            $value = $child instanceof FilePathContainer
                ? $this->export($child, $inner, $locale)
                : self::quote($this->syntax->fromIcu($child->types, $locale));
            $lines .= $inner . ($list ? '' : (is_int($key) ? $key : self::quote($key)) . ' => ') . $value . ",\n";
        }

        return "[\n" . $lines . $indent . ']';
    }
}
