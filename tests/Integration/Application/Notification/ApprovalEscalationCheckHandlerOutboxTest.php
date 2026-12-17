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

namespace App\Tests\Integration\Application\Notification;

use App\Application\Notification\ApprovalEscalationCheckHandler;
use App\Application\Notification\ApprovalEscalationCheckMessage;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\Location;
use App\Domain\Entity\Notification;
use App\Domain\Entity\ScheduledJobConfig;
use App\Domain\Entity\User;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\ScheduledJobRunStatus;
use App\Domain\Enum\UserRole;
use App\Domain\Enum\Weekday;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The escalation job through the real dispatcher, mailer and EntityManager:
 * the in-app notifications, the e-mails and the "escalated" mark stand or
 * fall together.
 */
#[CoversClass(ApprovalEscalationCheckHandler::class)]
final class ApprovalEscalationCheckHandlerOutboxTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private ApprovalEscalationCheckHandler $handler;
    private LeaveRequest $request;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->handler = self::getContainer()->get(ApprovalEscalationCheckHandler::class);
        $this->seed();
    }

    #[Test]
    public function aSuccessfulRunMarksTheRequestAndSendsOneMailPerAdminOnce(): void
    {
        ($this->handler)(new ApprovalEscalationCheckMessage());

        self::assertEmailCount(1);
        self::assertCount(1, $this->em->getRepository(Notification::class)->findAll());
        self::assertNotNull($this->escalationMarkInDatabase());

        // A second run finds nothing to escalate.
        ($this->handler)(new ApprovalEscalationCheckMessage());

        self::assertEmailCount(1);
        self::assertCount(1, $this->em->getRepository(Notification::class)->findAll());
    }

    #[Test]
    public function aFailedFlushSavesAndSendsNothingAndRecordsTheFailure(): void
    {
        $requestId = $this->request->getId();
        $this->bumpRequestVersionDuringFlush($this->em->getConnection(), $requestId);

        try {
            ($this->handler)(new ApprovalEscalationCheckMessage());
            self::fail('The version conflict must abort the run.');
        } catch (OptimisticLockException) {
        }

        self::assertEmailCount(0);
        self::assertNull($this->escalationMarkInDatabase(), 'The request must stay unmarked so the next run retries it.');

        // The failure is on record although the EntityManager was closed.
        self::getContainer()->get(ManagerRegistry::class)->resetManager();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $config = $em->getRepository(ScheduledJobConfig::class)->findOneBy(['name' => ApprovalEscalationCheckHandler::JOB_NAME]);
        self::assertNotNull($config);
        self::assertSame(ScheduledJobRunStatus::Failure, $config->getLastRunStatus());
        self::assertCount(0, $em->getRepository(Notification::class)->findAll(), 'No inbox entry for an escalation that was not saved.');
    }

    private function bumpRequestVersionDuringFlush(Connection $connection, ?int $requestId): void
    {
        $this->em->getEventManager()->addEventListener(Events::onFlush, new class($connection, $requestId) {
            public function __construct(private readonly Connection $connection, private readonly ?int $id)
            {
            }

            public function onFlush(): void
            {
                $this->connection->executeStatement('UPDATE leave_requests SET version = version + 1 WHERE id = ?', [$this->id]);
            }
        });
    }

    private function escalationMarkInDatabase(): ?string
    {
        $value = $this->em->getConnection()->fetchOne(
            'SELECT escalation_notified_at FROM leave_requests WHERE id = ?',
            [$this->request->getId()],
        );

        return \is_string($value) ? $value : null;
    }

    private function seed(): void
    {
        $company = new Company('Escalation GmbH');
        $this->em->persist($company);

        $location = new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);

        $admin = new User($company, 'admin@escalation.test', UserRole::Admin);
        $this->em->persist($admin);

        $employee = new Employee(
            company: $company,
            fullName: 'Jane Doe',
            employeeNumber: 'EMP-2001',
            location: $location,
            workSchedule: WorkSchedule::autoDistribute(40.0, [
                Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday,
            ]),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );
        $this->em->persist($employee);

        $urlaub = new AbsenceType(company: $company, name: 'Urlaub', deductsFromLeave: true, requiresApproval: true, color: '#3B82F6');
        $this->em->persist($urlaub);

        // Waiting since 2020: far past any escalation threshold.
        $this->request = new LeaveRequest(
            employee: $employee,
            absenceType: $urlaub,
            startDate: new \DateTimeImmutable('2099-07-06'),
            endDate: new \DateTimeImmutable('2099-07-10'),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2020-01-01 09:00:00'),
        );
        $this->em->persist($this->request);
        $this->em->flush();
    }
}
