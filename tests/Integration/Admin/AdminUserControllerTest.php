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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Phase 9 issues #3 (filter + search) and #4 (pagination) for /admin/users.
 *
 * Pinned behaviors:
 * - status filter narrows to active or inactive
 * - search matches both User.email and Employee.fullName
 * - pagination kicks in past 25 rows; out-of-range page numbers clamp
 * - URL params compose so links / shares work as expected
 * - invite, edit, activation toggle and 2FA reset are written to the
 *   database (checked after clearing the entity manager)
 */
final class AdminUserControllerTest extends WebTestCase
{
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
    public function indexRendersUsers(): void
    {
        $alice = $this->makeUser('alice@acme.test', UserRole::Employee);
        $bob = $this->makeUser('bob@acme.test', UserRole::Employee);
        $this->em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="user-row-'.$alice->getId().'"]');
        self::assertSelectorExists('[data-testid="user-row-'.$bob->getId().'"]');
    }

    #[Test]
    public function statusFilterActiveExcludesDeactivatedUsers(): void
    {
        $active = $this->makeUser('active-user@acme.test', UserRole::Employee);
        $deactivated = $this->makeUser('deactivated-user@acme.test', UserRole::Employee);
        $deactivated->deactivate();
        $this->em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users?status=active');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="user-row-'.$active->getId().'"]');
        self::assertSelectorNotExists('[data-testid="user-row-'.$deactivated->getId().'"]');
    }

    #[Test]
    public function statusFilterInactiveExcludesActiveUsers(): void
    {
        $active = $this->makeUser('active-user@acme.test', UserRole::Employee);
        $deactivated = $this->makeUser('deactivated-user@acme.test', UserRole::Employee);
        $deactivated->deactivate();
        $this->em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users?status=inactive');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="user-row-'.$deactivated->getId().'"]');
        self::assertSelectorNotExists('[data-testid="user-row-'.$active->getId().'"]');
    }

    #[Test]
    public function searchMatchesEmailSubstring(): void
    {
        $jane = $this->makeUser('jane.doe@acme.test', UserRole::Employee);
        $bob = $this->makeUser('bob.builder@acme.test', UserRole::Employee);
        $this->em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users?q=jane');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="user-row-'.$jane->getId().'"]');
        self::assertSelectorNotExists('[data-testid="user-row-'.$bob->getId().'"]');
    }

    #[Test]
    public function searchMatchesEmployeeFullName(): void
    {
        // Employee with fullName "Jane Doe", but email doesn't contain "jane" —
        // the join lets the search find them by name.
        $jane = $this->makeUser('xyz@acme.test', UserRole::Employee);
        $this->em->persist(new Employee(
            $this->company,
            'Jane Doe',
            'EMP-J001',
            $this->location,
            WorkSchedule::standardFullTime(),
            new \DateTimeImmutable('2024-01-01'),
            $jane,
        ));
        $this->em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users?q=jane');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="user-row-'.$jane->getId().'"]');
    }

    #[Test]
    public function searchIsCaseInsensitive(): void
    {
        $alice = $this->makeUser('alice.SMITH@acme.test', UserRole::Employee);
        $this->em->flush();

        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users?q=SMITH');

        self::assertResponseIsSuccessful();
        // User entity normalizes email to lowercase on construction; search needle
        // is also lower-cased before LIKE — both halves of the comparison agree.
        self::assertSelectorExists('[data-testid="user-row-'.$alice->getId().'"]');
    }

    #[Test]
    public function pagedListShowsAtMost25UsersPerPage(): void
    {
        $createdIds = [];
        // Add admin + 30 others = 31 total, exceeds 25/page.
        for ($i = 1; $i <= 30; ++$i) {
            $u = $this->makeUser(\sprintf('user%02d@acme.test', $i), UserRole::Employee);
            $createdIds[] = $u->getId();
        }
        $this->em->flush();

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/users');

        self::assertResponseIsSuccessful();
        $rowCount = $crawler->filter('[data-testid^="user-row-"]')->count();
        // Default page = 1, 25 results.
        self::assertSame(25, $rowCount);
        self::assertSelectorExists('[data-testid="pagination"]');
    }

    #[Test]
    public function paginationSecondPageReturnsRemainingUsers(): void
    {
        for ($i = 1; $i <= 30; ++$i) {
            $this->makeUser(\sprintf('user%02d@acme.test', $i), UserRole::Employee);
        }
        $this->em->flush();

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/users?page=2');

        self::assertResponseIsSuccessful();
        // 31 total (30 created + admin), 25 on page 1, 6 on page 2.
        $rowCount = $crawler->filter('[data-testid^="user-row-"]')->count();
        self::assertSame(6, $rowCount);
    }

    #[Test]
    public function paginationOutOfRangePageClampsToLastPage(): void
    {
        for ($i = 1; $i <= 30; ++$i) {
            $this->makeUser(\sprintf('user%02d@acme.test', $i), UserRole::Employee);
        }
        $this->em->flush();

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/users?page=99');

        self::assertResponseIsSuccessful();
        // Should clamp to last page (page 2 with 6 rows), not return 404.
        $rowCount = $crawler->filter('[data-testid^="user-row-"]')->count();
        self::assertSame(6, $rowCount);
    }

    #[Test]
    public function emptyResultShowsEmptyState(): void
    {
        $this->loginAsAdmin();
        $this->client->request('GET', '/admin/users?q=xyz-nothing-matches');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="admin-users-empty"]');
    }

    #[Test]
    public function inviteCreatesALocalUserWithRoleAndLocaleAndSendsTheInvitation(): void
    {
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->filter('form[data-testid="admin-user-form"]')->form();
        $name = $form->getName();

        $this->client->submit($form, [
            $name.'[email]' => 'New.Hire@Acme.test',
            $name.'[role]' => UserRole::Manager->value,
            $name.'[locale]' => $this->localeChoiceValue('en'),
        ]);

        self::assertResponseRedirects('/admin/users');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'to', 'new.hire@acme.test');

        $this->em->clear();
        $invited = $this->em->getRepository(User::class)->findOneBy(['email' => 'new.hire@acme.test']);
        self::assertNotNull($invited);
        self::assertSame(UserRole::Manager, $invited->getRole());
        self::assertSame('en', $invited->getLocale());
        self::assertTrue($invited->getAuthSource()->isLocal());
        self::assertTrue($invited->isActive());
        // The invitee sets the password through the link in the mail.
        self::assertNull($invited->getPassword());
        self::assertSame($this->company->getId(), $invited->getCompany()->getId());
    }

    #[Test]
    public function editSavesRoleAndLocale(): void
    {
        $user = $this->makeUser('carla@acme.test', UserRole::Employee);
        $this->em->flush();
        $id = $user->getId();

        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/users/'.$id.'/edit');
        $form = $crawler->filter('form[data-testid="admin-user-form"]')->form();
        $name = $form->getName();

        $this->client->submit($form, [
            $name.'[role]' => UserRole::Manager->value,
            $name.'[locale]' => $this->localeChoiceValue('en'),
        ]);

        self::assertResponseRedirects('/admin/users');

        $this->em->clear();
        $reloaded = $this->em->find(User::class, $id);
        self::assertNotNull($reloaded);
        self::assertSame(UserRole::Manager, $reloaded->getRole());
        self::assertSame('en', $reloaded->getLocale());
    }

    #[Test]
    public function toggleActiveDeactivatesAndReactivatesTheAccount(): void
    {
        $user = $this->makeUser('dave@acme.test', UserRole::Employee);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);

        $this->loginAsAdmin();

        $this->postUserAction($id, 'toggle-active');
        self::assertResponseRedirects('/admin/users');
        $this->em->clear();
        self::assertFalse($this->reloadUser($id)->isActive());

        $this->postUserAction($id, 'toggle-active');
        self::assertResponseRedirects('/admin/users');
        $this->em->clear();
        self::assertTrue($this->reloadUser($id)->isActive());
    }

    #[Test]
    public function reset2faSwitchesTotpOffForTheUser(): void
    {
        $user = $this->makeUser('eve@acme.test', UserRole::Employee);
        $user->enableTotp('JBSWY3DPEHPK3PXP', [hash('sha256', 'backup-1')]);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);

        $this->loginAsAdmin();
        $this->postUserAction($id, '2fa-reset');

        self::assertResponseRedirects('/admin/users');
        $this->em->clear();
        $reloaded = $this->reloadUser($id);
        self::assertFalse($reloaded->isTotpEnabled());
        self::assertNull($reloaded->getTotpSecret());
        self::assertSame([], $reloaded->getBackupCodes());
    }

    #[Test]
    public function toggleActiveRejectsAnInvalidCsrfToken(): void
    {
        $user = $this->makeUser('frank@acme.test', UserRole::Employee);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);

        $this->loginAsAdmin();
        $this->client->request('POST', '/admin/users/'.$id.'/toggle-active', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->em->clear();
        self::assertTrue($this->reloadUser($id)->isActive());
    }

    #[Test]
    public function sendResetQueuesAnInvitationMailForTheUser(): void
    {
        $user = $this->makeUser('gina@acme.test', UserRole::Employee);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);

        $this->loginAsAdmin();
        $this->postUserAction($id, 'send-reset');

        self::assertResponseRedirects('/admin/users');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'to', 'gina@acme.test');
    }

    #[Test]
    public function sendResetRejectsAnInvalidCsrfToken(): void
    {
        $user = $this->makeUser('hank@acme.test', UserRole::Employee);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);

        $this->loginAsAdmin();
        $this->client->request('POST', '/admin/users/'.$id.'/send-reset', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertEmailCount(0);
    }

    #[Test]
    public function reset2faRejectsAnInvalidCsrfToken(): void
    {
        $user = $this->makeUser('ida@acme.test', UserRole::Employee);
        $user->enableTotp('JBSWY3DPEHPK3PXP', [hash('sha256', 'backup-1')]);
        $this->em->flush();
        $id = $user->getId();
        self::assertNotNull($id);

        $this->loginAsAdmin();
        $this->client->request('POST', '/admin/users/'.$id.'/2fa-reset', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->em->clear();
        self::assertTrue($this->reloadUser($id)->isTotpEnabled());
    }

    /**
     * Posts the per-row form of the user list, with the session-backed CSRF
     * token rendered there.
     */
    private function postUserAction(int $id, string $action): void
    {
        $crawler = $this->client->request('GET', '/admin/users?q='.urlencode($this->reloadUser($id)->getEmail()));
        $path = '/admin/users/'.$id.'/'.$action;
        $token = $crawler->filter('form[action="'.$path.'"] input[name="_token"]')->attr('value');
        self::assertNotNull($token, 'No form posting to '.$path);

        $this->client->request('POST', $path, ['_token' => $token]);
    }

    /**
     * The locale choice includes null ("browser language"), so the form
     * renders positional option values: 0 for null, then the locales.
     */
    private function localeChoiceValue(string $locale): string
    {
        $index = array_search($locale, User::ALLOWED_LOCALES, true);
        self::assertIsInt($index);

        return (string) ($index + 1);
    }

    private function reloadUser(int $id): User
    {
        $user = $this->em->find(User::class, $id);
        self::assertNotNull($user);

        return $user;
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

    private function loginAsAdmin(): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => 'admin@leaveflow.test',
            '_password' => AppFixtures::DEFAULT_PASSWORD,
        ]);
        $this->client->submit($form);
        $this->client->followRedirect();
    }
}
