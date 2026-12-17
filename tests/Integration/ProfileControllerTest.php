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

final class ProfileControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $employeeUserId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function anonymousIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/profile');

        self::assertResponseRedirects('/login');
    }

    #[Test]
    public function userWithLinkedEmployeeSeesHrDetails(): void
    {
        $this->loginAs('employee@leaveflow.test');

        $this->client->request('GET', '/profile');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="profile-email"]', 'employee@leaveflow.test');
        self::assertSelectorTextContains('[data-testid="profile-full-name"]', 'Erik Employee');
    }

    #[Test]
    public function userWithoutEmployeeSeesGracefulPlaceholder(): void
    {
        $this->loginAs('admin@leaveflow.test');

        $this->client->request('GET', '/profile');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="profile-no-employee"]');
    }

    #[Test]
    public function firstProfileVisitStoresAnIcalTokenThatLaterVisitsKeep(): void
    {
        self::assertNull($this->reloadEmployeeUser()->getIcalToken());

        $this->loginAs('employee@leaveflow.test');
        $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();

        $token = $this->reloadEmployeeUser()->getIcalToken();
        self::assertNotNull($token);
        $url = $this->client->getCrawler()->filter('[data-testid="profile-ical-personal-url"]')->attr('value');
        self::assertIsString($url);
        self::assertStringContainsString($token, $url);

        $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
        self::assertSame($token, $this->reloadEmployeeUser()->getIcalToken());
    }

    #[Test]
    public function resetIcalTokenStoresANewToken(): void
    {
        $this->loginAs('employee@leaveflow.test');
        $crawler = $this->client->request('GET', '/profile');
        $oldToken = $this->reloadEmployeeUser()->getIcalToken();
        self::assertNotNull($oldToken);

        $csrf = $crawler->filter('form[action="/profile/ical/reset"] input[name="_token"]')->attr('value');
        self::assertNotNull($csrf);
        $this->client->request('POST', '/profile/ical/reset', ['_token' => $csrf]);

        self::assertResponseRedirects('/profile');
        $newToken = $this->reloadEmployeeUser()->getIcalToken();
        self::assertNotNull($newToken);
        self::assertNotSame($oldToken, $newToken);
    }

    #[Test]
    public function resetIcalTokenRejectsAnInvalidCsrfToken(): void
    {
        $this->loginAs('employee@leaveflow.test');
        $this->client->request('GET', '/profile');
        $token = $this->reloadEmployeeUser()->getIcalToken();

        $this->client->request('POST', '/profile/ical/reset', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame($token, $this->reloadEmployeeUser()->getIcalToken());
    }

    #[Test]
    public function localeFormStoresTheChosenLocale(): void
    {
        $this->loginAs('employee@leaveflow.test');
        $this->submitLocale('en');

        self::assertResponseRedirects('/profile');
        self::assertSame('en', $this->reloadEmployeeUser()->getLocale());
    }

    #[Test]
    public function localeFormCanFallBackToTheBrowserLanguage(): void
    {
        $user = $this->reloadEmployeeUser();
        $user->setLocale('en');
        $this->em->flush();

        $this->loginAs('employee@leaveflow.test');
        $this->submitLocale(null);

        self::assertResponseRedirects('/profile');
        self::assertNull($this->reloadEmployeeUser()->getLocale());
    }

    /**
     * The locale choice includes null ("browser language"), so the form
     * renders positional option values: 0 for null, then the locales.
     */
    private function submitLocale(?string $locale): void
    {
        $crawler = $this->client->request('GET', '/profile');
        $form = $crawler->filter('[data-testid="profile-locale"] form')->form();
        $name = $form->getName();

        $value = 0;
        if (null !== $locale) {
            $index = array_search($locale, User::ALLOWED_LOCALES, true);
            self::assertIsInt($index);
            $value = $index + 1;
        }

        $this->client->submit($form, [$name.'[locale]' => (string) $value]);
    }

    private function reloadEmployeeUser(): User
    {
        // Read through the entity manager: a repository fetched across client
        // requests can stay bound to an earlier kernel's identity map.
        $this->em->clear();
        $user = $this->em->find(User::class, $this->employeeUserId);
        self::assertNotNull($user);

        return $user;
    }

    private function seed(): void
    {
        $company = new Company('Acme GmbH', 36);
        $this->em->persist($company);

        $hq = new Location($company, 'HQ', 'DE', 'DE-BY', 'München');
        $this->em->persist($hq);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $admin = new User($company, 'admin@leaveflow.test', UserRole::Admin);
        $admin->setHashedPassword($hasher->hashPassword($admin, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($admin);

        $employeeUser = new User($company, 'employee@leaveflow.test', UserRole::Employee);
        $employeeUser->setHashedPassword($hasher->hashPassword($employeeUser, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($employeeUser);

        $this->em->persist(new Employee(
            $company,
            'Erik Employee',
            'EMP-0002',
            $hq,
            WorkSchedule::standardFullTime(),
            new \DateTimeImmutable('2025-03-01'),
            $employeeUser,
        ));

        $this->em->flush();

        $id = $employeeUser->getId();
        self::assertNotNull($id);
        $this->employeeUserId = $id;
    }

    private function loginAs(string $email): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => $email,
            '_password' => AppFixtures::DEFAULT_PASSWORD,
        ]);
        $this->client->submit($form);
        // Follow every redirect — admins now hop /login → / → /admin/statistics
        // so a single followRedirect would leave us on a 302 response.
        while ($this->client->getResponse()->isRedirection()) {
            $this->client->followRedirect();
        }

        if (Response::HTTP_OK !== $this->client->getResponse()->getStatusCode()) {
            throw new \RuntimeException('Login failed for '.$email);
        }
    }
}
