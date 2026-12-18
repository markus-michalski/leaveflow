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

use App\Application\Security\EncryptionServiceInterface;
use App\DataFixtures\AppFixtures;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\ExitLeaveHandling;
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Every action on /admin/company/settings changes the Company through its
 * domain methods and saves it via CompanySettingsService. Each test reads
 * the row back after clearing the entity manager, so a missing save shows.
 */
final class AdminCompanySettingsControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string SETTINGS_URL = '/admin/company/settings';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Company $company;
    private int $companyId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function profileFormSavesTheCompanyProfile(): void
    {
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', self::SETTINGS_URL);
        $form = $crawler->filter('form[data-testid="company-settings-profile-form"]')->form();
        $name = $form->getName();

        $this->client->submit($form, [
            $name.'[address]' => "Hauptstraße 1\n10115 Berlin",
            $name.'[taxId]' => 'DE123456789',
            $name.'[commercialRegister]' => 'HRB 4711',
            $name.'[retentionPeriodMonths]' => '60',
            $name.'[approvalEscalationDays]' => '7',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertSame('Acme GmbH', $company->getName());
        self::assertSame("Hauptstraße 1\n10115 Berlin", $company->getAddress());
        self::assertSame('DE123456789', $company->getTaxId());
        self::assertSame('HRB 4711', $company->getCommercialRegister());
        self::assertSame(60, $company->getRetentionPeriodMonths());
        self::assertSame(7, $company->getApprovalEscalationDays());
    }

    #[Test]
    public function profileFormRenamesTheCompany(): void
    {
        $this->company->setAddress('Hauptstraße 1');
        $this->company->setTaxId('DE123456789');
        $this->company->setRetentionPeriodMonths(60);
        $this->company->setApprovalEscalationDays(7);
        $this->company->setExitLeaveHandling(ExitLeaveHandling::MandatoryConsumption);
        $this->em->flush();
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', self::SETTINGS_URL);
        $form = $crawler->filter('form[data-testid="company-settings-profile-form"]')->form();

        $this->client->submit($form, [
            $form->getName().'[name]' => 'Acme Holding AG',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertSame('Acme Holding AG', $company->getName());
        self::assertSame('Hauptstraße 1', $company->getAddress());
        self::assertSame('DE123456789', $company->getTaxId());
        self::assertSame(60, $company->getRetentionPeriodMonths());
        self::assertSame(7, $company->getApprovalEscalationDays());
        self::assertSame(ExitLeaveHandling::MandatoryConsumption, $company->getExitLeaveHandling());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCompanyNames(): iterable
    {
        yield 'blank' => ['   '];
        yield 'overlong' => [str_repeat('a', Company::NAME_MAX_LENGTH + 1)];
    }

    #[Test]
    #[DataProvider('invalidCompanyNames')]
    public function profileFormRejectsAnInvalidCompanyName(string $submitted): void
    {
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', self::SETTINGS_URL);
        $form = $crawler->filter('form[data-testid="company-settings-profile-form"]')->form();
        $field = $form->getName().'_name';

        $this->client->submit($form, [
            $form->getName().'[name]' => $submitted,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('div:has(> #'.$field.') li');
        self::assertSame('Acme GmbH', $this->reloadCompany()->getName());
    }

    #[Test]
    public function removeLogoClearsTheStoredLogoPath(): void
    {
        // The file does not exist; the controller deletes best-effort only.
        $this->company->setLogoPath('uploads/company/missing-logo-test.png');
        $this->em->flush();
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/logo', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/logo'),
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);
        self::assertNull($this->reloadCompany()->getLogoPath());
    }

    #[Test]
    public function enablingTheTwoFactorRequirementStoresTheEnforcementDate(): void
    {
        self::mockTime('2030-01-15 10:00:00');
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/2fa-requirement', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/2fa-requirement'),
            'enable' => '1',
            'enforced_from' => '2030-03-01',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertTrue($company->requiresTwoFactor());
        self::assertSame('2030-03-01', $company->getTwoFactorEnforcedFrom()?->format('Y-m-d'));
    }

    #[Test]
    public function enablingTheTwoFactorRequirementWithAPastDateStoresNothing(): void
    {
        self::mockTime('2030-01-15 10:00:00');
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/2fa-requirement', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/2fa-requirement'),
            'enable' => '1',
            'enforced_from' => '2030-01-14',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertFalse($company->requiresTwoFactor());
        self::assertNull($company->getTwoFactorEnforcedFrom());
    }

    #[Test]
    public function disablingTheTwoFactorRequirementClearsIt(): void
    {
        self::mockTime('2030-01-15 10:00:00');
        $this->company->enableTwoFactorRequirement(
            new \DateTimeImmutable('2030-06-01'),
            new \DateTimeImmutable('2030-01-15'),
        );
        $this->em->flush();
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/2fa-requirement', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/2fa-requirement'),
            'enable' => '0',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertFalse($company->requiresTwoFactor());
        self::assertNull($company->getTwoFactorEnforcedFrom());
    }

    #[Test]
    public function googleLoginSettingsAreSaved(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/google-oauth', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/google-oauth'),
            'enable' => '1',
            'hosted_domain' => ' Acme.Example ',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertTrue($company->isGoogleOAuthEnabled());
        self::assertSame('acme.example', $company->getGoogleOAuthHostedDomain());
    }

    #[Test]
    public function entraLoginSettingsAreSaved(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/entra-oauth', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/entra-oauth'),
            'enable' => '1',
            'tenant_id' => '11111111-2222-3333-4444-555555555555',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertTrue($company->isEntraOAuthEnabled());
        self::assertSame('11111111-2222-3333-4444-555555555555', $company->getEntraOAuthTenantId());
    }

    #[Test]
    public function teamsSettingsAreSaved(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/teams', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/teams'),
            'enable' => '1',
            'teams_webhook_url' => 'https://acme.webhook.office.com/webhookb2/abc',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertTrue($company->isTeamsEnabled());
        self::assertSame('https://acme.webhook.office.com/webhookb2/abc', $company->getTeamsWebhookUrl());
    }

    #[Test]
    public function slackSettingsAreSavedWithEncryptedSecrets(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/slack', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/slack'),
            'enable' => '1',
            'slack_bot_token' => 'xoxb-test-token',
            'slack_signing_secret' => 'signing-secret-test',
            'slack_channel_id' => 'C0123456',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        $encryption = self::getContainer()->get(EncryptionServiceInterface::class);
        self::assertTrue($company->isSlackEnabled());
        self::assertSame('C0123456', $company->getSlackChannelId());
        self::assertNotSame('xoxb-test-token', $company->getSlackBotToken());
        self::assertSame('xoxb-test-token', $encryption->tryDecrypt((string) $company->getSlackBotToken()));
        self::assertSame('signing-secret-test', $encryption->tryDecrypt((string) $company->getSlackSigningSecret()));
    }

    #[Test]
    public function ldapSettingsAreSavedWithEncryptedBindPassword(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/ldap', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/ldap'),
            'enable' => '1',
            'ldap_host' => 'ldap.acme.test',
            'ldap_port' => '636',
            'ldap_encryption' => 'ssl',
            'ldap_bind_dn' => 'cn=reader,dc=acme,dc=test',
            'ldap_bind_password' => 'bind-secret',
            'ldap_base_dn' => 'ou=people,dc=acme,dc=test',
            'ldap_user_filter' => '(uid={username})',
            'ldap_group_manager_dn' => 'cn=managers,dc=acme,dc=test',
            'ldap_group_admin_dn' => 'cn=admins,dc=acme,dc=test',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        $encryption = self::getContainer()->get(EncryptionServiceInterface::class);
        self::assertTrue($company->isLdapEnabled());
        self::assertSame('ldap.acme.test', $company->getLdapHost());
        self::assertSame(636, $company->getLdapPort());
        self::assertSame('ssl', $company->getLdapEncryption());
        self::assertSame('cn=reader,dc=acme,dc=test', $company->getLdapBindDn());
        self::assertSame('bind-secret', $encryption->tryDecrypt((string) $company->getLdapBindPassword()));
        self::assertSame('ou=people,dc=acme,dc=test', $company->getLdapBaseDn());
        self::assertSame('(uid={username})', $company->getLdapUserFilter());
        self::assertSame('cn=managers,dc=acme,dc=test', $company->getLdapGroupManagerDn());
        self::assertSame('cn=admins,dc=acme,dc=test', $company->getLdapGroupAdminDn());
    }

    #[Test]
    public function ldapSettingsWithAnInvalidFilterAreNotSaved(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/ldap', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/ldap'),
            'enable' => '1',
            'ldap_host' => 'ldap.acme.test',
            'ldap_user_filter' => '(uid=*)',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);

        $company = $this->reloadCompany();
        self::assertFalse($company->isLdapEnabled());
        self::assertNull($company->getLdapHost());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function postActions(): iterable
    {
        yield 'google' => ['/google-oauth', 'isGoogleOAuthEnabled'];
        yield 'entra' => ['/entra-oauth', 'isEntraOAuthEnabled'];
        yield 'ldap' => ['/ldap', 'isLdapEnabled'];
        yield 'teams' => ['/teams', 'isTeamsEnabled'];
        yield 'slack' => ['/slack', 'isSlackEnabled'];
    }

    #[Test]
    #[DataProvider('postActions')]
    public function everySettingsActionRejectsAnInvalidCsrfToken(string $path, string $enabledGetter): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.$path, ['_token' => 'wrong', 'enable' => '1']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertFalse($this->reloadCompany()->{$enabledGetter}());
    }

    #[Test]
    #[DataProvider('postActions')]
    public function everySettingsActionSwitchesItsMethodOffWhenNotEnabled(string $path, string $enabledGetter): void
    {
        $this->loginAsAdmin();
        $this->company->enableGoogleOAuth();
        $this->company->enableEntraOAuth();
        $this->company->enableLdap();
        $this->company->enableTeams();
        $this->company->enableSlack();
        $this->em->flush();

        $this->client->request('POST', self::SETTINGS_URL.$path, [
            '_token' => $this->tokenFor(self::SETTINGS_URL.$path),
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);
        self::assertFalse($this->reloadCompany()->{$enabledGetter}());
    }

    #[Test]
    public function teamsSettingsWithAnInvalidWebhookUrlAreNotSaved(): void
    {
        $this->loginAsAdmin();

        $this->client->request('POST', self::SETTINGS_URL.'/teams', [
            '_token' => $this->tokenFor(self::SETTINGS_URL.'/teams'),
            'enable' => '1',
            'teams_webhook_url' => 'http://evil.test/hook',
        ]);

        self::assertResponseRedirects(self::SETTINGS_URL);
        self::assertFalse($this->reloadCompany()->isTeamsEnabled());
    }

    /**
     * Session-backed CSRF token taken from a form on the settings page
     * that posts to the given action.
     */
    private function tokenFor(string $action): string
    {
        $crawler = $this->client->request('GET', self::SETTINGS_URL);
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action="'.$action.'"] input[name="_token"]')->first()->attr('value');
        self::assertNotNull($token, 'No form posting to '.$action);

        return $token;
    }

    private function reloadCompany(): Company
    {
        $this->em->clear();
        $company = $this->em->find(Company::class, $this->companyId);
        self::assertNotNull($company);

        return $company;
    }

    private function seed(): void
    {
        $this->company = new Company('Acme GmbH', 36);
        $this->em->persist($this->company);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $admin = new User($this->company, 'admin@leaveflow.test', UserRole::Admin);
        $admin->setHashedPassword($hasher->hashPassword($admin, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($admin);

        $this->em->flush();

        $id = $this->company->getId();
        self::assertNotNull($id);
        $this->companyId = $id;
    }

    private function loginAsAdmin(): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => 'admin@leaveflow.test',
            '_password' => AppFixtures::DEFAULT_PASSWORD,
        ]);
        $this->client->submit($form);
        while ($this->client->getResponse()->isRedirection()) {
            $this->client->followRedirect();
        }
    }
}
