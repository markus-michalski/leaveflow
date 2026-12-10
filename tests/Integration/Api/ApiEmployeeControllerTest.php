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
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\ORM\EntityManagerInterface;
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
