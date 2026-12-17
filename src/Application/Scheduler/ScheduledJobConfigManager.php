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

namespace App\Application\Scheduler;

use App\Domain\Entity\ScheduledJobConfig;
use App\Domain\Enum\ScheduledJobRunStatus;
use App\Domain\Repository\ScheduledJobConfigRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Handler-facing API for the scheduled-job toggle layer (#35 phase 2).
 *
 * Each scheduled handler asks the manager whether its toggle is enabled
 * before doing work, and reports the outcome back so admins (Phase 3 UI,
 * console command for now) see "last ran 4h ago, success" without
 * grepping logs.
 *
 * Auto-provisions missing rows on first contact: the default for an
 * unknown job name is "enabled" so a new handler shipped without a
 * pre-seeded row keeps running. Handlers don't have to know whether
 * their row exists yet.
 *
 * Persists immediately in markRun — separate UnitOfWork so a handler's
 * own flush behavior doesn't bleed into our bookkeeping.
 *
 * A handler reports a failure from its catch block, often right after a
 * failed flush closed the EntityManager. markRun then resets the manager
 * first, so the failure is still recorded, and it never throws for a failure
 * report: the handler is about to rethrow the original error and that one
 * must not be replaced.
 */
final readonly class ScheduledJobConfigManager implements ScheduledJobConfigManagerInterface
{
    public function __construct(
        private ScheduledJobConfigRepository $repository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private ManagerRegistry $managerRegistry,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function isEnabled(string $jobName): bool
    {
        $config = $this->repository->findOneByName($jobName);

        return $config?->isEnabled() ?? true;
    }

    public function markRun(string $jobName, ScheduledJobRunStatus $status, ?string $error = null): void
    {
        if (ScheduledJobRunStatus::Failure === $status) {
            try {
                $this->record($jobName, $status, $error);
            } catch (\Throwable $e) {
                // Keep the error the handler is reporting; see class comment.
                $this->logger?->warning('The failed run of job "{job}" could not be recorded.', ['job' => $jobName, 'exception' => $e]);
            }

            return;
        }

        $this->record($jobName, $status, $error);
    }

    private function record(string $jobName, ScheduledJobRunStatus $status, ?string $error): void
    {
        if (!$this->entityManager->isOpen()) {
            $this->managerRegistry->resetManager();
        }

        $config = $this->resolveOrCreate($jobName);
        $config->recordRun($this->clock->now(), $status, $error);
        $this->entityManager->flush();
    }

    public function setEnabled(string $jobName, bool $enabled): void
    {
        $config = $this->resolveOrCreate($jobName);
        $enabled ? $config->enable() : $config->disable();
        $this->entityManager->flush();
    }

    private function resolveOrCreate(string $jobName): ScheduledJobConfig
    {
        $config = $this->repository->findOneByName($jobName);
        if (null === $config) {
            $config = new ScheduledJobConfig($jobName);
            $this->entityManager->persist($config);
        }

        return $config;
    }
}
