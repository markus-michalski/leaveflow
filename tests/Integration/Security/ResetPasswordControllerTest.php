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
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

/**
 * The reset link flow: /reset-password/reset/{token} moves the token into
 * the session, the form then stores the new password through
 * UserAccountService.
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
