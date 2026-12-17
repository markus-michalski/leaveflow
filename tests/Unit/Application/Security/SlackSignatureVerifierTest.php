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

namespace App\Tests\Unit\Application\Security;

use App\Application\Security\SlackSignatureVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(SlackSignatureVerifier::class)]
class SlackSignatureVerifierTest extends TestCase
{
    /** Fixed "now" of the mock clock: 2026-06-15 12:00:00 UTC. */
    private const int NOW = 1781524800;

    private SlackSignatureVerifier $verifier;
    private string $secret;

    protected function setUp(): void
    {
        $this->verifier = new SlackSignatureVerifier(new MockClock('@'.self::NOW));
        $this->secret = 'test-signing-secret-abc123';
    }

    private function buildRequest(string $body, string $timestamp, string $secret): Request
    {
        $sigBase = "v0:{$timestamp}:{$body}";
        $sig = 'v0='.hash_hmac('sha256', $sigBase, $secret);

        $request = Request::create('/webhook/slack/commands', 'POST', content: $body);
        $request->headers->set('X-Slack-Request-Timestamp', $timestamp);
        $request->headers->set('X-Slack-Signature', $sig);

        return $request;
    }

    #[Test]
    public function acceptsValidSignature(): void
    {
        $timestamp = (string) self::NOW;
        $request = $this->buildRequest('command=/urlaub&text=request', $timestamp, $this->secret);

        self::assertTrue($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function rejectsWrongSignature(): void
    {
        $timestamp = (string) self::NOW;
        $request = $this->buildRequest('command=/urlaub', $timestamp, $this->secret);
        $request->headers->set('X-Slack-Signature', 'v0=invalidsignature');

        self::assertFalse($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function rejectsExpiredTimestamp(): void
    {
        $oldTimestamp = (string) (self::NOW - 400);
        $request = $this->buildRequest('command=/urlaub', $oldTimestamp, $this->secret);

        self::assertFalse($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function rejectsMissingTimestampHeader(): void
    {
        $request = Request::create('/webhook/slack/commands', 'POST');
        $request->headers->set('X-Slack-Signature', 'v0=abc');

        self::assertFalse($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function rejectsMissingSignatureHeader(): void
    {
        $request = Request::create('/webhook/slack/commands', 'POST');
        $request->headers->set('X-Slack-Request-Timestamp', (string) self::NOW);

        self::assertFalse($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function rejectsNonNumericTimestamp(): void
    {
        $request = Request::create('/webhook/slack/commands', 'POST');
        $request->headers->set('X-Slack-Request-Timestamp', 'not-a-number');
        $request->headers->set('X-Slack-Signature', 'v0=abc');

        self::assertFalse($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function acceptsRequestAtEdgeOfReplayWindow(): void
    {
        $timestamp = (string) (self::NOW - 299);
        $request = $this->buildRequest('body=test', $timestamp, $this->secret);

        self::assertTrue($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function acceptsRequestAtFutureEdgeOfReplayWindow(): void
    {
        $timestamp = (string) (self::NOW + 300);
        $request = $this->buildRequest('body=test', $timestamp, $this->secret);

        self::assertTrue($this->verifier->verify($request, $this->secret));
    }

    #[Test]
    public function measuresTheReplayWindowAgainstTheInjectedClock(): void
    {
        // Validly signed and fresh relative to the clock's "now" — but the
        // clock is a day later, so the request is a replay.
        $verifier = new SlackSignatureVerifier(new MockClock('@'.(self::NOW + 86400)));
        $request = $this->buildRequest('body=test', (string) self::NOW, $this->secret);

        self::assertFalse($verifier->verify($request, $this->secret));
    }
}
