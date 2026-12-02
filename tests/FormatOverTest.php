<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\Exceptions\PhpArrayFormatException;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\PhpArrayFormatter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function is_array;
use function is_string;

/**
 * formatOver(): the texts go into the file as it is; the rest of it stays.
 *
 * @internal
 */
final class FormatOverTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $messages ICU strings and nested arrays
     */
    private static function file(array $messages): TranslationFile
    {
        return TranslationFile::single('ru', self::tree($messages));
    }

    /**
     * @param array<array-key, mixed> $messages
     */
    private static function tree(array $messages): FilePathContainer
    {
        return new FilePathContainer(array_map(
            static fn (mixed $value): FilePathContainer|Message => is_array($value)
                ? self::tree($value)
                : new Message((new Parser())->parse(is_string($value) ? $value : '')),
            $messages,
        ));
    }

    /**
     * @param array<array-key, mixed> $messages
     */
    private static function over(string $base, array $messages, PhpArrayFormatter $formatter = new PhpArrayFormatter()): string
    {
        return $formatter->formatOver(self::file($messages), $base);
    }

    #[Test]
    public function changedTextsAreReplacedAndTheRestStays(): void
    {
        $base = <<<'PHP'
            <?php

            declare(strict_types=1);

            // Checkout screen — agreed with legal
            return [
                'pay'   => "Оплатить", // the button
                'title' => 'Корзина',
                'cart'  => ['empty' => 'Пусто',   'full' => 'Полно'],
            ];

            PHP;

        $this->assertSame(
            str_replace("'Корзина'", "'Ваша корзина'", $base),
            self::over($base, ['pay' => 'Оплатить', 'title' => 'Ваша корзина', 'cart' => ['empty' => 'Пусто', 'full' => 'Полно']]),
        );
    }

    #[Test]
    public function theSameTextsChangeNothing(): void
    {
        $base = "<?php\nreturn array( 'a'=>'A' , 'b' => 'B'.'C' );\n";

        $this->assertSame($base, self::over($base, ['a' => 'A', 'b' => 'BC']));
    }

    #[Test]
    public function missingKeysAreAddedAfterTheLastLineWithItsIndentation(): void
    {
        $base = <<<'PHP'
            <?php

            return [
              'a' => 'A',
              'b' => 'B' // no comma, a comment
            ];

            PHP;

        $this->assertSame(
            <<<'PHP'
                <?php

                return [
                  'a' => 'A',
                  'b' => 'B', // no comma, a comment
                  'c' => 'C',
                  'd' => [
                      'e' => 'E',
                  ],
                  404 => 'Не найдено',
                ];

                PHP,
            self::over($base, ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => ['e' => 'E'], 404 => 'Не найдено']),
        );
    }

    #[Test]
    public function keysTheSourceLacksAreRemovedWithTheirLines(): void
    {
        $base = <<<'PHP'
            <?php

            return [
                // Legacy
                'old' => 'Старое', // still needed?
                'a' => 'A',
                'nested' => [
                    'x' => 'X',
                ],
                'b' => 'B',
            ];

            PHP;

        $this->assertSame(
            <<<'PHP'
                <?php

                return [
                    // Legacy
                    'a' => 'A',
                    'b' => 'B',
                ];

                PHP,
            self::over($base, ['a' => 'A', 'b' => 'B']),
        );
    }

    #[Test]
    public function aGroupAndAMessageReplaceEachOther(): void
    {
        $base = "<?php\n\nreturn [\n    'a' => 'A',\n    'b' => [\n        'c' => 'C',\n    ],\n];\n";

        $this->assertSame(
            "<?php\n\nreturn [\n    'a' => [\n        'x' => 'X',\n    ],\n    'b' => 'B',\n];\n",
            self::over($base, ['a' => ['x' => 'X'], 'b' => 'B']),
        );
    }

    #[Test]
    public function anEmptyArrayIsFilled(): void
    {
        $this->assertSame(
            "<?php\n\nreturn [\n    'a' => 'A',\n    'b' => [],\n];\n",
            self::over("<?php\n\nreturn [];\n", ['a' => 'A', 'b' => []]),
        );
    }

    #[Test]
    public function anArrayWhoseItemsAllGoIsFilledAnew(): void
    {
        $this->assertSame(
            "<?php\n\nreturn [\n    'n' => 'N',\n];\n",
            self::over("<?php\n\nreturn ['o' => 'O'];\n", ['n' => 'N']),
        );
    }

    #[Test]
    public function singleLineArraysStayOnTheirLine(): void
    {
        $this->assertSame(
            "<?php\nreturn ['a' => 'A', 'c' => 'C', 'd' => 'D'];\n",
            self::over("<?php\nreturn ['a' => 'A', 'b' => 'B'];\n", ['a' => 'A', 'c' => 'C', 'd' => 'D']),
        );
    }

    #[Test]
    public function removedItemsOfALineGoWithTheirCommas(): void
    {
        $base = "<?php\nreturn ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D', 'e' => 'E',];\n";

        $this->assertSame("<?php\nreturn ['a' => 'A', 'd' => 'D',];\n", self::over($base, ['a' => 'A', 'd' => 'D']));
        $this->assertSame("<?php\nreturn ['c' => 'C', 'e' => 'E',];\n", self::over($base, ['c' => 'C', 'e' => 'E']));
        $this->assertSame("<?php\nreturn ['a' => 'A', 'b' => 'B'];\n", self::over("<?php\nreturn ['a' => 'A', 'b' => 'B', 'c' => 'C'];\n", ['a' => 'A', 'b' => 'B']));
    }

    #[Test]
    public function listsGetItemsWithoutKeys(): void
    {
        $this->assertSame(
            "<?php\n\nreturn [\n    'days' => [\n        'Пн',\n        'Вт',\n    ],\n];\n",
            self::over("<?php\n\nreturn [\n    'days' => [\n        'Пн',\n    ],\n];\n", ['days' => ['Пн', 'Вт']]),
        );
    }

    #[Test]
    public function aConcatenationThatChangedBecomesOneLiteral(): void
    {
        $this->assertSame(
            "<?php\nreturn ['a' => 'It\\'s new'];\n",
            self::over("<?php\nreturn ['a' => 'Old ' . \"text\"];\n", ['a' => "It's new"]),
        );
    }

    #[Test]
    public function commentsInsideAReplacedValueStay(): void
    {
        $this->assertSame(
            "<?php\nreturn ['a' => 'new' /*why*/];\n",
            self::over("<?php\nreturn ['a' => 'a' . /*why*/ 'b'];\n", ['a' => 'new']),
        );
        $this->assertSame(
            "<?php\nreturn [\n    'a' => 'new' // first\n        /** second */ # third\n    , // tail\n];\n",
            self::over("<?php\nreturn [\n    'a' => 'a' // first\n        . /** second */ 'b' # third\n        . 'c', // tail\n];\n", ['a' => 'new']),
        );
    }

    #[Test]
    public function aFileThatIsNotATranslationFileIsRefused(): void
    {
        $this->expectException(PhpArrayFormatException::class);

        self::over("<?php\nreturn foo();\n", ['a' => 'A']);
    }

    #[Test]
    public function whatCannotBeReadBackAsMeantIsNotWritten(): void
    {
        $lossy = new class() implements MessageSyntaxInterface {
            public function toIcu(string $message, string $locale): Types
            {
                return (new IcuSyntax())->toIcu(strtolower($message), $locale);
            }

            public function fromIcu(Types $message, string $locale): string
            {
                return (new IcuSyntax())->fromIcu($message, $locale);
            }
        };

        $this->expectException(PhpArrayFormatException::class);
        $this->expectExceptionMessage('could not be written over safely');

        self::over("<?php\nreturn ['a' => 'x'];\n", ['a' => 'NEW'], new PhpArrayFormatter($lossy));
    }

    #[Test]
    public function translatorUpdatesAFileItWroteBefore(): void
    {
        $formatter = new PhpArrayFormatter();
        $written = $formatter->format(self::file(['a' => 'A', 'b' => ['c' => 'C']]));

        $this->assertSame($written, $formatter->formatOver(self::file(['a' => 'A', 'b' => ['c' => 'C']]), $written));
    }
}
