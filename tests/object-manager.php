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

// Entity manager for phpstan-doctrine: lets PHPStan read the mapping and infer
// the result types of DQL and QueryBuilder queries. Needs no database connection.

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require \dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(\dirname(__DIR__).'/.env');

$env = $_SERVER['APP_ENV'] ?? 'dev';
$kernel = new Kernel(\is_string($env) ? $env : 'dev', (bool) ($_SERVER['APP_DEBUG'] ?? false));
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
