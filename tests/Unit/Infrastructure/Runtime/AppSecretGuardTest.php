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

namespace App\Tests\Unit\Infrastructure\Runtime;

use App\Infrastructure\Runtime\AppSecretGuard;
use App\Infrastructure\Runtime\MissingAppSecretException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AppSecretGuard::class)]
#[CoversClass(MissingAppSecretException::class)]
final class AppSecretGuardTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableSecrets(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'whitespace only' => ["  \t\n"];
        yield 'not a string' => [false];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function environments(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'dev (stage image)' => ['dev'];
        yield 'test' => ['test'];
    }

    #[Test]
    #[DataProvider('unusableSecrets')]
    public function everyEnvironmentRejectsAnUnusableSecret(mixed $secret): void
    {
        foreach (['prod', 'dev', 'test'] as $environment) {
            try {
                AppSecretGuard::assertConfigured($environment, $secret);
                self::fail(\sprintf('The "%s" environment accepted an unusable secret.', $environment));
            } catch (MissingAppSecretException $e) {
                self::assertStringContainsString('APP_SECRET is empty', $e->getMessage());
                self::assertStringContainsString('"'.$environment.'"', $e->getMessage());
            }
        }
    }

    #[Test]
    #[DataProvider('environments')]
    public function everyEnvironmentAcceptsANonEmptySecret(string $environment): void
    {
        AppSecretGuard::assertConfigured($environment, 'f3a9c1d2e4b5a6978877665544332211');

        $this->addToAssertionCount(1);
    }
}
