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

namespace App\Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids reading the wall clock directly in application code.
 *
 * Code under the configured source directory must get "now" from
 * Symfony's ClockInterface (or, in entities, from a `$now` parameter) so
 * that MockClock controls it in tests and the result does not silently
 * depend on the PHP default timezone of the process.
 *
 * Reported:
 * - `new DateTime[Immutable]()` / `date_create[_immutable]()` without an
 *   argument, or with a constant string that carries no calendar date
 *   (`'now'`, `'today'`, `'+1 day'`, `'10:00'`, ...);
 * - `time()`, `microtime()`, `hrtime()`;
 * - `date()`, `gmdate()`, `idate()`, `getdate()`, `localtime()` without a
 *   timestamp, `strtotime()` without a base timestamp, `mktime()` /
 *   `gmmktime()` without all six arguments.
 *
 * Non-constant string arguments are not reported: their value is unknown
 * at analysis time.
 *
 * @implements Rule<CallLike>
 */
final class NoImplicitCurrentTimeRule implements Rule
{
    private const string IDENTIFIER = 'leaveflow.implicitCurrentTime';

    private const array DATE_TIME_CLASSES = ['datetime', 'datetimeimmutable'];

    private const array DATE_CREATE_FUNCTIONS = ['date_create', 'date_create_immutable'];

    private const array ALWAYS_CURRENT_FUNCTIONS = ['time', 'microtime', 'hrtime'];

    /**
     * Function name => number of arguments from which the current time is
     * no longer read, plus the wording for the message.
     */
    private const array TIMESTAMP_DEFAULT_FUNCTIONS = [
        'date' => [2, 'without a timestamp'],
        'gmdate' => [2, 'without a timestamp'],
        'idate' => [2, 'without a timestamp'],
        'getdate' => [1, 'without a timestamp'],
        'localtime' => [1, 'without a timestamp'],
        'strtotime' => [2, 'without a base timestamp'],
        'mktime' => [6, 'without all six arguments'],
        'gmmktime' => [6, 'without all six arguments'],
    ];

    private readonly string $sourceDirectory;

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        string $sourceDirectory,
    ) {
        $resolved = realpath($sourceDirectory);
        $this->sourceDirectory = rtrim(false !== $resolved ? $resolved : $sourceDirectory, '/').'/';
    }

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!str_starts_with($scope->getFile(), $this->sourceDirectory)) {
            return [];
        }

        $description = match (true) {
            $node instanceof New_ => $this->describeNew($node, $scope),
            $node instanceof FuncCall => $this->describeFuncCall($node, $scope),
            default => null,
        };

        if (null === $description) {
            return [];
        }

        return [$this->error($description)];
    }

    private function describeNew(New_ $node, Scope $scope): ?string
    {
        if (!$node->class instanceof Name) {
            return null;
        }

        $className = ltrim($scope->resolveName($node->class), '\\');
        if (!\in_array(strtolower($className), self::DATE_TIME_CLASSES, true)) {
            return null;
        }

        return $this->describeDateTimeConstruction('new '.$className, $node->getArgs(), $scope);
    }

    private function describeFuncCall(FuncCall $node, Scope $scope): ?string
    {
        if (!$node->name instanceof Name || $node->isFirstClassCallable()) {
            return null;
        }
        if (!$this->reflectionProvider->hasFunction($node->name, $scope)) {
            return null;
        }

        $function = strtolower($this->reflectionProvider->getFunction($node->name, $scope)->getName());
        $args = $node->getArgs();

        if (\in_array($function, self::ALWAYS_CURRENT_FUNCTIONS, true)) {
            return $function.'()';
        }

        if (\in_array($function, self::DATE_CREATE_FUNCTIONS, true)) {
            return $this->describeDateTimeConstruction($function, $args, $scope);
        }

        if (isset(self::TIMESTAMP_DEFAULT_FUNCTIONS[$function])) {
            [$requiredArgs, $wording] = self::TIMESTAMP_DEFAULT_FUNCTIONS[$function];
            if (\count($args) < $requiredArgs && !$this->hasUnpackedArg($args)) {
                return $function.'() '.$wording;
            }
        }

        return null;
    }

    /**
     * @param array<Arg> $args
     */
    private function describeDateTimeConstruction(string $callee, array $args, Scope $scope): ?string
    {
        if ([] === $args) {
            return $callee.'()';
        }

        $first = array_values($args)[0];
        if ($first->unpack) {
            return null;
        }

        foreach ($scope->getType($first->value)->getConstantStrings() as $constant) {
            if ($this->readsCurrentDate($constant->getValue())) {
                return \sprintf("%s('%s')", $callee, $constant->getValue());
            }
        }

        return null;
    }

    /**
     * A date/time string without a calendar year is resolved relative to
     * today ("now", "today", "+1 day", "10:00", "first day of next month").
     */
    private function readsCurrentDate(string $value): bool
    {
        if ('' === trim($value)) {
            return true;
        }

        $parsed = date_parse($value);

        return false === $parsed['year'];
    }

    /**
     * @param array<Arg> $args
     */
    private function hasUnpackedArg(array $args): bool
    {
        foreach ($args as $arg) {
            if ($arg->unpack) {
                return true;
            }
        }

        return false;
    }

    private function error(string $description): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s reads the current time. Inject Symfony\Component\Clock\ClockInterface and use $clock->now() (entities take $now as a parameter).',
            $description,
        ))->identifier(self::IDENTIFIER)->build();
    }
}
