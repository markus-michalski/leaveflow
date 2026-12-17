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

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    // Used by the scheduler so two workers on the same schedule never run
    // the same job twice. "flock" works for workers on one host; workers on
    // several hosts need a shared store (see docs/DEPLOYMENT.md). Login
    // throttling does not use it (see security.php).
    $container->extension('framework', [
        'lock' => '%env(LOCK_DSN)%',
    ]);
};
