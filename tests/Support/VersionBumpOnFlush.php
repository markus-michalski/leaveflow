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

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;

/**
 * Simulates another process that changes a row between the moment a page was
 * rendered and the moment the submitted form is saved: just before the flush
 * writes, it raises the row's version, so the optimistic lock fails.
 */
final readonly class VersionBumpOnFlush
{
    private function __construct(
        private Connection $connection,
        private string $table,
        private int $id,
    ) {
    }

    /**
     * Use the EntityManager the next request will use: after
     * KernelBrowser::disableReboot() that is the one the container returns now.
     */
    public static function install(EntityManagerInterface $entityManager, string $table, int $id): void
    {
        $entityManager->getEventManager()->addEventListener(
            Events::onFlush,
            new self($entityManager->getConnection(), $table, $id),
        );
    }

    public function onFlush(): void
    {
        $this->connection->executeStatement(\sprintf('UPDATE %s SET version = version + 1 WHERE id = ?', $this->table), [$this->id]);
    }
}
