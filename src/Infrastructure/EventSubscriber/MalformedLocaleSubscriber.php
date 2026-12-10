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

namespace App\Infrastructure\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Rejects requests whose `_locale` query parameter is not a well-formed locale.
 *
 * Bots crawl public routes (notably /login) with recursively chained
 * `?_locale=de?_locale=en?...` values. Symfony would answer each malformed URL
 * with a full HTTP 200 page, spawning excessive workers under load. Validating
 * the format up front turns these into a cheap 400 before routing, security and
 * template rendering run. Combined with public/robots.txt (Disallow: /login).
 */
final class MalformedLocaleSubscriber implements EventSubscriberInterface
{
    /**
     * Language code, optionally followed by a script and a region
     * (e.g. `de`, `fil`, `en_US`, `zh_Hant_TW`). The D modifier keeps `$`
     * from matching before a trailing newline.
     */
    private const string LOCALE_PATTERN = '/^[a-z]{2,3}(_[A-Z][a-z]{3})?(_[A-Z]{2})?$/D';

    public static function getSubscribedEvents(): array
    {
        // Priority 100 runs before the router, firewall and LocaleListener, so a
        // malformed value is rejected before any heavier request handling.
        return [KernelEvents::REQUEST => ['onKernelRequest', 100]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        // getString() returns '' when absent and throws a 400 on array values.
        $locale = $event->getRequest()->query->getString('_locale');

        // Absent or empty is fine — the application falls back to its default.
        if ('' === $locale) {
            return;
        }

        if (1 !== preg_match(self::LOCALE_PATTERN, $locale)) {
            throw new BadRequestHttpException('Invalid "_locale" parameter.');
        }
    }
}
