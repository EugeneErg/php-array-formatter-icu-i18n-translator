<?php

declare(strict_types=1);

namespace EugeneErg\PhpArrayFormatterIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\MergingFormatterInterface;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\Exceptions\PhpArrayFormatException;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\Internal\Edits;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Parser;
use PhpParser\ParserFactory;

use function count;
use function is_array;
use function is_int;
use function strlen;
use function token_get_all;

use const T_COMMENT;
use const T_DOC_COMMENT;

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
 *
 * formatOver() writes the texts into a file as it is: only the values that changed are
 * replaced, missing keys are added at the end of their array and keys the source no
 * longer has are removed; comments, order, quotes and layout of the rest stay. The
 * result is read back and compared with what was to be written before it is returned.
 */
final readonly class PhpArrayFormatter implements MergingFormatterInterface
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

    /**
     * The items of an array by their keys, as PHP gives them.
     *
     * @return array<array-key, ArrayItem>
     */
    private static function items(Array_ $array, string $path): array
    {
        $items = [];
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

            $items[$key] = $item;
        }

        return $items;
    }

    /**
     * The comments inside a value that is replaced, to go after the new one: a block comment as
     * it is, a line comment with its line break, so that what follows it stays code. Read from
     * the tokens of the value: the syntax tree keeps only comments that come before a node.
     */
    private static function innerComments(Node $value, Edits $edits, string $indent): string
    {
        $code = $edits->at($value->getStartFilePos(), $value->getEndFilePos() + 1 - $value->getStartFilePos());
        $comments = '';
        $line = false;

        foreach (token_get_all('<?php ' . $code) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                $text = rtrim($token[1]);
                $comments .= ($line ? "\n" . $indent . '    ' : ' ') . $text;
                $line = !str_starts_with($text, '/*');
            }
        }

        return $comments . ($line ? "\n" . $indent : '');
    }

    private static function multiLine(Array_ $array, Edits $edits): bool
    {
        return str_contains($edits->at($array->getStartFilePos(), $array->getEndFilePos() - $array->getStartFilePos()), "\n");
    }

    /**
     * Removes an item of a multi-line array with its comma, and with its lines when it is alone on
     * them (a comment after it on its last line too; comments above it stay: they may head more).
     */
    private static function removeLines(ArrayItem $item, Edits $edits): void
    {
        $start = $item->getStartFilePos();
        $end = $item->getEndFilePos() + 1;
        $rest = self::restOfLine($edits, $end);
        $comma = ltrim($rest);
        $end += str_starts_with($comma, ',') ? strlen($rest) - strlen($comma) + 1 : 0;
        $lineStart = (int) strrpos(substr($edits->source(), 0, $start), "\n") + 1;
        $after = self::restOfLine($edits, $end);

        if (trim(substr($edits->source(), $lineStart, $start - $lineStart)) === '' && preg_match('~^\\s*((//|#).*)?$~', $after) === 1) {
            $start = $lineStart;
            $end += strlen($after) + 1;
        }

        $edits->replace($start, $end, '');
    }

    /**
     * Removes removed items in a row of a one-line array with the commas and spaces between them and
     * the kept ones: up to the next kept item, or from the previous one when they end the array.
     *
     * @param list<ArrayItem> $run
     */
    private static function removeInline(array $run, ArrayItem|null $previous, ArrayItem|null $next, Edits $edits): void
    {
        if ($run === []) {
            return;
        }

        $last = $run[array_key_last($run)];

        if ($next !== null) {
            $edits->replace($run[0]->getStartFilePos(), $next->getStartFilePos(), '');
        } elseif ($previous !== null) {
            $edits->replace($previous->getEndFilePos() + 1, $last->getEndFilePos() + 1, '');
        } else {
            $end = $last->getEndFilePos() + 1;
            $rest = self::restOfLine($edits, $end);
            $comma = ltrim($rest);
            $edits->replace($run[0]->getStartFilePos(), $end + (str_starts_with($comma, ',') ? strlen($rest) - strlen($comma) + 1 : 0), '');
        }
    }

    /**
     * The text from $position to the end of its line (without the new line).
     */
    private static function restOfLine(Edits $edits, int $position): string
    {
        $newLine = strpos($edits->source(), "\n", $position);

        return substr($edits->source(), $position, ($newLine === false ? strlen($edits->source()) : $newLine) - $position);
    }

    /**
     * The spaces that begin the line of $position.
     */
    private static function indentation(Edits $edits, int $position): string
    {
        $lineStart = (int) strrpos(substr($edits->source(), 0, $position), "\n") + 1;
        $line = substr($edits->source(), $lineStart, $position - $lineStart);

        return substr($line, 0, strlen($line) - strlen(ltrim($line, " \t")));
    }

    public function languages(): FileLanguages
    {
        return FileLanguages::One;
    }

    public function parse(string $content, string $locale): TranslationFile
    {
        return TranslationFile::single($locale, $this->container($this->returned($content), '', $locale));
    }

    public function formatOver(TranslationFile $file, string $base): string
    {
        $locale = $file->firstLocale();
        $tree = $file->first();
        $edits = new Edits($base);
        $this->merge($this->returned($base), $tree, '', $locale, $edits);
        $result = $edits->apply();

        // read back: what is written is what was meant, or nothing is
        if ($this->texts($this->container($this->returned($result), '', $locale), $locale) !== $this->texts($tree, $locale)) {
            throw new PhpArrayFormatException('The file could not be written over safely; write it anew with format().');
        }

        return $result;
    }

    public function format(TranslationFile $file): string
    {
        return "<?php\n\n"
            . ($this->strictTypes ? "declare(strict_types=1);\n\n" : '')
            . 'return ' . $this->export($file->first(), '', $file->firstLocale()) . ";\n";
    }

    /**
     * The array a translation file returns; anything else in it is refused.
     */
    private function returned(string $content): Array_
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

        return $return->expr;
    }

    private function container(Array_ $array, string $path, string $locale): FilePathContainer
    {
        $children = [];

        foreach (self::items($array, $path) as $key => $item) {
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

    /**
     * Edits that make $array hold $tree: changed values replaced, missing keys added, the rest of
     * the source kept as it is; keys $tree lacks are removed.
     */
    private function merge(Array_ $array, FilePathContainer $tree, string $path, string $locale, Edits $edits): void
    {
        $items = self::items($array, $path);
        $multiLine = self::multiLine($array, $edits);
        $kept = null;
        $run = []; // removed items in a row, on one line

        foreach ($items as $key => $item) {
            $child = $tree->children[$key] ?? null;

            if ($child === null) {
                $multiLine ? self::removeLines($item, $edits) : $run[] = $item;

                continue;
            }

            self::removeInline($run, $kept, $item, $edits);
            $run = [];

            $kept = $item;
            $name = $path . $key;

            if ($child instanceof FilePathContainer && $item->value instanceof Array_) {
                $this->merge($item->value, $child, $name . '.', $locale, $edits);
            } elseif (
                $child instanceof FilePathContainer
                || $item->value instanceof Array_
                || self::text($item->value, $name) !== $this->syntax->fromIcu($child->types, $locale)
            ) {
                $indent = self::indentation($edits, $item->getStartFilePos());
                $edits->replace(
                    $item->value->getStartFilePos(),
                    $item->value->getEndFilePos() + 1,
                    $this->value($child, $indent, $locale) . self::innerComments($item->value, $edits, $indent),
                );
            }
        }

        self::removeInline($run, $kept, null, $edits);
        $added = array_diff_key($tree->children, $items);

        if ($added !== []) {
            // a list goes on as a list: keys only where the file writes them
            $keys = [...array_keys($items), ...array_keys($added)];
            $list = $keys === range(0, count($keys) - 1)
                && array_filter($array->items, static fn (ArrayItem $item): bool => $item->key !== null) === [];
            $this->add($array, $kept, $added, $list, $multiLine, $locale, $edits);
        }
    }

    /**
     * New items at the end of an array: on lines of their own in a multi-line array, inline otherwise.
     *
     * @param array<array-key, FilePathContainer|Message> $added
     * @param bool $list the keys go without names, as in a list
     */
    private function add(Array_ $array, ArrayItem|null $last, array $added, bool $list, bool $multiLine, string $locale, Edits $edits): void
    {
        $close = $array->getEndFilePos(); // "]" or ")"
        $outer = self::indentation($edits, $array->getStartFilePos());

        if ($last === null || !$multiLine) {
            $inner = $multiLine || $last === null ? $outer . '    ' : '';
            $items = array_map(fn (int|string $key): string => $this->item($key, $added[$key], $list, $inner, $locale), array_keys($added));

            if ($last !== null) { // inline: after the last item
                $edits->insert($last->getEndFilePos() + 1, ', ' . implode(', ', $items));

                return;
            }

            $edits->insert($close, "\n" . $inner . implode(",\n" . $inner, $items) . ",\n" . $outer);

            return;
        }

        $after = $last->getEndFilePos() + 1;
        $rest = self::restOfLine($edits, $after);

        if (!str_starts_with(ltrim($rest), ',')) {
            $edits->insert($after, ','); // the last item had no comma
        }

        $inner = self::indentation($edits, $last->getStartFilePos());
        $lines = '';

        foreach ($added as $key => $child) {
            $lines .= $inner . $this->item($key, $child, $list, $inner, $locale) . ",\n";
        }

        $end = $after + strlen($rest);
        $edits->insert($end + 1, $lines); // after the line of the last item, its comment included
    }

    private function item(int|string $key, FilePathContainer|Message $child, bool $list, string $indent, string $locale): string
    {
        return ($list ? '' : (is_int($key) ? $key : self::quote($key)) . ' => ') . $this->value($child, $indent, $locale);
    }

    private function value(FilePathContainer|Message $child, string $indent, string $locale): string
    {
        return $child instanceof FilePathContainer
            ? $this->export($child, $indent, $locale)
            : self::quote($this->syntax->fromIcu($child->types, $locale));
    }

    /**
     * Every message as the file writes it, by its path: what a read-back must find.
     *
     * @return array<array-key, string>
     */
    private function texts(FilePathContainer $tree, string $locale, string $path = ''): array
    {
        $texts = [];

        foreach ($tree->children as $key => $child) {
            if ($child instanceof Message) {
                $texts[$path . $key] = $this->syntax->fromIcu($child->types, $locale);
            } elseif ($child->children === []) {
                $texts[$path . $key . "\0"] = '[]'; // an empty group is still there
            } else {
                foreach ($this->texts($child, $locale, $path . $key . "\0") as $name => $text) { // a key may hold a dot
                    $texts[$name] = $text;
                }
            }
        }

        ksort($texts);

        return $texts;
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
