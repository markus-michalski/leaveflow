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

namespace App\Tests\Unit\Application\Notification;

use App\Application\Notification\AfterFlushQueue;
use App\Application\Notification\NotificationDispatcher;
use App\Domain\Entity\Company;
use App\Domain\Entity\Notification;
use App\Domain\Entity\User;
use App\Domain\Enum\NotificationType;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\NotificationPreferenceRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Unit tests for NotificationDispatcher — single entry point that persists
 * an in-app Notification AND optionally dispatches an email via Symfony
 * Mailer (which routes through Messenger to async).
 *
 * The caller is responsible for flushing the EntityManager — same UnitOfWork
 * convention as ApprovalAuditSubscriber. Email channel is opt-out per user
 * via NotificationPreference (lazy default = enabled).
 */
#[CoversClass(NotificationDispatcher::class)]
final class NotificationDispatcherTest extends TestCase
{
    private EntityManagerInterface&Stub $em;
    private MailerInterface&Stub $mailer;
    private NotificationPreferenceRepository&Stub $preferences;
    private TranslatorInterface&Stub $translator;
    private MockClock $clock;
    private AfterFlushQueue $afterFlush;
    private User $recipient;

    protected function setUp(): void
    {
        $this->em = $this->createStub(EntityManagerInterface::class);
        $this->mailer = $this->createStub(MailerInterface::class);
        $this->afterFlush = new AfterFlushQueue();
        $this->preferences = $this->createStub(NotificationPreferenceRepository::class);
        $this->translator = $this->createStub(TranslatorInterface::class);
        $this->clock = new MockClock('2026-05-02 09:00:00', 'UTC');

        $acme = new Company('Acme GmbH');
        $this->recipient = new User($acme, 'jane@acme.test', UserRole::Employee);
    }

    private function createDispatcher(): NotificationDispatcher
    {
        return new NotificationDispatcher(
            entityManager: $this->em,
            mailer: $this->mailer,
            preferences: $this->preferences,
            translator: $this->translator,
            clock: $this->clock,
            afterFlush: $this->afterFlush,
        );
    }

