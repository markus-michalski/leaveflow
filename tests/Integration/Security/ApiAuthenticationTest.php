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

use App\Domain\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class ApiAuthenticationTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();

        // A company must exist, otherwise FirstRunSubscriber redirects every
        // request to /setup before the API firewall is reached.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new Company('Acme GmbH', 36));
        $em->flush();
    }

    #[Test]
    public function requestWithoutAuthorizationHeaderReturns401Json(): void
    {
        $this->client->request('GET', '/api/v1/employees');

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHasHeader('WWW-Authenticate');
        self::assertSame('Bearer realm="LeaveFlow API"', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        $response = $this->client->getResponse();
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $body);
    }

    #[Test]
    public function requestWithInvalidTokenReturns401Json(): void
    {
        $this->client->request('GET', '/api/v1/employees', server: [
            'HTTP_AUTHORIZATION' => 'Bearer not-a-valid-token',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertResponseHasHeader('WWW-Authenticate');

        $response = $this->client->getResponse();
        self::assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('error', $body);
    }
}
