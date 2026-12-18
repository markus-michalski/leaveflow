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

use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * First-run setup on an empty database: /setup creates the Company and the
 * first admin through InitialSetupService and is closed once a company
 * exists. Every test starts without any company (DAMA rolls back the rows
 * other tests create).
 */
final class SetupControllerTest extends WebTestCase
{
    private const string PASSWORD = 'correct-horse-battery';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        self::assertSame(0, $this->em->getRepository(Company::class)->count([]), 'Setup tests need an empty companies table.');
    }

    #[Test]
    public function setupCreatesTheCompanyAndAnAdminWithAHashedPassword(): void
    {
        $this->postSetup('Acme GmbH', ' Owner@Acme.TEST ', self::PASSWORD, self::PASSWORD);

        self::assertResponseRedirects('/setup/done');

        $this->em->clear();
        $companies = $this->em->getRepository(Company::class)->findAll();
        self::assertCount(1, $companies);
        self::assertSame('Acme GmbH', $companies[0]->getName());

        $users = $this->em->getRepository(User::class)->findAll();
        self::assertCount(1, $users);
        $admin = $users[0];
        self::assertSame('owner@acme.test', $admin->getEmail());
        self::assertSame(UserRole::Admin, $admin->getRole());
        self::assertSame($companies[0]->getId(), $admin->getCompany()->getId());
        self::assertTrue($admin->getAuthSource()->isLocal());
        self::assertNotSame(self::PASSWORD, $admin->getPassword());

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($admin, self::PASSWORD));
        self::assertFalse($hasher->isPasswordValid($admin, 'wrong-password-123'));

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function setupWithMismatchingPasswordsCreatesNothing(): void
    {
        $this->postSetup('Acme GmbH', 'owner@acme.test', self::PASSWORD, self::PASSWORD.'-typo');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-testid="setup-form"]');

        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(Company::class)->count([]));
        self::assertSame(0, $this->em->getRepository(User::class)->count([]));
    }

    #[Test]
    public function setupWithAnOverlongCompanyNameCreatesNothing(): void
    {
        $this->postSetup(str_repeat('a', Company::NAME_MAX_LENGTH + 1), 'owner@acme.test', self::PASSWORD, self::PASSWORD);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('div:has(> #company_name) p');

        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(Company::class)->count([]));
        self::assertSame(0, $this->em->getRepository(User::class)->count([]));
    }

    #[Test]
    public function setupIsClosedOnceACompanyExists(): void
    {
        $this->postSetup('Acme GmbH', 'owner@acme.test', self::PASSWORD, self::PASSWORD);
        self::assertResponseRedirects('/setup/done');

        $this->client->request('GET', '/setup');
        self::assertResponseRedirects('/login');

        // A second submission (the token is irrelevant: the company check
        // runs first) is turned away as well and creates nothing.
        $this->client->request('POST', '/setup', [
            '_token' => 'irrelevant',
            'company_name' => 'Intruder Ltd',
            'admin_email' => 'intruder@evil.test',
            'admin_password' => self::PASSWORD,
            'admin_password_confirm' => self::PASSWORD,
        ]);
        self::assertResponseRedirects('/login');

        $this->em->clear();
        $companies = $this->em->getRepository(Company::class)->findAll();
        self::assertCount(1, $companies);
        self::assertSame('Acme GmbH', $companies[0]->getName());
        self::assertSame(1, $this->em->getRepository(User::class)->count([]));
    }

    private function postSetup(string $companyName, string $email, string $password, string $confirm): void
    {
        $crawler = $this->client->request('GET', '/setup');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[data-testid="setup-form"] input[name="_token"]')->attr('value');
        self::assertNotNull($token);

        $this->client->request('POST', '/setup', [
            '_token' => $token,
            'company_name' => $companyName,
            'admin_email' => $email,
            'admin_password' => $password,
            'admin_password_confirm' => $confirm,
        ]);
    }
}
