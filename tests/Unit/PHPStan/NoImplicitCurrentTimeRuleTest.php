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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * The rule lives in tests/, outside the coverage source (src/): naming it in
 * CoversClass makes PHPUnit warn "not a valid target for code coverage" and
 * failOnWarning turns that into a failed run as soon as coverage is on.
 *
 * @extends RuleTestCase<NoImplicitCurrentTimeRule>
 */
#[CoversNothing]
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
            [$message("DateTimeImmutable::createFromFormat('Y-m-d') without '!' or '|'"), 37],
            [$message("DateTime::createFromFormat('Y-m-d') without '!' or '|'"), 38],
            [$message("date_create_from_format('Y-m-d') without '!' or '|'"), 39],
            [$message("date_create_immutable_from_format('H:i') without '!' or '|'"), 40],
            [$message('new DateTimeImmutable() without a datetime argument'), 41],
            [$message('gettimeofday()'), 42],
            [$message('idate() without a timestamp'), 43],
            [$message('localtime() without a timestamp'), 44],
            [$message('gmmktime() without all six arguments'), 45],
            [$message('strftime() without a timestamp'), 46],
            [$message('gmstrftime() without a timestamp'), 47],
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
