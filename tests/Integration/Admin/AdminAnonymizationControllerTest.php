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

namespace App\Tests\Integration\Admin;

use App\DataFixtures\AppFixtures;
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
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * POST /admin/anonymization/{id}/anonymize runs the anonymization in its own
 * transaction. "Due" means exit date + the company's retention period
 * (36 months here) has passed at the clock's now.
 */
final class AdminAnonymizationControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Company $company;
    private Location $location;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function anonymizeCommitsTheDueEmployeeAndLeavesTheNotDueOneUntouched(): void
    {
        // Left 2020-01-31: due since 2023-01-31.
        $due = $this->makeLeaver('Dora Due', 'EMP-DUE', 'dora@acme.test', '2020-01-31');
        // Left 2025-12-31: due only from 2028-12-31.
        $notDue = $this->makeLeaver('Nils Notdue', 'EMP-NOT', 'nils@acme.test', '2025-12-31');
        $this->em->flush();
        $dueId = $this->idOf($due);
        $notDueId = $this->idOf($notDue);
        $dueUserId = $this->idOf($due->getUser());
        $notDueUserId = $this->idOf($notDue->getUser());

        $this->loginAs('admin@leaveflow.test');

        // The index lists (and renders the CSRF tokens for) due employees only,
        // so the tokens are collected at a date where both are due.
        self::mockTime('2040-01-01 08:00:00');
        $crawler = $this->client->request('GET', '/admin/anonymization');
        self::assertResponseIsSuccessful();
        $dueToken = $this->anonymizeToken($crawler, $dueId);
        $notDueToken = $this->anonymizeToken($crawler, $notDueId);

        self::mockTime('2026-06-01 10:30:00');

        $this->client->request('POST', '/admin/anonymization/'.$dueId.'/anonymize', ['_token' => $dueToken]);
        self::assertResponseRedirects('/admin/anonymization');

        $this->client->request('POST', '/admin/anonymization/'.$notDueId.'/anonymize', ['_token' => $notDueToken]);
        self::assertResponseRedirects('/admin/anonymization');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Nils Notdue');
        self::assertSelectorTextContains('body', 'cannot be anonymized yet');

        $this->em->clear();

        $dueReloaded = $this->em->find(Employee::class, $dueId);
        self::assertNotNull($dueReloaded);
        self::assertTrue($dueReloaded->isAnonymized());
        self::assertSame('Ehemaliger Mitarbeiter #'.$dueId, $dueReloaded->getFullName());
        // anonymized_at is a DATE column: the clock's day is what is stored.
        self::assertSame('2026-06-01', $dueReloaded->getAnonymizedAt()?->format('Y-m-d'));
        $dueUser = $this->em->find(User::class, $dueUserId);
        self::assertNotNull($dueUser);
        self::assertSame('anonymized-'.$dueUserId.'@leaveflow.local', $dueUser->getEmail());
        self::assertFalse($dueUser->isActive());
        self::assertNull($dueUser->getPassword());

        $notDueReloaded = $this->em->find(Employee::class, $notDueId);
        self::assertNotNull($notDueReloaded);
        self::assertFalse($notDueReloaded->isAnonymized());
        self::assertSame('Nils Notdue', $notDueReloaded->getFullName());
        $notDueUser = $this->em->find(User::class, $notDueUserId);
        self::assertNotNull($notDueUser);
        self::assertSame('nils@acme.test', $notDueUser->getEmail());
        self::assertTrue($notDueUser->isActive());
        self::assertNotNull($notDueUser->getPassword());
    }

    #[Test]
    public function anonymizeRejectsAnInvalidCsrfToken(): void
    {
        $due = $this->makeLeaver('Dora Due', 'EMP-DUE', 'dora@acme.test', '2020-01-31');
        $this->em->flush();
        $dueId = $this->idOf($due);

        $this->loginAs('admin@leaveflow.test');
        $this->client->request('POST', '/admin/anonymization/'.$dueId.'/anonymize', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->em->clear();
        $reloaded = $this->em->find(Employee::class, $dueId);
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isAnonymized());
    }

    private function anonymizeToken(Crawler $crawler, int $employeeId): string
    {
        $token = $crawler
            ->filter('form[action="/admin/anonymization/'.$employeeId.'/anonymize"] input[name="_token"]')
            ->attr('value');
        self::assertNotNull($token, 'No anonymize form for employee #'.$employeeId);

        return $token;
    }

    private function idOf(Employee|User|null $entity): int
    {
        self::assertNotNull($entity);
        $id = $entity->getId();
        self::assertNotNull($id);

        return $id;
    }

    private function makeLeaver(string $name, string $number, string $email, string $leftAt): Employee
    {
        $user = $this->makeUser($email, UserRole::Employee);
        $employee = new Employee(
            $this->company,
            $name,
            $number,
            $this->location,
            WorkSchedule::standardFullTime(),
            new \DateTimeImmutable('2015-01-01'),
            $user,
            new \DateTimeImmutable($leftAt),
        );
        $this->em->persist($employee);

        return $employee;
    }

    private function makeUser(string $email, UserRole $role): User
    {
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User($this->company, $email, $role);
        $user->setHashedPassword($hasher->hashPassword($user, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($user);

        return $user;
    }

    private function seed(): void
    {
        $this->company = new Company('Acme GmbH', 36);
        $this->em->persist($this->company);

        $this->location = new Location($this->company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($this->location);

        $this->makeUser('admin@leaveflow.test', UserRole::Admin);

        $this->em->flush();
    }

    private function loginAs(string $email): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => $email,
            '_password' => AppFixtures::DEFAULT_PASSWORD,
        ]);
        $this->client->submit($form);
        while ($this->client->getResponse()->isRedirection()) {
            $this->client->followRedirect();
        }
    }
}
