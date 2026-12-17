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
use App\Domain\Entity\ApiToken;
use App\Domain\Entity\Company;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminApiTokenControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Company $company;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->company = new Company('Acme GmbH', 36);
        $this->em->persist($this->company);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        foreach ([['admin@leaveflow.test', UserRole::Admin], ['employee@leaveflow.test', UserRole::Employee]] as [$email, $role]) {
            $user = new User($this->company, $email, $role);
            $user->setHashedPassword($hasher->hashPassword($user, AppFixtures::DEFAULT_PASSWORD));
            $this->em->persist($user);
        }
        $this->em->flush();
    }

    #[Test]
    public function indexListsTheTokensOfTheCompany(): void
    {
        $this->em->persist(new ApiToken($this->company, 'Payroll sync', hash('sha256', 'x'), new \DateTimeImmutable('2026-01-01')));
        $this->em->flush();

        $this->loginAs('admin@leaveflow.test');
        $this->client->request('GET', '/admin/api-tokens');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Payroll sync');
    }

    #[Test]
    public function creatingATokenShowsTheRawValueOnceWithoutCaching(): void
    {
        $this->loginAs('admin@leaveflow.test');
        $crawler = $this->client->request('GET', '/admin/api-tokens/new');
        $form = $crawler->filter('main form')->form();

        $this->client->submit($form, [$form->getName().'[name]' => 'Payroll sync']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $stored = $this->em->getRepository(ApiToken::class)->findOneBy(['name' => 'Payroll sync']);
        self::assertInstanceOf(ApiToken::class, $stored);
        self::assertNull($stored->getRevokedAt());
    }

    #[Test]
    public function creatingATokenWithoutANameShowsTheFormAgain(): void
    {
        $this->loginAs('admin@leaveflow.test');
        $crawler = $this->client->request('GET', '/admin/api-tokens/new');
        $form = $crawler->filter('main form')->form();

        $this->client->submit($form, [$form->getName().'[name]' => '']);

        self::assertSelectorExists('main form');
        self::assertCount(0, $this->em->getRepository(ApiToken::class)->findAll());
    }

    #[Test]
    public function legacyGeneratedUrlRedirectsToTheList(): void
    {
        $this->loginAs('admin@leaveflow.test');
        $this->client->request('GET', '/admin/api-tokens/generated');

        self::assertResponseRedirects('/admin/api-tokens');
    }

    #[Test]
    public function revokeDeactivatesTheToken(): void
    {
        $token = new ApiToken($this->company, 'Payroll sync', hash('sha256', 'x'), new \DateTimeImmutable('2026-01-01'));
        $this->em->persist($token);
        $this->em->flush();
        $id = $token->getId();

        $this->loginAs('admin@leaveflow.test');
        $crawler = $this->client->request('GET', '/admin/api-tokens');
        $csrf = $crawler->filter('form[action="/admin/api-tokens/'.$id.'/revoke"] input[name="_token"]')->attr('value');
        self::assertNotNull($csrf);
        $this->client->request('POST', '/admin/api-tokens/'.$id.'/revoke', ['_token' => $csrf]);

        self::assertResponseRedirects('/admin/api-tokens');
        $this->em->clear();
        $reloaded = $this->em->find(ApiToken::class, $id);
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->getRevokedAt());
    }

    #[Test]
    public function revokeRejectsAnInvalidCsrfToken(): void
    {
        $token = new ApiToken($this->company, 'Payroll sync', hash('sha256', 'x'), new \DateTimeImmutable('2026-01-01'));
        $this->em->persist($token);
        $this->em->flush();
        $id = $token->getId();

        $this->loginAs('admin@leaveflow.test');
        $this->client->request('POST', '/admin/api-tokens/'.$id.'/revoke', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->em->clear();
        $reloaded = $this->em->find(ApiToken::class, $id);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getRevokedAt());
    }

    #[Test]
    public function employeesAreForbidden(): void
    {
        $this->loginAs('employee@leaveflow.test');
        $this->client->request('GET', '/admin/api-tokens');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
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
