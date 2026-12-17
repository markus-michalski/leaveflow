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

namespace App\Tests\Integration;

use App\DataFixtures\AppFixtures;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\BlackoutPeriod;
use App\Domain\Entity\Company;
use App\Domain\Entity\Department;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\LeaveRequestStatus;
use App\Domain\Enum\UserRole;
use App\Domain\ValueObject\WorkSchedule;
use App\Tests\Support\NestedArrayAccess;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TeamCalendarControllerTest extends WebTestCase
{
    use NestedArrayAccess;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Company $company;
    private Department $engineering;
    private Department $sales;
    private Employee $employee;
    private Employee $alice;
    private Employee $bob;
    private AbsenceType $urlaub;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function pageRendersForLoggedInUser(): void
    {
        $this->loginAs('employee@leaveflow.test');

        $this->client->request('GET', '/team/calendar');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Team-Kalender');
        self::assertSelectorExists('[data-testid="team-calendar"]');
        self::assertSelectorExists('[data-testid="team-calendar-filters"]');
    }

    #[Test]
    public function pageIsForbiddenForGuests(): void
    {
        $this->client->request('GET', '/team/calendar');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    #[Test]
    public function feedReturnsApprovedLeavesInRange(): void
    {
        $this->createApprovedLeave($this->alice, '2026-06-08', '2026-06-12');
        $this->createApprovedLeave($this->bob, '2026-07-01', '2026-07-05');

        $this->loginAs('employee@leaveflow.test');

        $this->client->request('GET', '/team/calendar/events.json', [
            'start' => '2026-06-01',
            'end' => '2026-06-30',
            'team' => (string) $this->engineering->getId(),
        ]);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);

        $titles = array_map(static fn (int|string $i): string => self::stringAt($payload, $i, 'title'), array_keys($payload));
        self::assertContains('Alice — Urlaub', $titles, 'June leave should appear');
        self::assertNotContains('Bob — Urlaub', $titles, 'July leave should NOT appear in June range');
    }

    #[Test]
    public function feedExcludesPendingRequests(): void
    {
        // Pending leave should not show on the team calendar.
        $pending = new LeaveRequest(
            employee: $this->alice,
            absenceType: $this->urlaub,
            startDate: new \DateTimeImmutable('2026-06-08'),
            endDate: new \DateTimeImmutable('2026-06-12'),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2026-05-01'),
        );
        $this->em->persist($pending);
        $this->em->flush();

        $this->loginAs('employee@leaveflow.test');

        $this->client->request('GET', '/team/calendar/events.json', [
            'start' => '2026-06-01',
            'end' => '2026-06-30',
            'team' => (string) $this->engineering->getId(),
        ]);

        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        self::assertSame([], $payload, 'Pending leaves must not leak into the team-calendar feed');
    }

    #[Test]
    public function feedScopesToRequestedDepartment(): void
    {
        $this->createApprovedLeave($this->alice, '2026-06-08', '2026-06-12'); // Engineering
        $charlie = $this->buildEmployee('Charlie', 'EMP-CH', $this->sales);
        $this->em->persist($charlie);
        $this->em->flush();
        $this->createApprovedLeave($charlie, '2026-06-08', '2026-06-12'); // Sales

        $this->loginAs('employee@leaveflow.test');

        $this->client->request('GET', '/team/calendar/events.json', [
            'start' => '2026-06-01',
            'end' => '2026-06-30',
            'team' => (string) $this->sales->getId(),
        ]);

        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        $titles = array_map(static fn (int|string $i): string => self::stringAt($payload, $i, 'title'), array_keys($payload));
        self::assertContains('Charlie — Urlaub', $titles);
        self::assertNotContains('Alice — Urlaub', $titles, 'Engineering leave must not leak into Sales filter');
    }

    #[Test]
    public function feedIncludesBlackoutsAsBackgroundEvents(): void
    {
        $blackout = new BlackoutPeriod(
            company: $this->company,
            startDate: new \DateTimeImmutable('2026-12-23'),
            endDate: new \DateTimeImmutable('2026-12-31'),
            reason: 'Werksferien',
            now: new \DateTimeImmutable('2026-01-01 09:00:00'),
        );
        $this->em->persist($blackout);
        $this->em->flush();

        $this->loginAs('employee@leaveflow.test');

        $this->client->request('GET', '/team/calendar/events.json', [
            'start' => '2026-12-01',
            'end' => '2026-12-31',
        ]);

        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        $blackoutEvents = array_values(array_filter($payload, static fn (mixed $e): bool => \is_array($e) && 'background' === ($e['display'] ?? null)));
        self::assertCount(1, $blackoutEvents);
        self::assertSame('Werksferien', self::valueAt($blackoutEvents, 0, 'title'));
        self::assertSame('blackout', self::valueAt($blackoutEvents, 0, 'extendedProps', 'kind'));
    }

    #[Test]
    public function feedCostsTheSameQueriesForOneOrManyLeavesOfDifferentPeopleAndTypes(): void
    {
        $this->loginAs('employee@leaveflow.test');
        $this->reloadSeedReferences();
        $this->createApprovedLeave($this->alice, '2026-06-08', '2026-06-12');
        $one = $this->countFeedQueries();
        $this->reloadSeedReferences();

        $location = $this->em->getRepository(Location::class)->findOneBy([]);
        \assert($location instanceof Location);
        foreach (['Carl', 'Dora', 'Emil'] as $i => $name) {
            $person = $this->buildEmployee($name, 'EMP-Q'.$i, $this->engineering, $location);
            $this->em->persist($person);
            $type = new AbsenceType($this->company, 'Typ '.$i, false, false, '#10B981');
            $this->em->persist($type);
            $this->em->flush();
            $request = $this->createApprovedLeave($person, '2026-06-15', '2026-06-16');
            (new \ReflectionProperty(LeaveRequest::class, 'absenceType'))->setValue($request, $type);
            $this->em->flush();
        }
        $this->em->clear();
        $many = $this->countFeedQueries();

        self::assertGreaterThan(0, $one, 'The Doctrine collector recorded no queries.');
        self::assertSame($one, $many, 'More leaves in the feed must not cost more queries.');
    }

    #[Test]
    public function feedFiltersByAbsenceType(): void
    {
        $other = new AbsenceType($this->company, 'Sonderurlaub', false, false, '#EF4444');
        $this->em->persist($other);
        $this->em->flush();
        $this->createApprovedLeave($this->alice, '2026-06-08', '2026-06-09');
        $special = $this->createApprovedLeave($this->bob, '2026-06-10', '2026-06-11');
        (new \ReflectionProperty(LeaveRequest::class, 'absenceType'))->setValue($special, $other);
        $this->em->flush();

        $this->loginAs('employee@leaveflow.test');
        $this->client->request('GET', '/team/calendar/events.json', [
            'start' => '2026-06-01',
            'end' => '2026-06-30',
            'type' => (string) $other->getId(),
        ]);

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($payload);
        $titles = array_map(static fn (int|string $i): string => self::stringAt($payload, $i, 'title'), array_keys($payload));
        self::assertSame(['Bob — Sonderurlaub'], $titles);
    }

    #[Test]
    public function feedFallsBackToDefaultRangeForUnparsableDates(): void
    {
        $this->loginAs('employee@leaveflow.test');
        $this->client->request('GET', '/team/calendar/events.json', ['start' => 'not-a-date', 'end' => 'also-not']);

        self::assertResponseIsSuccessful();
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    /**
     * Every request boots a fresh kernel, so the seed entities held by this
     * test belong to an entity manager that is gone.
     */
    private function reloadSeedReferences(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->company = $this->reference(Company::class, $this->company->getId());
        $this->engineering = $this->reference(Department::class, $this->engineering->getId());
        $this->urlaub = $this->reference(AbsenceType::class, $this->urlaub->getId());
        $this->alice = $this->reference(Employee::class, $this->alice->getId());
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function reference(string $class, ?int $id): object
    {
        $reference = $this->em->getReference($class, $id);
        self::assertInstanceOf($class, $reference);

        return $reference;
    }

    private function countFeedQueries(): int
    {
        $this->client->enableProfiler();
        $this->client->request('GET', '/team/calendar/events.json', [
            'start' => '2026-06-01',
            'end' => '2026-06-30',
            'team' => (string) $this->engineering->getId(),
        ]);
        self::assertResponseIsSuccessful();

        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    private function seed(): void
    {
        $this->company = new Company('Acme GmbH', 36);
        $this->em->persist($this->company);

        $location = new Location($this->company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $employeeUser = new User($this->company, 'employee@leaveflow.test', UserRole::Employee);
        $employeeUser->setHashedPassword($hasher->hashPassword($employeeUser, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($employeeUser);

        $this->engineering = new Department($this->company, 'Engineering');
        $this->em->persist($this->engineering);

        $this->sales = new Department($this->company, 'Sales');
        $this->em->persist($this->sales);

        $this->employee = new Employee(
            company: $this->company,
            fullName: 'Test User',
            employeeNumber: 'EMP-USER',
            location: $location,
            workSchedule: WorkSchedule::standardFullTime(),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );
        $this->employee->assignToDepartment($this->engineering);
        $this->employee->linkUser($employeeUser);
        $this->em->persist($this->employee);

        $this->alice = $this->buildEmployee('Alice', 'EMP-A', $this->engineering, $location);
        $this->em->persist($this->alice);

        $this->bob = $this->buildEmployee('Bob', 'EMP-B', $this->engineering, $location);
        $this->em->persist($this->bob);

        $this->urlaub = new AbsenceType(
            company: $this->company,
            name: 'Urlaub',
            deductsFromLeave: true,
            requiresApproval: true,
            color: '#3B82F6',
        );
        $this->em->persist($this->urlaub);

        $this->em->flush();
    }

    private function buildEmployee(
        string $name,
        string $number,
        Department $department,
        ?Location $location = null,
    ): Employee {
        if (null === $location) {
            $location = $this->em->getRepository(Location::class)->findOneBy([]);
        }
        if (!$location instanceof Location) {
            throw new \LogicException('Test seed expected at least one Location.');
        }
        $employee = new Employee(
            company: $this->company,
            fullName: $name,
            employeeNumber: $number,
            location: $location,
            workSchedule: WorkSchedule::standardFullTime(),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );
        $employee->assignToDepartment($department);

        return $employee;
    }

    private function createApprovedLeave(Employee $employee, string $start, string $end): LeaveRequest
    {
        $request = new LeaveRequest(
            employee: $employee,
            absenceType: $this->urlaub,
            startDate: new \DateTimeImmutable($start),
            endDate: new \DateTimeImmutable($end),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2026-01-01'),
        );
        // Force into Approved state — we don't want to wire the full workflow.
        $reflection = new \ReflectionProperty(LeaveRequest::class, 'status');
        $reflection->setValue($request, LeaveRequestStatus::Approved);

        $this->em->persist($request);
        $this->em->flush();

        return $request;
    }

    private function loginAs(string $email): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => $email,
            '_password' => AppFixtures::DEFAULT_PASSWORD,
        ]);
        $this->client->submit($form);
        $this->client->followRedirect();
    }
}
