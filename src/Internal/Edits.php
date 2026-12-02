<?php

declare(strict_types=1);

namespace EugeneErg\PhpArrayFormatterIcuI18nTranslator\Internal;

use LogicException;

use function strlen;
use function substr;
use function substr_replace;
use function usort;

/**
 * Changes of a source text by byte ranges, applied together; overlapping ranges are a bug.
 * Not a part of the package's API (the namespace says it).
 */
final class Edits
{
    /**
     * @var list<array{int, int, string}> [start, end (exclusive), replacement]
     */
    private array $edits = [];

    public function __construct(private readonly string $source)
    {
    }

    public function replace(int $start, int $end, string $text): void
    {
        $this->edits[] = [$start, $end, $text];
    }

    public function insert(int $at, string $text): void
    {
        $this->replace($at, $at, $text);
    }

    public function apply(): string
    {
        $edits = $this->edits;
        // from the end, so that earlier positions stay valid; at one place insertions keep their order
        usort($edits, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $result = $this->source;
        $limit = strlen($this->source);

        foreach ($edits as [$start, $end, $text]) {
            if ($end > $limit) {
                throw new LogicException('Overlapping edits of a PHP file.');
            }

            $result = substr_replace($result, $text, $start, $end - $start);
            $limit = $start;
        }

        return $result;
    }

    public function source(): string
    {
        return $this->source;
    }

    public function at(int $position, int $length = 1): string
    {
        return substr($this->source, $position, $length);
    }
}
