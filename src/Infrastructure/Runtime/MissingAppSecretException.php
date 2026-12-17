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
 * Thrown at kernel boot when the prod environment runs without APP_SECRET.
 */
final class MissingAppSecretException extends \RuntimeException
{
    public static function forEnvironment(string $environment): self
    {
        return new self(\sprintf(
            'APP_SECRET is empty. LeaveFlow refuses to start in the "%s" environment without it, '
            .'because CSRF tokens, signed URLs and remember-me cookies are derived from it. '
            .'Set APP_SECRET to a unique random value, e.g. the output of '
            .'php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"',
            $environment,
        ));
    }
}
