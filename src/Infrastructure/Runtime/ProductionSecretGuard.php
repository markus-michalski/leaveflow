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

namespace App\Infrastructure\Runtime;

/**
 * Stops the prod kernel from booting without APP_SECRET.
 *
 * The committed .env leaves APP_SECRET empty on purpose, and Symfony would
 * otherwise run with an empty secret. Called from Kernel::boot(), before
 * the container exists, so it reads the raw value the runtime loaded.
 * dev and test ship their own secrets in .env.dev / .env.test and are not
 * checked.
 */
final class ProductionSecretGuard
{
    private const string PRODUCTION_ENVIRONMENT = 'prod';

    public static function assertConfigured(string $environment, mixed $secret): void
    {
        if (self::PRODUCTION_ENVIRONMENT !== $environment) {
            return;
        }

        if (!\is_string($secret) || '' === trim($secret)) {
            throw MissingAppSecretException::forEnvironment($environment);
        }
    }
}
