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
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedExitDates(): iterable
    {
        yield 'other format' => ['exitDate=31.12.2026'];
        yield 'overflowing day' => ['exitDate=2026-02-30'];
        yield 'unpadded month' => ['exitDate=2026-6-30'];
        yield 'trailing text' => ['exitDate=2026-06-30x'];
        yield 'empty value' => ['exitDate='];
        yield 'list' => ['exitDate[]=2026-06-30'];
        yield 'before the join date' => ['exitDate=2023-12-31'];
    }

    #[Test]
    #[DataProvider('rejectedExitDates')]
    public function deleteWithAnUnusableExitDateIsRejectedAndChangesNothing(string $query): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken();

        $this->api('DELETE', '/api/v1/employees/'.$employeeId.'?'.$query, $rawToken);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->em->clear();

        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertNull($employee->getLeftAt());

        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue($user->isActive());
    }

    #[Test]
    public function deleteAcceptsTheJoinDateAsExitDate(): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken();

        $this->api('DELETE', '/api/v1/employees/'.$employeeId.'?exitDate=2024-01-01', $rawToken);

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $this->em->clear();

        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertSame('2024-01-01', $employee->getLeftAt()?->format('Y-m-d'));

        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertFalse($user->isActive());
    }

    #[Test]
    public function deleteWithoutExitDateBeforeTheJoinDateIsRejectedAndChangesNothing(): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken('2999-01-01');

        $this->api('DELETE', '/api/v1/employees/'.$employeeId, $rawToken);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->em->clear();

        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertNull($employee->getLeftAt());

        $user = $this->em->getRepository(User::class)->find($userId);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue($user->isActive());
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

    #[Test]
    public function listReturnsTheEmployeesOfTheTokensCompany(): void
    {
        [$employeeId, , $rawToken] = $this->seedEmployeeWithToken();
        $this->seedForeignEmployee();

        $data = $this->api('GET', '/api/v1/employees', $rawToken);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $data);
        self::assertIsArray($data[0]);
        self::assertSame($employeeId, $data[0]['id']);
        self::assertSame('EMP-EXIT-001', $data[0]['employeeNumber']);
    }

    #[Test]
    public function showReturnsOneEmployee(): void
    {
        [$employeeId, $userId, $rawToken] = $this->seedEmployeeWithToken();

        $data = $this->api('GET', '/api/v1/employees/'.$employeeId, $rawToken);

        self::assertResponseIsSuccessful();
        self::assertSame('Erik Exit', $data['name']);
        self::assertSame('leaver@leaveflow.test', $data['email']);
        self::assertSame($userId, $data['userId']);
        self::assertNull($data['leftAt']);
    }

    #[Test]
    public function showOfAnotherCompanysEmployeeIsNotFound(): void
    {
        [, , $rawToken] = $this->seedEmployeeWithToken();
        $foreignId = $this->seedForeignEmployee();

        $this->api('GET', '/api/v1/employees/'.$foreignId, $rawToken);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[Test]
    public function showOfAnUnknownEmployeeIsNotFound(): void
    {
        [, , $rawToken] = $this->seedEmployeeWithToken();

        $this->api('GET', '/api/v1/employees/999999', $rawToken);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[Test]
    public function requestWithoutTokenIsUnauthorized(): void
    {
        $this->seedEmployeeWithToken();

        $this->client->request('GET', '/api/v1/employees');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    #[Test]
    public function createAddsAnEmployeeWithAUserAccount(): void
    {
        [$employeeId, , $rawToken] = $this->seedEmployeeWithToken();
        $locationId = $this->locationIdOf($employeeId);

        $data = $this->api('POST', '/api/v1/employees', $rawToken, [
            'name' => 'Nora New',
            'email' => 'nora@leaveflow.test',
            'employeeNumber' => 'EMP-NEW-001',
            'locationId' => $locationId,
            'joinedAt' => '2026-01-01',
            'weeklyHours' => 30.0,
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame('Nora New', $data['name']);
        self::assertSame('nora@leaveflow.test', $data['email']);
        self::assertEqualsWithDelta(30.0, $data['weeklyHours'], 0.001);
        self::assertIsInt($data['userId']);
        self::assertInstanceOf(Employee::class, $this->em->getRepository(Employee::class)->find($data['id']));
    }

    #[Test]
    public function createWithAnInvalidPayloadIsRejected(): void
    {
        [, , $rawToken] = $this->seedEmployeeWithToken();

        $this->api('POST', '/api/v1/employees', $rawToken, [
            'name' => '',
            'email' => 'not-an-email',
            'employeeNumber' => 'EMP-NEW-001',
            'locationId' => 1,
            'joinedAt' => 'yesterday',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Test]
    public function createWithATakenEmployeeNumberIsRejected(): void
    {
        [$employeeId, , $rawToken] = $this->seedEmployeeWithToken();

        $this->api('POST', '/api/v1/employees', $rawToken, [
            'name' => 'Nora New',
            'email' => 'nora@leaveflow.test',
            'employeeNumber' => 'EMP-EXIT-001',
            'locationId' => $this->locationIdOf($employeeId),
            'joinedAt' => '2026-01-01',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    #[Test]
    public function updateChangesOnlyTheGivenFields(): void
    {
        [$employeeId, , $rawToken] = $this->seedEmployeeWithToken();

        $data = $this->api('PATCH', '/api/v1/employees/'.$employeeId, $rawToken, ['name' => 'Erik Renamed']);

        self::assertResponseIsSuccessful();
        self::assertSame('Erik Renamed', $data['name']);
        self::assertSame('EMP-EXIT-001', $data['employeeNumber']);

        $this->em->clear();
        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);
        self::assertSame('Erik Renamed', $employee->getFullName());
    }

    #[Test]
    public function updateWithAnUnknownLocationIsNotFound(): void
    {
        [$employeeId, , $rawToken] = $this->seedEmployeeWithToken();

        $this->api('PATCH', '/api/v1/employees/'.$employeeId, $rawToken, ['locationId' => 999999]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @param array<string, mixed>|null $payload
     *
     * @return array<mixed>
     */
    private function api(string $method, string $uri, string $rawToken, ?array $payload = null): array
    {
        $this->client->request(
            $method,
            $uri,
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$rawToken,
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
            ],
            content: null === $payload ? null : json_encode($payload, \JSON_THROW_ON_ERROR),
        );

        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function locationIdOf(int $employeeId): int
    {
        $employee = $this->em->getRepository(Employee::class)->find($employeeId);
        self::assertInstanceOf(Employee::class, $employee);

        return (int) $employee->getLocation()->getId();
    }

    private function seedForeignEmployee(): int
    {
        $other = new Company('Other GmbH', 36);
        $this->em->persist($other);
        $location = new Location($other, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);
        $employee = new Employee($other, 'Fiona Foreign', 'EMP-FOREIGN', $location, WorkSchedule::standardFullTime(), new \DateTimeImmutable('2024-01-01'));
        $this->em->persist($employee);
        $this->em->flush();

        return (int) $employee->getId();
    }

    /**
     * @return array{int, int, string}
     */
    private function seedEmployeeWithToken(string $joinedAt = '2024-01-01'): array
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
            new \DateTimeImmutable($joinedAt),
            $user,
        );
        $this->em->persist($employee);
        $this->em->flush();

        $tokenManager = self::getContainer()->get(ApiTokenManagerInterface::class);
        $rawToken = $tokenManager->create($company, 'integration-test')['rawToken'];

        return [(int) $employee->getId(), (int) $user->getId(), $rawToken];
    }
}