    #[Test]
    public function persistsNotificationWithCoreFields(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;

        $this->preferences->method('isEmailEnabledFor')->willReturn(false);

        $captured = null;
        $em->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (Notification $n) use (&$captured): bool {
                $captured = $n;

                return true;
            }));

        $dispatcher = $this->createDispatcher();
        $result = $dispatcher->dispatch(
            type: NotificationType::ApprovalRequested,
            recipient: $this->recipient,
            payload: ['leaveRequestId' => 42],
        );

        self::assertNotNull($captured);
        self::assertSame($result, $captured);
        self::assertSame($this->recipient, $captured->getRecipient());
        self::assertSame(NotificationType::ApprovalRequested, $captured->getType());
        self::assertSame(['leaveRequestId' => 42], $captured->getPayload());
    }

    #[Test]
    public function setsCreatedAtFromClock(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;

        $this->preferences->method('isEmailEnabledFor')->willReturn(false);

        $captured = null;
        $em->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (Notification $n) use (&$captured): bool {
                $captured = $n;

                return true;
            }));

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalRequested,
            recipient: $this->recipient,
            payload: [],
        );
        $this->afterFlush->release();

        self::assertNotNull($captured);
        self::assertSame(
            '2026-05-02 09:00:00',
            $captured->getCreatedAt()->format('Y-m-d H:i:s'),
        );
    }

    #[Test]
    public function passesRelatedEntityRefThrough(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;

        $this->preferences->method('isEmailEnabledFor')->willReturn(false);

        $captured = null;
        $em->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (Notification $n) use (&$captured): bool {
                $captured = $n;

                return true;
            }));

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalDecided,
            recipient: $this->recipient,
            payload: [],
            relatedEntityType: 'App\\Domain\\Entity\\LeaveRequest',
            relatedEntityId: 17,
        );
        $this->afterFlush->release();

        self::assertNotNull($captured);
        self::assertSame('App\\Domain\\Entity\\LeaveRequest', $captured->getRelatedEntityType());
        self::assertSame(17, $captured->getRelatedEntityId());
    }

    #[Test]
    public function sendsEmailWhenPreferenceAllows(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $mailer = $this->createMock(MailerInterface::class);
        $this->mailer = $mailer;
        $preferences = $this->createMock(NotificationPreferenceRepository::class);
        $this->preferences = $preferences;

        $preferences->expects(self::once())
            ->method('isEmailEnabledFor')
            ->with($this->recipient, NotificationType::ApprovalRequested)
            ->willReturn(true);

        $this->translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => 'email.approval_requested.subject' === $id && 'notifications' === $domain
                ? 'Neuer Urlaubsantrag wartet auf Genehmigung'
                : $id,
        );

        $em->expects(self::once())->method('persist');

        $captured = null;
        $mailer->expects(self::once())
            ->method('send')
            ->with(self::callback(static function (TemplatedEmail $email) use (&$captured): bool {
                $captured = $email;

                return true;
            }));

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalRequested,
            recipient: $this->recipient,
            payload: ['employeeName' => 'Jane Doe'],
        );
        $this->afterFlush->release();

        self::assertNotNull($captured);
        self::assertSame(
            'emails/notifications/approval_requested.html.twig',
            $captured->getHtmlTemplate(),
        );
        self::assertSame(
            'emails/notifications/approval_requested.txt.twig',
            $captured->getTextTemplate(),
        );
        self::assertSame('Neuer Urlaubsantrag wartet auf Genehmigung', $captured->getSubject());

        $to = $captured->getTo();
        self::assertCount(1, $to);
        self::assertSame('jane@acme.test', $to[0]->getAddress());

        $context = $captured->getContext();
        self::assertSame(['employeeName' => 'Jane Doe'], $context['payload']);
        self::assertSame($this->recipient, $context['recipient']);
    }

    #[Test]
    public function skipsEmailWhenPreferenceDisabled(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $mailer = $this->createMock(MailerInterface::class);
        $this->mailer = $mailer;
        $preferences = $this->createMock(NotificationPreferenceRepository::class);
        $this->preferences = $preferences;
        $translator = $this->createMock(TranslatorInterface::class);
        $this->translator = $translator;

        $preferences->expects(self::once())
            ->method('isEmailEnabledFor')
            ->with($this->recipient, NotificationType::ApprovalDecided)
            ->willReturn(false);

        // In-app channel must still persist — only email is opted out.
        $em->expects(self::once())->method('persist');

        $mailer->expects(self::never())->method('send');
        $translator->expects(self::never())->method('trans');

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalDecided,
            recipient: $this->recipient,
            payload: [],
        );
        $this->afterFlush->release();
    }

    #[Test]
    public function buildsDecisionAwareSubjectKeyForApprovalDecided(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $mailer = $this->createMock(MailerInterface::class);
        $this->mailer = $mailer;
        $translator = $this->createMock(TranslatorInterface::class);
        $this->translator = $translator;

        // ApprovalDecided/CancelDecided have decision-specific subject keys
        // in the translation file (approved/rejected/confirmed/denied) —
        // the dispatcher must resolve the sub-key in PHP since the
        // subject can't be deferred to a Twig template.
        $this->preferences->method('isEmailEnabledFor')->willReturn(true);

        $translator->expects(self::once())
            ->method('trans')
            ->with(
                'email.approval_decided.approved.subject',
                self::anything(),
                'notifications',
            )
            ->willReturn('Antrag genehmigt');

        $em->expects(self::once())->method('persist');
        $mailer->expects(self::once())->method('send');

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalDecided,
            recipient: $this->recipient,
            payload: ['decision' => 'approved', 'absenceTypeName' => 'Urlaub'],
        );
        $this->afterFlush->release();
    }

    #[Test]
    public function buildsDecisionAwareSubjectKeyForCancelDecided(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $mailer = $this->createMock(MailerInterface::class);
        $this->mailer = $mailer;
        $translator = $this->createMock(TranslatorInterface::class);
        $this->translator = $translator;

        $this->preferences->method('isEmailEnabledFor')->willReturn(true);

        $translator->expects(self::once())
            ->method('trans')
            ->with(
                'email.cancel_decided.denied.subject',
                self::anything(),
                'notifications',
            )
            ->willReturn('Stornierung abgelehnt');

        $em->expects(self::once())->method('persist');
        $mailer->expects(self::once())->method('send');

        $this->createDispatcher()->dispatch(
            type: NotificationType::CancelDecided,
            recipient: $this->recipient,
            payload: ['decision' => 'denied', 'absenceTypeName' => 'Urlaub'],
        );
        $this->afterFlush->release();
    }

    #[Test]
    public function wrapsPayloadKeysWithPercentSignsForTranslator(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $this->em = $em;
        $mailer = $this->createMock(MailerInterface::class);
        $this->mailer = $mailer;
        $translator = $this->createMock(TranslatorInterface::class);
        $this->translator = $translator;

        // Symfony's default MessageFormatter does strtr-based substitution.
        // Bare keys ('employeeName') match as substrings inside the
        // '%employeeName%' placeholder and produce '%Erik Employee%' — only
        // the inner portion gets replaced. Wrapping keys to '%employeeName%'
        // before calling the translator avoids that.
        $this->preferences->method('isEmailEnabledFor')->willReturn(true);

        $translator->expects(self::once())
            ->method('trans')
            ->with(
                'email.approval_requested.subject',
                ['%employeeName%' => 'Jane Doe', '%startDate%' => '06.07.2026'],
                'notifications',
            )
            ->willReturn('Antrag von Jane Doe ab 06.07.2026');

        $em->expects(self::once())->method('persist');
        $mailer->expects(self::once())->method('send');

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalRequested,
            recipient: $this->recipient,
            payload: ['employeeName' => 'Jane Doe', 'startDate' => '06.07.2026'],
        );
        $this->afterFlush->release();
    }

    #[Test]
    #[AllowMockObjectsWithoutExpectations]
    public function holdsTheEmailBackUntilTheFlushHasSucceeded(): void
    {
        $this->preferences->method('isEmailEnabledFor')->willReturn(true);
        $this->translator->method('trans')->willReturn('Betreff');

        /** @var \ArrayObject<int, bool> $sent */
        $sent = new \ArrayObject();
        $this->mailer->method('send')->willReturnCallback(static function () use ($sent): void {
            $sent[] = true;
        });

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalRequested,
            recipient: $this->recipient,
            payload: ['employeeName' => 'Jane Doe'],
        );

        self::assertCount(0, $sent, 'The e-mail must not leave before the change is saved.');

        $this->afterFlush->release();

        self::assertCount(1, $sent);
    }

    #[Test]
    #[AllowMockObjectsWithoutExpectations]
    public function dropsTheEmailWhenTheFlushFails(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $this->mailer = $mailer;

        $this->preferences->method('isEmailEnabledFor')->willReturn(true);
        $this->translator->method('trans')->willReturn('Betreff');
        $mailer->expects(self::never())->method('send');

        $this->createDispatcher()->dispatch(
            type: NotificationType::ApprovalRequested,
            recipient: $this->recipient,
            payload: ['employeeName' => 'Jane Doe'],
        );

        // A failed flush closes the EntityManager, which clears it.
        $this->afterFlush->discard();
        $this->afterFlush->release();
    }
}
