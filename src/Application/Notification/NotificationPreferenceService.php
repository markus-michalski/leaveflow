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

namespace App\Application\Notification;

use App\Domain\Entity\NotificationPreference;
use App\Domain\Entity\User;
use App\Domain\Enum\NotificationType;
use App\Domain\Repository\NotificationPreferenceRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stores a user's e-mail choices per notification type.
 *
 * Storage is lazy: no row means e-mail is enabled (the default). A row is
 * only created when the user opts out; an existing row is switched in place.
 */
final readonly class NotificationPreferenceService
{
    public function __construct(
        private NotificationPreferenceRepository $preferences,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<string, bool> $emailEnabledByType wanted e-mail state keyed by
     *                                                NotificationType value; types
     *                                                not listed keep their state
     */
    public function saveEmailChoices(User $user, array $emailEnabledByType): void
    {
        $existing = $this->preferences->findAllForUserKeyedByType($user);

        foreach ($emailEnabledByType as $typeValue => $wantEnabled) {
            $this->apply($user, NotificationType::from($typeValue), $existing[$typeValue] ?? null, $wantEnabled);
        }

        $this->entityManager->flush();
    }

    private function apply(User $user, NotificationType $type, ?NotificationPreference $existing, bool $wantEnabled): void
    {
        if ($wantEnabled) {
            // Default state is enabled; only an existing opt-out row changes.
            if (null !== $existing && !$existing->isEmailEnabled()) {
                $existing->enableEmail();
            }

            return;
        }

        // Opting out needs a row to override the default.
        if (null === $existing) {
            $pref = new NotificationPreference($user, $type);
            $pref->disableEmail();
            $this->entityManager->persist($pref);

            return;
        }

        if ($existing->isEmailEnabled()) {
            $existing->disableEmail();
        }
    }
}
