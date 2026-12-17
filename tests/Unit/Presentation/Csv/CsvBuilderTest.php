<?php

declare(strict_types=1);

/*
 * This file is part of LeaveFlow.
 *
 * (c) Markus Michalski <ich@markus-michalski.net>
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace App\Tests\Unit\Presentation\Csv;

use App\Presentation\Csv\CsvBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CsvBuilder::class)]
final class CsvBuilderTest extends TestCase
{
    #[Test]
    public function writesBomHeaderAndRowsWithTheGivenDialect(): void
    {
        $csv = CsvBuilder::build(['Name', 'Stunden'], [['Müller, Anna', '7,50'], ['Bo "B"', '']], ';', '');

        self::assertSame("\xEF\xBB\xBFName;Stunden\n\"Müller, Anna\";7,50\n\"Bo \"\"B\"\"\";\n", $csv);
    }

    #[Test]
    public function commaDialectWithBackslashEscape(): void
    {
        $csv = CsvBuilder::build(['a', 'b'], [['x', 'y z']], ',', '\\');

        self::assertSame("\xEF\xBB\xBFa,b\nx,\"y z\"\n", $csv);
    }

    #[Test]
    #[DataProvider('formulaPrefixes')]
    public function sanitizeCellPrefixesFormulaTriggers(string $value, string $expected): void
    {
        self::assertSame($expected, CsvBuilder::sanitizeCell($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formulaPrefixes(): iterable
    {
        yield 'equals' => ['=SUM(A1)', "'=SUM(A1)"];
        yield 'plus' => ['+49 30', "'+49 30"];
        yield 'minus' => ['-1', "'-1"];
        yield 'at' => ['@cmd', "'@cmd"];
        yield 'tab' => ["\tx", "'\tx"];
        yield 'carriage return' => ["\rx", "'\rx"];
        yield 'plain' => ['Anna', 'Anna'];
        yield 'empty' => ['', ''];
    }
}
