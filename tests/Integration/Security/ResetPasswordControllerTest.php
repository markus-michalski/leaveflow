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

use App\DataFixtures\AppFixtures;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\AuthSource;
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * Requesting a reset link (/reset-password) and the reset link flow:
 * /reset-password/reset/{token} moves the token into the session, the form
 * then stores the new password through UserAccountService.
 */
final class ResetPasswordControllerTest extends WebTestCase
{
    private string $newPassword;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $userId;

    protected function setUp(): void
    {
        $this->newPassword = bin2hex(random_bytes(6)).'-new-pw';
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function validTokenLetsTheUserSetANewPassword(): void
    {
        $user = $this->em->find(User::class, $this->userId);
        self::assertNotNull($user);
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $this->client->request('GET', '/reset-password/reset/'.$token);
        self::assertResponseRedirects('/reset-password/reset');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-testid="reset-change-form"]')->form();
        $name = $form->getName();
        $this->client->submit($form, [
            $name.'[plainPassword][first]' => $this->newPassword,
            $name.'[plainPassword][second]' => $this->newPassword,
        ]);

        self::assertResponseRedirects('/login');

        $this->em->clear();
        $reloaded = $this->em->find(User::class, $this->userId);
        self::assertNotNull($reloaded);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($reloaded, $this->newPassword));
        self::assertFalse($hasher->isPasswordValid($reloaded, AppFixtures::DEFAULT_PASSWORD));

        // The token is single-use.
        $this->client->request('GET', '/reset-password/reset/'.$token);
        $this->client->followRedirect();
        self::assertResponseRedirects('/reset-password');
    }

    #[Test]
    public function invalidTokenRedirectsToTheRequestFormAndKeepsThePassword(): void
    {
        $this->client->request('GET', '/reset-password/reset/not-a-valid-token-0123456789abcdef');
        self::assertResponseRedirects('/reset-password/reset');

        $this->client->followRedirect();
        self::assertResponseRedirects('/reset-password');

        $this->em->clear();
        $reloaded = $this->em->find(User::class, $this->userId);
        self::assertNotNull($reloaded);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($reloaded, AppFixtures::DEFAULT_PASSWORD));
    }

    #[Test]
    public function requestForALocalAccountSendsTheResetMail(): void
    {
        $this->submitRequest('reset@acme.test');

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', 'reset@acme.test');
        self::assertEmailHtmlBodyContains($email, '/reset-password/reset/');

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function requestForAnUnknownAddressLooksTheSameButSendsNothing(): void
    {
        $this->submitRequest('nobody@acme.test');

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertEmailCount(0);

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function requestForASingleSignOnAccountSendsNothing(): void
    {
        $user = $this->em->find(User::class, $this->userId);
        self::assertNotNull($user);
        $user->bindToIdp(AuthSource::Ldap, 'uid=reset,dc=acme,dc=test');
        $this->em->flush();

        $this->submitRequest('reset@acme.test');

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertEmailCount(0);
    }

    #[Test]
    public function aSecondRequestWithinTheThrottleWindowSendsNoSecondMail(): void
    {
        $user = $this->em->find(User::class, $this->userId);
        self::assertNotNull($user);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);

        $this->submitRequest('reset@acme.test');

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertEmailCount(0);
    }

    #[Test]
    public function checkEmailPageRendersWithoutAPriorRequest(): void
    {
        $this->client->request('GET', '/reset-password/check-email');

        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function resetWithoutATokenIsNotFound(): void
    {
        $this->client->request('GET', '/reset-password/reset');

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function mismatchedPasswordsKeepTheFormOpen(): void
    {
        $user = $this->em->find(User::class, $this->userId);
        self::assertNotNull($user);
        $token = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $this->client->request('GET', '/reset-password/reset/'.$token);
        $crawler = $this->client->followRedirect();
        $form = $crawler->filter('form[data-testid="reset-change-form"]')->form();
        $name = $form->getName();
        $this->client->submit($form, [
            $name.'[plainPassword][first]' => $this->newPassword,
            $name.'[plainPassword][second]' => $this->newPassword.'-other',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('form[data-testid="reset-change-form"]');
    }

    private function submitRequest(string $email): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-testid="reset-request-form"]')->form();
        $this->client->submit($form, [$form->getName().'[email]' => $email]);
    }

    private function seed(): void
    {
        $company = new Company('Acme GmbH', 36);
        $this->em->persist($company);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User($company, 'reset@acme.test', UserRole::Employee);
        $user->setHashedPassword($hasher->hashPassword($user, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($user);

        $this->em->flush();

        $id = $user->getId();
        self::assertNotNull($id);
        $this->userId = $id;
    }
}
