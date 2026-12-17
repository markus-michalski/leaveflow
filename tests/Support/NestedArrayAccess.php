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

namespace App\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Typed access to nested arrays in assertions (Slack blocks, Teams cards,
 * decoded JSON). Each step asserts that the key exists, so a changed payload
 * fails the test with a clear message instead of a PHP warning.
 */
trait NestedArrayAccess
{
    /**
     * @return array<mixed>
     */
    private static function arrayAt(mixed $data, int|string ...$path): array
    {
        $value = self::valueAt($data, ...$path);
        Assert::assertIsArray($value);

        return $value;
    }

    private static function stringAt(mixed $data, int|string ...$path): string
    {
        $value = self::valueAt($data, ...$path);
        Assert::assertIsString($value);

        return $value;
    }

    private static function valueAt(mixed $data, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            Assert::assertIsArray($data);
            Assert::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }
}
