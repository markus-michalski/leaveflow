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

namespace App\Tests\Unit\Application\Input;

use App\Application\Input\InputValue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(InputValue::class)]
final class InputValueTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function stringCases(): iterable
    {
        yield 'string' => ['Urlaub', 'Urlaub'];
        yield 'null' => [null, ''];
        yield 'int' => [42, '42'];
        yield 'float' => [1.5, '1.5'];
        yield 'true' => [true, '1'];
        yield 'false' => [false, ''];
        yield 'stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return 'stringable';
            }
        }, 'stringable'];
        yield 'array' => [['a'], ''];
    }

    #[Test]
    #[DataProvider('stringCases')]
    public function stringConvertsScalarsAndStringables(mixed $value, string $expected): void
    {
        self::assertSame($expected, InputValue::string($value));
    }

    /**
     * @return iterable<string, array{mixed, float}>
     */
    public static function floatCases(): iterable
    {
        yield 'float' => [7.5, 7.5];
        yield 'int' => [8, 8.0];
        yield 'numeric string' => ['38.5', 38.5];
        yield 'null' => [null, 0.0];
        yield 'non-numeric string' => ['abc', 0.0];
        yield 'array' => [[1], 0.0];
        yield 'true' => [true, 0.0];
        yield 'false' => [false, 0.0];
        yield 'leading numeric string' => ['12abc', 0.0];
        yield 'decimal comma' => ['7,5', 0.0];
        yield 'surrounding whitespace' => [' 5 ', 5.0];
        yield 'stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return '3';
            }
        }, 0.0];
    }

    #[Test]
    #[DataProvider('floatCases')]
    public function floatConvertsNumericValues(mixed $value, float $expected): void
    {
        self::assertSame($expected, InputValue::float($value));
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function intCases(): iterable
    {
        yield 'int' => [3, 3];
        yield 'numeric string' => ['5', 5];
        yield 'float' => [2.9, 2];
        yield 'null' => [null, 0];
        yield 'non-numeric string' => ['x', 0];
        yield 'array' => [[1], 0];
        yield 'true' => [true, 0];
        yield 'false' => [false, 0];
        yield 'leading numeric string' => ['12abc', 0];
        yield 'decimal comma' => ['7,5', 0];
        yield 'surrounding whitespace' => [' 5 ', 5];
        yield 'stringable' => [new class implements \Stringable {
            public function __toString(): string
            {
                return '3';
            }
        }, 0];
    }

    #[Test]
    #[DataProvider('intCases')]
    public function intConvertsNumericValues(mixed $value, int $expected): void
    {
        self::assertSame($expected, InputValue::int($value));
    }
}
