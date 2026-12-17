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
 * only logged, so a missing template or subject would no longer surface as an
 * error. This test is the safety net: every notification type ships with its
 * subject line in both languages and its two templates.
 */
final class NotificationTemplatesTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{NotificationType, array<string, string>}>
     */
    public static function types(): iterable
    {
        foreach (NotificationType::cases() as $type) {
            $decisions = match ($type) {
                NotificationType::ApprovalDecided => ['approved', 'rejected'],
                NotificationType::CancelDecided => ['confirmed', 'denied'],
                default => [null],
            };
            foreach ($decisions as $decision) {
                yield $type->value.(null === $decision ? '' : ' '.$decision) => [$type, null === $decision ? [] : ['decision' => $decision]];
            }
        }
    }

    /**
     * @param array<string, string> $payload
     */
    #[Test]
    #[DataProvider('types')]
    public function everyTypeHasASubjectInBothLanguagesAndBothTemplates(NotificationType $type, array $payload): void
    {
        $translator = self::getContainer()->get('translator');
        $twig = self::getContainer()->get('twig');

        $key = $type->emailSubjectTranslationKey($payload);
        foreach (['de', 'en'] as $locale) {
            self::assertTrue($translator->getCatalogue($locale)->has($key, 'notifications'), \sprintf('Missing %s subject "%s".', $locale, $key));
        }
        foreach (['html', 'txt'] as $format) {
            $template = \sprintf('emails/notifications/%s.%s.twig', $type->value, $format);
            self::assertTrue($twig->getLoader()->exists($template), \sprintf('Missing template "%s".', $template));
        }
    }
}
