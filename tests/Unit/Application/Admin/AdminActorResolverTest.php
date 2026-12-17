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

namespace App\Tests\Unit\Application\Admin;

use App\Application\Admin\AdminActorResolver;
use App\Domain\Entity\Company;
use App\Domain\Entity\Employee;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\EmployeeRepository;
use App\Domain\ValueObject\WorkSchedule;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class AdminActorResolverTest extends TestCase
{
    #[Test]
    public function returnsTheEmployeeOfTheAdminInTheSameCompany(): void
    {
        $company = new Company('Acme GmbH', 30);
        $user = new User($company, 'admin@acme.test', UserRole::Admin);
        $employee = $this->employee($company);

        self::assertSame($employee, $this->resolver($employee)->employeeFor($user, $company));
    }

    #[Test]
    public function returnsNullForAnAdminWithoutHrRecord(): void
    {
        $company = new Company('Acme GmbH', 30);
        $user = new User($company, 'it@acme.test', UserRole::Admin);

        self::assertNull($this->resolver(null)->employeeFor($user, $company));
    }

    #[Test]
    public function returnsNullWhenTheEmployeeBelongsToAnotherCompany(): void
    {
        $company = new Company('Acme GmbH', 30);
        $other = new Company('Other GmbH', 30);
        $user = new User($company, 'admin@acme.test', UserRole::Admin);

        self::assertNull($this->resolver($this->employee($other))->employeeFor($user, $company));
    }

    #[Test]
    public function returnsNullForAnythingButAnAppUser(): void
    {
        $company = new Company('Acme GmbH', 30);

        self::assertNull($this->resolver($this->employee($company))->employeeFor(new InMemoryUser('x', null), $company));
        self::assertNull($this->resolver($this->employee($company))->employeeFor(null, $company));
    }

    private function resolver(?Employee $found): AdminActorResolver
    {
        $repository = $this->createStub(EmployeeRepository::class);
        $repository->method('findOneBy')->willReturn($found);

        return new AdminActorResolver($repository);
    }

    private function employee(Company $company): Employee
    {
        return new Employee(
            $company,
            'Ada Admin',
            'EMP-1',
            new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin'),
            WorkSchedule::standardFullTime(),
            new \DateTimeImmutable('2020-01-01'),
        );
    }
}
