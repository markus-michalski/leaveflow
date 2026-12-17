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

namespace App\Tests\Integration\Api;

use App\Application\Api\ApiTokenManagerInterface;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\LeaveEntitlementRepository;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class ApiEmployeeControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    #[Test]
    public function deletePersistsExitAndDeactivatesLinkedUser(): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken();

        $this->client->request(
            'DELETE',
            '/api/v1/employees/'.$employeeId,
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$rawToken],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        // Re-read from the database to prove the change was flushed, not merely
        // applied to the managed entities held in the Unit of Work.
        $this->em->clear();

        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertNotNull($employee->getLeftAt(), 'Exit date must be persisted to the database.');

        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertFalse($user->isActive(), 'The linked user account must be deactivated.');
    }

    #[Test]
    public function deleteWithAnExitDateExitsTheEmployeeAtMidnightOfThatDay(): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken();

        $this->client->request(
            'DELETE',
            '/api/v1/employees/'.$employeeId.'?exitDate=2026-06-30',
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$rawToken],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        // Not cleared on purpose: the managed entity still holds the value the
        // controller handed over; the database column keeps only the date.
        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertSame('2026-06-30 00:00:00', $employee->getLeftAt()?->format('Y-m-d H:i:s'));

        $this->em->clear();

        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertSame('2026-06-30', $employee->getLeftAt()?->format('Y-m-d'));

        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertFalse($user->isActive());
    }

    #[Test]
    public function deletePersistsNothingWhenTheExitFailsMidway(): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken();

        // The balance is read after the exit date is set and the user is
        // deactivated, so failing here leaves both changes pending.
        $repository = $this->createStub(LeaveEntitlementRepository::class);
        $repository->method('findByEmployeeAndYear')->willThrowException(new \RuntimeException('boom'));
        self::getContainer()->set(LeaveEntitlementRepository::class, $repository);

        $this->client->request(
            'DELETE',
            '/api/v1/employees/'.$employeeId,
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$rawToken],
        );

        self::assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        self::assertJsonStringEqualsJsonString(
            '{"error":true,"message":"An unexpected error occurred."}',
            (string) $this->client->getResponse()->getContent(),
        );

        // The failed transaction closed the entity manager.
        $registry = self::getContainer()->get(ManagerRegistry::class);
        $registry->resetManager();
        $em = $registry->getManager();

        $employee = $em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertNull($employee->getLeftAt());

        $user = $em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue($user->isActive());
    }

    /**
     * @return array{int, int, string}
     */
    private function seedEmployeeWithToken(): array
    {
        $company = new Company('Acme GmbH', 36);
        $this->em->persist($company);

        $location = new Location($company, 'HQ', 'DE', 'DE-BY', 'München');
        $this->em->persist($location);

        $user = new User($company, 'leaver@leaveflow.test', UserRole::Employee);
        $this->em->persist($user);

        $employee = new Employee(
            $company,
            'Erik Exit',
            'EMP-EXIT-001',
            $location,
            WorkSchedule::standardFullTime(),
            new \DateTimeImmutable('2024-01-01'),
            $user,
        );
        $this->em->persist($employee);
        $this->em->flush();

        $tokenManager = self::getContainer()->get(ApiTokenManagerInterface::class);
        $rawToken = $tokenManager->create($company, 'integration-test')['rawToken'];

        return [(int) $employee->getId(), (int) $user->getId(), $rawToken];
    }
}
