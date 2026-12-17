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

namespace App\Tests\Unit;

use App\Infrastructure\Runtime\MissingAppSecretException;
use App\Kernel;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the wiring of the APP_SECRET guard in Kernel::boot(): the guard runs
 * before the container is built, for every environment, and sees the value
 * the way Symfony's env var processor does ($_ENV, then $_SERVER, then
 * getenv()). Kernel.php is excluded from the coverage source, hence
 * CoversNothing.
 */
#[CoversNothing]
final class KernelAppSecretTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $env;

    /** @var array<string, mixed> */
    private array $server;

    private string|false $getenv;

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $this->server = $_SERVER;
        $this->getenv = getenv('APP_SECRET');
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        $_SERVER = $this->server;
        if (false === $this->getenv) {
            putenv('APP_SECRET');
        } else {
            putenv('APP_SECRET='.$this->getenv);
        }
    }

    #[Test]
    public function aProdKernelRefusesToBootWithAnEmptySecret(): void
    {
        $this->setSecret('');

        $this->expectException(MissingAppSecretException::class);

        (new Kernel('prod', false))->boot();
    }

    #[Test]
    public function aDevKernelRefusesToBootWithAnEmptySecret(): void
    {
        $this->setSecret('');

        $this->expectException(MissingAppSecretException::class);

        (new Kernel('dev', true))->boot();
    }

    #[Test]
    public function theGuardChecksTheValueSymfonyReadsFirst(): void
    {
        // $_ENV wins over $_SERVER in the env var processor: an empty $_ENV
        // value is the one the container would use.
        $_ENV['APP_SECRET'] = '';
        $_SERVER['APP_SECRET'] = 'set-only-in-server';
        putenv('APP_SECRET=set-only-in-getenv');

        $this->expectException(MissingAppSecretException::class);

        (new Kernel('prod', false))->boot();
    }

    #[Test]
    public function theGuardFallsBackToGetenv(): void
    {
        unset($_ENV['APP_SECRET'], $_SERVER['APP_SECRET']);
        putenv('APP_SECRET=');

        $this->expectException(MissingAppSecretException::class);

        (new Kernel('prod', false))->boot();
    }

    #[Test]
    public function aSecretSetOnlyInTheProcessEnvironmentIsAccepted(): void
    {
        unset($_ENV['APP_SECRET'], $_SERVER['APP_SECRET']);
        putenv('APP_SECRET=set-only-in-getenv');

        // The result is that boot() does not throw MissingAppSecretException.
        $this->expectNotToPerformAssertions();

        $kernel = new Kernel('test', true);

        try {
            $kernel->boot();
        } finally {
            $kernel->shutdown();
        }
    }

    #[Test]
    public function aMissingSecretEverywhereIsRefused(): void
    {
        unset($_ENV['APP_SECRET'], $_SERVER['APP_SECRET']);
        putenv('APP_SECRET');

        $this->expectException(MissingAppSecretException::class);

        (new Kernel('prod', false))->boot();
    }

    private function setSecret(string $value): void
    {
        $_ENV['APP_SECRET'] = $value;
        $_SERVER['APP_SECRET'] = $value;
        putenv('APP_SECRET='.$value);
    }
}
