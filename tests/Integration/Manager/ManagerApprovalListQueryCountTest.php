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

namespace App\Tests\Integration\Manager;

use App\DataFixtures\AppFixtures;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\Company;
use App\Domain\Entity\Department;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\LeaveDayStatus;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\UserRole;
use App\Domain\Enum\Weekday;
use App\Domain\ValueObject\LeaveBreakdown;
use App\Domain\ValueObject\LeaveDay;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The approval list must load in a constant number of queries, however many
 * requests it shows. Every request comes from its own employee with its own
 * absence type, so a list that loads them one by one costs more queries the
 * longer it gets.
 */
final class ManagerApprovalListQueryCountTest extends WebTestCase
{
    private KernelBrowser $client;
    private int $typeCounter = 0;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $em = $this->em();

        $company = new Company('Acme GmbH', 30);
        $em->persist($company);
        $location = new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $em->persist($location);

        $admin = new User($company, 'admin@acme.test', UserRole::Admin);
        $this->setPassword($admin);
        $em->persist($admin);

        // Two teams with the same structure: one request vs. four requests.
        $this->seedTeam($company, $location, 'small', 1);
        $this->seedTeam($company, $location, 'large', 4);

        $em->flush();
        $em->clear();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filters(): iterable
    {
        yield 'open' => [''];
        yield 'all' => ['?filter=all'];
    }

    #[Test]
    #[DataProvider('filters')]
    public function leadListCostsTheSameQueriesForOneOrFourRequests(string $query): void
    {
        [$smallQueries, $smallRows] = $this->measure('lead-small@acme.test', $query);
        [$largeQueries, $largeRows] = $this->measure('lead-large@acme.test', $query);

        self::assertSame(1, $smallRows);
        self::assertSame(4, $largeRows);
        self::assertGreaterThan(0, $smallQueries, 'The Doctrine collector recorded no queries.');
        self::assertSame($smallQueries, $largeQueries, 'More requests on the list must not cost more queries.');
    }

    #[Test]
    #[DataProvider('filters')]
    public function adminListCostsTheSameQueriesWhenMoreRequestsArrive(string $query): void
    {
        [$before, $rowsBefore] = $this->measure('admin@acme.test', $query);

        $this->addRequestsToTeam('large', 3);

        [$after, $rowsAfter] = $this->measure('admin@acme.test', $query);

        self::assertSame(5, $rowsBefore);
        self::assertSame(8, $rowsAfter);
        self::assertGreaterThan(0, $before, 'The Doctrine collector recorded no queries.');
        self::assertSame($before, $after, 'More requests on the list must not cost more queries.');
    }

    /**
     * @return array{int, int} number of queries and number of rows shown
     */
    private function measure(string $email, string $query): array
    {
        $this->client->restart();
        $this->loginAs($email);

        $this->client->enableProfiler();
        $this->client->request('GET', '/manager/approvals'.$query);
        self::assertResponseIsSuccessful();

        $profile = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $rows = $this->client->getCrawler()->filter('[data-testid^="manager-approval-row-"]')->count();

        return [$collector->getQueryCount(), $rows];
    }

    private function seedTeam(Company $company, Location $location, string $key, int $requests): void
    {
        $em = $this->em();

        $leadUser = new User($company, 'lead-'.$key.'@acme.test', UserRole::Manager);
        $this->setPassword($leadUser);
        $em->persist($leadUser);

        $lead = $this->employee($company, $location, 'Lead '.$key, 'LEAD-'.$key, $leadUser);
        $department = new Department($company, 'Team '.$key, lead: $lead);
        $em->persist($department);
        $lead->assignToDepartment($department);

        $this->addMembersWithRequests($company, $location, $department, $key, $requests);
    }

    /**
     * Adds requests through the container of the kernel that served the last
     * request, so the next request starts with an empty identity map.
     */
    private function addRequestsToTeam(string $key, int $requests): void
    {
        $em = $this->em();
        $department = $em->getRepository(Department::class)->findOneBy(['name' => 'Team '.$key]);
        self::assertInstanceOf(Department::class, $department);
        $company = $department->getCompany();
        $location = $em->getRepository(Location::class)->findOneBy(['company' => $company]);
        self::assertInstanceOf(Location::class, $location);

        $this->addMembersWithRequests($company, $location, $department, $key.'-more', $requests);

        $em->flush();
        $em->clear();
    }

    private function addMembersWithRequests(Company $company, Location $location, Department $department, string $key, int $requests): void
    {
        $em = $this->em();

        for ($i = 1; $i <= $requests; ++$i) {
            $member = $this->employee($company, $location, \sprintf('Member %s %d', $key, $i), \sprintf('M-%s-%d', $key, $i));
            $member->assignToDepartment($department);

            $type = new AbsenceType($company, 'Type '.++$this->typeCounter, true, true, '#3B82F6');
            $em->persist($type);

            $day = new \DateTimeImmutable('2099-07-06');
            $request = new LeaveRequest(
                employee: $member,
                absenceType: $type,
                startDate: $day,
                endDate: $day,
                dayType: LeaveDayType::FullDay,
                requestedAt: new \DateTimeImmutable('2099-04-01 09:00:00'),
            );
            $request->applyBreakdown(new LeaveBreakdown([new LeaveDay($day, 8.0, LeaveDayStatus::Working)]));
            $em->persist($request);
        }
    }

    private function employee(Company $company, Location $location, string $name, string $number, ?User $user = null): Employee
    {
        $employee = new Employee(
            company: $company,
            fullName: $name,
            employeeNumber: $number,
            location: $location,
            workSchedule: WorkSchedule::autoDistribute(40.0, [
                Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday,
            ]),
            joinedAt: new \DateTimeImmutable('2020-01-01'),
            user: $user,
        );
        $this->em()->persist($employee);

        return $employee;
    }

    private function setPassword(User $user): void
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setHashedPassword($hasher->hashPassword($user, AppFixtures::DEFAULT_PASSWORD));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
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
