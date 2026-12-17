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

use App\Application\Admin\AbsenceTypeAdminService;
use App\Application\Admin\BlackoutPeriodAdminService;
use App\Application\Admin\CompanyHolidayAdminService;
use App\Application\Admin\CompanySettingsService;
use App\Application\Admin\DepartmentAdminService;
use App\Application\Admin\HolidayOverrideAdminService;
use App\Application\Admin\LocationAdminService;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\BlackoutPeriod;
use App\Domain\Entity\Company;
use App\Domain\Entity\CompanyHoliday;
use App\Domain\Entity\Department;
use App\Domain\Entity\HolidayOverride;
use App\Domain\Entity\Location;
use App\Domain\Enum\FederalState;
use App\Domain\Enum\HolidayOverrideType;
use App\Tests\Support\EntityManagerCallLog;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The admin master-data services own the write and the flush that used to
 * sit in the controllers: create = persist + flush, save = flush of the
 * changes the caller made, delete = remove + flush.
 */
#[CoversClass(AbsenceTypeAdminService::class)]
#[CoversClass(CompanyHolidayAdminService::class)]
#[CoversClass(HolidayOverrideAdminService::class)]
#[CoversClass(BlackoutPeriodAdminService::class)]
#[CoversClass(DepartmentAdminService::class)]
#[CoversClass(LocationAdminService::class)]
#[CoversClass(CompanySettingsService::class)]
final class MasterDataAdminServicesTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(EntityManagerInterface): object, object}>
     */
    public static function creatable(): iterable
    {
        $company = new Company('Acme GmbH');
        $location = new Location($company, 'HQ', 'DE', 'DE-BE', 'Berlin');

        yield 'absence type' => [
            static fn (EntityManagerInterface $em): object => new AbsenceTypeAdminService($em),
            new AbsenceType($company, 'Urlaub', true, true, '#3B82F6'),
        ];
        yield 'company holiday' => [
            static fn (EntityManagerInterface $em): object => new CompanyHolidayAdminService($em),
            new CompanyHoliday($company, new \DateTimeImmutable('2026-12-24'), 'Heiligabend'),
        ];
        yield 'holiday override' => [
            static fn (EntityManagerInterface $em): object => new HolidayOverrideAdminService($em),
            new HolidayOverride($company, FederalState::Bayern, new \DateTimeImmutable('2026-08-15'), 'Mariä Himmelfahrt', HolidayOverrideType::Added, $location),
        ];
        yield 'blackout period' => [
            static fn (EntityManagerInterface $em): object => new BlackoutPeriodAdminService($em),
            new BlackoutPeriod($company, new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'), 'Jahresabschluss', new \DateTimeImmutable('2026-01-01')),
        ];
        yield 'department' => [
            static fn (EntityManagerInterface $em): object => new DepartmentAdminService($em),
            new Department($company, 'Vertrieb'),
        ];
        yield 'location' => [
            static fn (EntityManagerInterface $em): object => new LocationAdminService($em),
            $location,
        ];
    }

    /**
     * @return iterable<string, array{\Closure(EntityManagerInterface): object, object}>
     */
    public static function savable(): iterable
    {
        yield from self::creatable();
        yield 'company settings' => [
            static fn (EntityManagerInterface $em): object => new CompanySettingsService($em),
            new Company('Acme GmbH'),
        ];
    }

    /**
     * @return iterable<string, array{\Closure(EntityManagerInterface): object, object}>
     */
    public static function deletable(): iterable
    {
        foreach (self::creatable() as $name => $case) {
            if ('location' !== $name) {
                yield $name => $case;
            }
        }
    }

    /**
     * @param \Closure(EntityManagerInterface): object $factory
     */
    #[Test]
    #[DataProvider('creatable')]
    public function createPersistsTheNewEntityAndFlushes(\Closure $factory, object $entity): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $service = $factory($entityManager);
        \assert(method_exists($service, 'create'));

        $service->create($entity);

        self::assertSame([['persist', $entity], ['flush']], $log->calls());
    }

    /**
     * @param \Closure(EntityManagerInterface): object $factory
     */
    #[Test]
    #[DataProvider('savable')]
    public function saveFlushesTheChangesWithoutPersistingAgain(\Closure $factory, object $entity): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $service = $factory($entityManager);
        \assert(method_exists($service, 'save'));

        $service->save($entity);

        self::assertSame(['flush'], $log->names());
    }

    /**
     * @param \Closure(EntityManagerInterface): object $factory
     */
    #[Test]
    #[DataProvider('deletable')]
    public function deleteRemovesTheEntityAndFlushes(\Closure $factory, object $entity): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $log = EntityManagerCallLog::attachTo($entityManager);
        $service = $factory($entityManager);
        \assert(method_exists($service, 'delete'));

        $service->delete($entity);

        self::assertSame([['remove', $entity], ['flush']], $log->calls());
    }
}
