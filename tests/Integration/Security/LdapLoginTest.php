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

namespace App\Tests\Integration\Security;

use App\Application\Security\EncryptionServiceInterface;
use App\DataFixtures\AppFixtures;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\AuthSource;
use App\Domain\Enum\UserRole;
use App\Infrastructure\Security\LdapAuthenticator;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Login through the login form against a real OpenLDAP server: the dev stack's
 * `openldap` service locally, the `openldap` service in CI. The test adds its
 * own directory entry with a random password and removes it afterwards, so it
 * needs the admin bind from LDAP_ADMIN_DN / LDAP_ADMIN_PASSWORD.
 */
#[CoversClass(LdapAuthenticator::class)]
final class LdapLoginTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Ldap $directory;
    private bool $entryCreated = false;
    private string $uid;
    private string $userDn;
    private string $password;

    protected function setUp(): void
    {
        $adminDn = $this->env('LDAP_ADMIN_DN');
        $adminPassword = $this->env('LDAP_ADMIN_PASSWORD');
        if (null === $adminDn || null === $adminPassword) {
            self::markTestSkipped('LDAP_ADMIN_DN and LDAP_ADMIN_PASSWORD are not set (dev stack or CI provide them).');
        }

        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->uid = 'lf-test-'.bin2hex(random_bytes(4));
        $this->userDn = \sprintf('uid=%s,%s', $this->uid, $this->baseDn());
        $this->password = bin2hex(random_bytes(12));

        $this->directory = Ldap::create('ext_ldap', ['connection_string' => $this->connectionString()]);
        $this->directory->bind($adminDn, $adminPassword);
        $entry = new Entry($this->userDn, [
            'objectClass' => ['inetOrgPerson'],
            'cn' => ['LDAP Test User'],
            'sn' => ['User'],
            'uid' => [$this->uid],
            'mail' => [$this->uid.'@ldap.leaveflow.test'],
            'displayName' => ['LDAP Test User'],
            'userPassword' => [$this->password],
        ]);
        $this->directory->getEntryManager()->add($entry);
        $this->entryCreated = true;

        $this->seedCompany($adminDn, $adminPassword);
    }

    protected function tearDown(): void
    {
        if ($this->entryCreated) {
            $this->directory->getEntryManager()->remove(new Entry($this->userDn));
        }

        parent::tearDown();
    }

    #[Test]
    public function directoryUserLogsInAndIsProvisionedAsEmployee(): void
    {
        $this->submitLogin($this->uid, $this->password);

        self::assertResponseRedirects('/');

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $this->uid.'@ldap.leaveflow.test']);
        self::assertInstanceOf(User::class, $user);
        self::assertSame(AuthSource::Ldap, $user->getAuthSource());
        self::assertSame(UserRole::Employee, $user->getRole());
    }

    #[Test]
    public function secondLoginFindsTheProvisionedUserAgain(): void
    {
        $this->submitLogin($this->uid, $this->password);
        self::assertResponseRedirects('/');

        $this->client->restart();
        $this->submitLogin($this->uid, $this->password);
        self::assertResponseRedirects('/');

        self::assertCount(1, $this->em->getRepository(User::class)->findBy(['email' => $this->uid.'@ldap.leaveflow.test']));
    }

    #[Test]
    public function wrongPasswordIsRejected(): void
    {
        $this->submitLogin($this->uid, $this->password.'-wrong');

        $this->assertRejected();
    }

    #[Test]
    public function unknownUserIsRejected(): void
    {
        $this->submitLogin('lf-test-nobody', $this->password);

        $this->assertRejected();
    }

    #[Test]
    public function unreachableServerRejectsTheLogin(): void
    {
        $company = $this->company();
        $company->setLdapPort(1);
        $this->em->flush();

        $this->submitLogin($this->uid, $this->password);

        $this->assertRejected();
    }

    #[Test]
    public function localAccountStillLogsInWithItsOwnPassword(): void
    {
        $this->submitLogin('admin@leaveflow.test', AppFixtures::DEFAULT_PASSWORD);

        self::assertResponseRedirects('/');
    }

    private function assertRejected(): void
    {
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('form[data-testid="login-form"]');
        self::assertSelectorExists('[role="alert"]');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $this->uid.'@ldap.leaveflow.test']));
    }

    private function submitLogin(string $username, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => $username,
            '_password' => $password,
        ]);
        $this->client->submit($form);
    }

    private function seedCompany(string $adminDn, string $adminPassword): void
    {
        $company = new Company('Acme GmbH');
        $company->enableLdap();
        $company->setLdapHost($this->env('LDAP_HOST') ?? 'openldap');
        $company->setLdapPort((int) ($this->env('LDAP_PORT') ?? '389'));
        $company->setLdapEncryption('none');
        $company->setLdapBindDn($adminDn);
        $company->setLdapBindPassword(self::getContainer()->get(EncryptionServiceInterface::class)->encrypt($adminPassword));
        $company->setLdapBaseDn($this->baseDn());
        $company->setLdapUserFilter('(uid={username})');
        $this->em->persist($company);

        $admin = new User($company, 'admin@leaveflow.test', UserRole::Admin);
        $admin->setHashedPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($admin);

        $this->em->flush();
    }

    private function company(): Company
    {
        $company = $this->em->getRepository(Company::class)->findOneBy([]);
        self::assertInstanceOf(Company::class, $company);

        return $company;
    }

    private function connectionString(): string
    {
        return \sprintf('ldap://%s:%d', $this->env('LDAP_HOST') ?? 'openldap', (int) ($this->env('LDAP_PORT') ?? '389'));
    }

    private function baseDn(): string
    {
        return $this->env('LDAP_BASE_DN') ?? 'dc=leaveflow,dc=test';
    }

    private function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
