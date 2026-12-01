<?php

declare(strict_types=1);

namespace EugeneErg\PhpArrayFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\FormatterInterface;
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
 *         'welcome' => 'Hello, {name}!',
 *         'cart' => ['items' => '{count, plural, one {# item} other {# items}}'],
 *     ];
 *
 * The file is parsed, never executed: a translation file can come from anyone, and
 * including it would run its code. Only "return [...]" of string literals, nested
 * arrays and string or integer keys is accepted (and concatenation of literals);
 * anything else — a function call, a constant, a variable in a string — is refused.
 */
final readonly class PhpArrayFormatter implements FormatterInterface
{
    private Parser $php;

    /**
     * @param bool $strictTypes write declare(strict_types=1); Laravel's own files have none
     */
    public function __construct(private bool $strictTypes = false)
    {
        $this->php = (new ParserFactory())->createForNewestSupportedVersion();
    }

    private static function container(Array_ $array, string $path): FilePathContainer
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
                ? self::container($item->value, $name . '.')
                : self::text($item->value, $name);
        }

        return new FilePathContainer($children);
    }

    private static function text(Node $value, string $name): string
    {
        return match (true) {
            $value instanceof String_ => $value->value,
            $value instanceof Concat => self::text($value->left, $name) . self::text($value->right, $name),
            default => throw self::refused($value, "\"{$name}\": a message is a string literal"),
        };
    }

    private static function export(FilePathContainer $container, string $indent): string
    {
        if ($container->children === []) {
            return '[]';
        }

        $list = array_is_list($container->children);
        $inner = $indent . '    ';
        $lines = '';

        foreach ($container->children as $key => $child) {
            $value = $child instanceof FilePathContainer ? self::export($child, $inner) : self::quote((string) $child);
            $lines .= $inner . ($list ? '' : (is_int($key) ? $key : self::quote($key)) . ' => ') . $value . ",\n";
        }

        return "[\n" . $lines . $indent . ']';
    }

    private static function quote(string $text): string
    {
        return "'" . strtr($text, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    private static function refused(Node $node, string $why): PhpArrayFormatException
    {
        return new PhpArrayFormatException("{$why} (line {$node->getStartLine()}).");
    }

    public function parse(string $content): FilePathContainer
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

        return self::container($return->expr, '');
    }

    public function format(FilePathContainer $file): string
    {
        return "<?php\n\n"
            . ($this->strictTypes ? "declare(strict_types=1);\n\n" : '')
            . 'return ' . self::export($file, '') . ";\n";
    }
}
