<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\PhpArrayFormatterIcuI18nTranslator\Internal\Edits;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class EditsTest extends TestCase
{
    #[Test]
    public function editsApplyTogetherByTheirPlaceInTheSource(): void
    {
        $edits = new Edits('abcdef');
        $edits->insert(0, '<');
        $edits->replace(2, 4, 'XY');
        $edits->insert(6, '>');

        $this->assertSame('<abXYef>', $edits->apply());
        $this->assertSame('cd', $edits->at(2, 2));
    }

    #[Test]
    public function overlappingEditsAreABug(): void
    {
        $edits = new Edits('abcdef');
        $edits->replace(1, 4, '');
        $edits->replace(3, 5, '');

        $this->expectException(LogicException::class);

        $edits->apply();
    }
}
