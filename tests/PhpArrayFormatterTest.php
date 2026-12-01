<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\FilePathContainer;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\Message;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\Syntax\TextSyntax;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\Exceptions\PhpArrayFormatException;
use EugeneErg\PhpArrayFormatterIcuI18nTranslator\PhpArrayFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PhpArrayFormatterTest extends TestCase
{
    private const FILE = <<<'PHP'
        <?php

        return [
            'welcome' => 'Hello, {name}!',
            'dont' => 'Don\'t \\ stop',
            'cart' => [
                'items' => '{count, plural, one {# item} other {# items}}',
                'empty' => [],
            ],
            'days' => [
                'Mon',
                'Tue',
            ],
            404 => 'Not found',
        ];

        PHP;

    /**
     * Runs a file this test wrote itself, to compare with what the formatter read.
     */
    private static function execute(string $php): mixed
    {
        $file = tempnam(sys_get_temp_dir(), 'lang');
        file_put_contents($file, $php);

        try {
            return require $file;
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function strings(FilePathContainer $tree): array
    {
        return array_map(
            static fn (FilePathContainer|Message $child): array|string => $child instanceof FilePathContainer ? self::strings($child) : (string) $child->types,
            $tree->children,
        );
    }

    #[Test]
    public function theWholePathKeepsPlaceholders(): void
    {
        $memory = new InMemoryTranslator(['php' => new PhpArrayFormatter()], ['Hello, ' => 'Привет, ']);
        $memory->translator->addFile('php', 'm', "<?php\nreturn ['hi' => 'Hello, {name}'];", 'en');

        $this->assertSame("<?php\n\nreturn [\n    'hi' => 'Привет, {name}',\n];\n", $memory->translator->getFile('php', 'm', 'ru'));
        $this->assertSame(FileLanguages::One, (new PhpArrayFormatter())->languages());
    }

    #[Test]
    public function invalidMessagesNameTheirKey(): void
    {
        $this->expectException(PhpArrayFormatException::class);
        $this->expectExceptionMessage('"a.b": ');

        (new PhpArrayFormatter())->parse("<?php\nreturn ['a' => ['b' => '{n, plural']];", 'en');
    }

    #[Test]
    public function aLaravelFileIsReadWithoutRunningIt(): void
    {
        $this->assertSame([
            'welcome' => 'Hello, {name}!',
            'dont' => "Don't \\ stop",
            'cart' => [
                'items' => '{count, plural, one {# item} other {# items}}',
                'empty' => [],
            ],
            'days' => ['Mon', 'Tue'],
            404 => 'Not found',
        ], self::strings((new PhpArrayFormatter())->parse(self::FILE, 'en')->first()));
    }

    #[Test]
    public function aFileIsWrittenBackAsItWas(): void
    {
        $formatter = new PhpArrayFormatter();
        $written = $formatter->format($formatter->parse(self::FILE, 'en'));

        $this->assertSame(self::FILE, $written);
        $this->assertSame(self::execute(self::FILE), self::execute($written), 'PHP reads both the same');
    }

    #[Test]
    public function writtenTextIsWhatPhpReads(): void
    {
        $text = "It's a \\'tricky\\' one\\\\ with \"quotes\" and \$dollars {0}\nand lines";
        $written = (new PhpArrayFormatter(new TextSyntax()))->format(TranslationFile::single('en', new FilePathContainer(['t' => new Message((new TextSyntax())->toIcu($text, 'en'))])));

        $this->assertSame(['t' => $text], self::execute($written));
    }

    #[Test]
    public function otherLiteralFormsAreRead(): void
    {
        $file = <<<'PHP'
            <?php

            declare(strict_types=1);

            // a comment
            return array(
                'double' => "Tab\there",
                'joined' => 'one ' . 'two ' . 'three',
                'nowdoc' => <<<'TXT'
                    Multi
                    line
                    TXT,
                'list' => ['a', 5 => 'b', 'c', '9' => 'd', 'e'],
            );
            PHP;

        $this->assertSame([
            'double' => "Tab\there",
            'joined' => 'one two three',
            'nowdoc' => "Multi\nline",
            'list' => [0 => 'a', 5 => 'b', 6 => 'c', 9 => 'd', 10 => 'e'],
        ], self::strings((new PhpArrayFormatter())->parse($file, 'en')->first()));
    }

    #[Test]
    public function strictTypesCanBeDeclared(): void
    {
        $written = (new PhpArrayFormatter(strictTypes: true))->format(TranslationFile::single('en', new FilePathContainer(['a' => new Message((new Parser())->parse('{n, plural, other {#}}'))])));

        $this->assertSame("<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    'a' => '{n, plural, other {#}}',\n];\n", $written);
        $this->assertSame("<?php\n\nreturn [];\n", (new PhpArrayFormatter())->format(TranslationFile::single('en', new FilePathContainer())));
    }

    #[DataProvider('provideAnythingButLiteralsIsRefusedCases')]
    #[Test]
    public function anythingButLiteralsIsRefused(string $php, string $message): void
    {
        $this->expectException(PhpArrayFormatException::class);
        $this->expectExceptionMessage($message);

        (new PhpArrayFormatter())->parse($php, 'en');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAnythingButLiteralsIsRefusedCases(): iterable
    {
        yield 'a call' => ["<?php\nreturn ['a' => system('id')];", '"a": a message is a string literal (line 2).'];

        yield 'a variable in a string' => ["<?php\nreturn ['a' => \"Hi \$name\"];", '"a": a message is a string literal'];

        yield 'a constant' => ["<?php\nreturn ['a' => PHP_EOL];", '"a": a message is a string literal'];

        yield 'a statement before' => ["<?php\nunlink('x');\nreturn [];", 'a translation file only returns an array (line 2).'];

        yield 'two returns' => ["<?php\nreturn [];\nreturn [];", 'only returns an array'];

        yield 'a computed key' => ["<?php\nreturn [KEY => 'a'];", '"": a key is a string or an integer'];

        yield 'a reference' => ["<?php\nreturn ['a' => &\$x];", 'only plain items'];

        yield 'an unpacked array' => ["<?php\nreturn [...\$x];", 'only plain items'];

        yield 'no array' => ["<?php\nreturn 'x';", 'return [...];'];

        yield 'nothing' => ['<?php', 'return [...];'];

        yield 'a declare block' => ["<?php\ndeclare(ticks=1) { echo 1; }\nreturn [];", 'only returns an array'];

        yield 'syntax error' => ['<?php return [', 'Invalid PHP'];
    }
}
