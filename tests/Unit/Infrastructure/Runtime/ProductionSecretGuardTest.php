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

use App\Infrastructure\Runtime\MissingAppSecretException;
use App\Infrastructure\Runtime\ProductionSecretGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProductionSecretGuard::class)]
#[CoversClass(MissingAppSecretException::class)]
final class ProductionSecretGuardTest extends TestCase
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

    #[Test]
    #[DataProvider('unusableSecrets')]
    public function prodRejectsAnUnusableSecret(mixed $secret): void
    {
        $this->expectException(MissingAppSecretException::class);
        $this->expectExceptionMessage('APP_SECRET is empty');

        ProductionSecretGuard::assertConfigured('prod', $secret);
    }

    #[Test]
    public function prodAcceptsANonEmptySecret(): void
    {
        ProductionSecretGuard::assertConfigured('prod', 'f3a9c1d2e4b5a6978877665544332211');

        $this->addToAssertionCount(1);
    }

    #[Test]
    #[DataProvider('unusableSecrets')]
    public function otherEnvironmentsAreNotChecked(mixed $secret): void
    {
        foreach (['dev', 'test', 'panther'] as $environment) {
            ProductionSecretGuard::assertConfigured($environment, $secret);
        }

        $this->addToAssertionCount(1);
    }
}
