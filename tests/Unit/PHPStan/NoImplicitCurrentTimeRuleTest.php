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

namespace App\Tests\Unit\PHPStan;

use App\Tests\PHPStan\Rules\NoImplicitCurrentTimeRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<NoImplicitCurrentTimeRule>
 */
#[CoversClass(NoImplicitCurrentTimeRule::class)]
final class NoImplicitCurrentTimeRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoImplicitCurrentTimeRule(
            self::createReflectionProvider(),
            __DIR__.'/data/src',
        );
    }

    #[Test]
    public function reportsEveryImplicitReadOfTheCurrentTimeInsideTheSourceDirectory(): void
    {
        $message = static fn (string $what): string => \sprintf(
            '%s reads the current time. Inject Symfony\Component\Clock\ClockInterface and use $clock->now() (entities take $now as a parameter).',
            $what,
        );

        $this->analyse([__DIR__.'/data/src/ImplicitCurrentTime.php'], [
            [$message('new DateTimeImmutable()'), 22],
            [$message('new DateTime()'), 23],
            [$message("new DateTimeImmutable('now')"), 24],
            [$message("new DateTimeImmutable('today')"), 25],
            [$message("new DateTime('+1 day')"), 26],
            [$message('time()'), 27],
            [$message('microtime()'), 28],
            [$message('hrtime()'), 29],
            [$message('date() without a timestamp'), 30],
            [$message('gmdate() without a timestamp'), 31],
            [$message('strtotime() without a base timestamp'), 32],
            [$message('mktime() without all six arguments'), 33],
            [$message('date_create()'), 34],
            [$message("date_create_immutable('now')"), 35],
            [$message('getdate() without a timestamp'), 36],
        ]);
    }

    #[Test]
    public function acceptsExplicitDatesAndTimestamps(): void
    {
        $this->analyse([__DIR__.'/data/src/ExplicitTime.php'], []);
    }

    #[Test]
    public function ignoresFilesOutsideTheSourceDirectory(): void
    {
        $this->analyse([__DIR__.'/data/outside/ImplicitCurrentTimeOutsideSrc.php'], []);
    }
}
