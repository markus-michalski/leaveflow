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

namespace App\Tests\Integration\Application\Notification;

use App\Domain\Enum\NotificationType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A notification mail is sent after the change is saved and a failing send is
 * only logged, so a missing template, a missing subject or a template that
 * fails to render would no longer surface as an error. This test is the safety
 * net: every notification type ships with its subject line in both languages
 * and two templates that render with the payload the real callers build.
 */
final class NotificationTemplatesTest extends KernelTestCase
{
    /**
     * Payloads in the shape of the callers (ApprovalNotificationSubscriber,
     * LeaveRequestService, the escalation, expiry and illness handlers and
     * AdminTypeChangeService).
     *
     * @return iterable<string, array{NotificationType, array<string, mixed>}>
     */
    public static function types(): iterable
    {
        $request = [
            'employeeName' => 'Jane Doe',
            'absenceTypeName' => 'Urlaub',
            'startDate' => '06.07.2026',
            'endDate' => '10.07.2026',
        ];
        $decided = [
            'approverName' => 'Max Lead',
            'absenceTypeName' => 'Urlaub',
            'startDate' => '06.07.2026',
            'endDate' => '10.07.2026',
        ];

        yield 'approval_requested' => [NotificationType::ApprovalRequested, $request];
        yield 'request_withdrawn' => [NotificationType::RequestWithdrawn, $request];
        yield 'cancel_requested' => [NotificationType::CancelRequested, $request];
        yield 'approval_decided approved' => [NotificationType::ApprovalDecided, ['decision' => 'approved'] + $decided];
        yield 'approval_decided rejected with reason' => [NotificationType::ApprovalDecided, ['decision' => 'rejected', 'reason' => 'Teambesetzung'] + $decided];
        yield 'cancel_decided confirmed' => [NotificationType::CancelDecided, ['decision' => 'confirmed'] + $decided];
        yield 'cancel_decided denied with reason' => [NotificationType::CancelDecided, ['decision' => 'denied', 'reason' => 'Projektphase'] + $decided];
        yield 'escalation_triggered' => [NotificationType::EscalationTriggered, $request + ['daysWaiting' => 4, 'thresholdDays' => 3]];
        yield 'entitlement_expiring_soon' => [NotificationType::EntitlementExpiringSoon, [
            'daysRemaining' => 12,
            'expiresAt' => '31.03.2026',
            'hoursRemaining' => '16,00',
            'year' => 2025,
            'entitlementType' => 'carryover',
        ]];
        yield 'admin_type_change' => [NotificationType::AdminTypeChange, [
            'oldTypeName' => 'Urlaub',
            'newTypeName' => 'Sonderurlaub',
            'startDate' => '06.07.2026',
            'endDate' => '10.07.2026',
            'adminName' => 'Admin',
            'reason' => 'Falsch klassifiziert',
        ]];
        yield 'illness_six_week_alert' => [NotificationType::IllnessSixWeekAlert, [
            'employeeName' => 'Jane Doe',
            'employeeNumber' => 'EMP-0001',
            'periodStartedOn' => '01.06.2026',
            'periodEndsOn' => '12.07.2026',
            'daysCount' => 42,
            'thresholdDays' => 42,
        ]];
    }

    #[Test]
    public function everyNotificationTypeIsCoveredByTheProvider(): void
    {
        $covered = [];
        foreach (self::types() as [$type]) {
            $covered[$type->value] = true;
        }

        foreach (NotificationType::cases() as $type) {
            self::assertArrayHasKey($type->value, $covered, \sprintf('Add a payload for the new type "%s".', $type->value));
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[Test]
    #[DataProvider('types')]
    public function everyTypeHasASubjectInBothLanguagesAndTemplatesThatRender(NotificationType $type, array $payload): void
    {
        $translator = self::getContainer()->get('translator');
        $twig = self::getContainer()->get('twig');
        $key = $type->emailSubjectTranslationKey($payload);
        $placeholders = [];
        foreach ($payload as $name => $value) {
            $placeholders['%'.$name.'%'] = $value;
        }

        foreach (['de', 'en'] as $locale) {
            // defines() does not fall back to the other language.
            self::assertTrue($translator->getCatalogue($locale)->defines($key, 'notifications'), \sprintf('Missing %s subject "%s".', $locale, $key));
            $subject = $translator->trans($key, $placeholders, 'notifications', $locale);
            self::assertStringNotContainsString('%', $subject, \sprintf('Unresolved placeholder in the %s subject "%s".', $locale, $key));

            $translator->setLocale($locale);
            foreach (['html', 'txt'] as $format) {
                $body = $twig->render(\sprintf('emails/notifications/%s.%s.twig', $type->value, $format), ['payload' => $payload]);
                self::assertNotSame('', trim($body));
            }
        }
    }
}
