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

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\Stub;

/**
 * Builds an EntityManager stub that records the write calls a service makes,
 * in order, so a test can assert the unit of work: what is persisted or
 * removed, and that the flush comes last (or not at all).
 *
 * wrapInTransaction() runs the callback between a "begin" and a "commit"
 * entry; when the callback throws, a "rollback" entry is written instead of
 * "commit" and the exception is rethrown, like Doctrine does.
 */
final class EntityManagerCallLog
{
    /** @var list<array{0: string, 1?: object}> */
    private array $calls = [];

    private function __construct()
    {
    }

    /**
     * Pass a fresh `createStub(EntityManagerInterface::class)` from the test.
     */
    public static function attachTo(EntityManagerInterface&Stub $entityManager): self
    {
        $log = new self();

        $entityManager->method('persist')->willReturnCallback(static function (object $entity) use ($log): void {
            $log->calls[] = ['persist', $entity];
        });
        $entityManager->method('remove')->willReturnCallback(static function (object $entity) use ($log): void {
            $log->calls[] = ['remove', $entity];
        });
        $entityManager->method('detach')->willReturnCallback(static function (object $entity) use ($log): void {
            $log->calls[] = ['detach', $entity];
        });
        $entityManager->method('flush')->willReturnCallback(static function () use ($log): void {
            $log->calls[] = ['flush'];
        });
        $entityManager->method('wrapInTransaction')->willReturnCallback(static function (callable $work) use ($log): mixed {
            $log->calls[] = ['begin'];
            try {
                $result = $work();
            } catch (\Throwable $e) {
                $log->calls[] = ['rollback'];

                throw $e;
            }
            $log->calls[] = ['commit'];

            return $result;
        });

        return $log;
    }

    /**
     * @return list<array{0: string, 1?: object}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (array $call): string => $call[0], $this->calls);
    }
}
