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

namespace App\Presentation\Form;

use App\Application\Input\InputValue;
use App\Domain\Calculator\ProRataEntitlementCalculator;
use App\Domain\Entity\Company;
use App\Domain\Entity\Department;
use App\Domain\Entity\Employee;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\Weekday;
use App\Domain\ValueObject\WorkSchedule;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Moves data between EmployeeType and the Employee entity: prefill for the
 * edit screen, a new Employee from the create form, updates from the edit
 * form, and the pro-rata hint the form shows next to the join date.
 *
 * Validation failures surface as \InvalidArgumentException, which the
 * controller turns into a form error.
 */
final readonly class EmployeeFormMapper
{
    public function __construct(
        private ProRataEntitlementCalculator $proRataCalculator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    public function createEmployee(FormInterface $form, Company $company, string $employeeNumber): Employee
    {
        $employee = new Employee(
            $company,
            InputValue::string($form->get('fullName')->getData()),
            $employeeNumber,
            $this->requireLocation($form),
            $this->buildSchedule($form),
            $this->requireDate($form, 'joinedAt'),
            $this->optionalUser($form),
            $this->optionalDate($form, 'leftAt'),
        );

        $employee->updateProbationEndsAt($this->optionalDate($form, 'probationEndsAt'));
        $employee->assignToDepartment($this->optionalDepartment($form));

        return $employee;
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    public function applyToEmployee(FormInterface $form, Employee $employee): void
    {
        $employee->rename(InputValue::string($form->get('fullName')->getData()));
        $employee->reassignLocation($this->requireLocation($form));
        $employee->updateSchedule($this->buildSchedule($form));
        $employee->updateJoinedAt($this->requireDate($form, 'joinedAt'));

        $leftAt = $this->optionalDate($form, 'leftAt');
        if (null !== $leftAt) {
            $employee->markLeft($leftAt);
        }

        $user = $this->optionalUser($form);
        if (null === $user && $employee->hasUser()) {
            $employee->unlinkUser();
        } elseif (null !== $user && $user !== $employee->getUser()) {
            $employee->linkUser($user);
        }

        $employee->updateProbationEndsAt($this->optionalDate($form, 'probationEndsAt'));
        $employee->assignToDepartment($this->optionalDepartment($form));
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    public function prefill(FormInterface $form, Employee $employee): void
    {
        $schedule = $employee->getWorkSchedule();

        $form->get('fullName')->setData($employee->getFullName());
        $form->get('employeeNumber')->setData($employee->getEmployeeNumber());
        $form->get('location')->setData($employee->getLocation());
        $form->get('weeklyHours')->setData($schedule->weeklyHours());
        $form->get('workingDays')->setData(
            array_map(static fn (Weekday $d): int => $d->value, $schedule->workingDays()),
        );
        $form->get('joinedAt')->setData($employee->getJoinedAt());
        $form->get('probationEndsAt')->setData($employee->getProbationEndsAt());
        $form->get('leftAt')->setData($employee->getLeftAt());
        $form->get('user')->setData($employee->getUser());
        $form->get('department')->setData($employee->getDepartment());

        // Per-day fields always reflect the saved schedule so a switch to
        // manual mode in the UI starts from the current values.
        foreach (EmployeeType::weekdayFieldMap() as [$fieldName, $weekday]) {
            $hours = $schedule->hoursForDay($weekday);
            $form->get($fieldName)->setData($hours > 0.0 ? $hours : null);
        }

        $form->get('distributionMode')->setData(
            $this->isEvenlyDistributed($schedule) ? EmployeeType::MODE_AUTO : EmployeeType::MODE_MANUAL,
        );
    }

    /**
     * Returns pro-rata hint data for the employee edit form.
     *
     * Delegates month counting to ProRataEntitlementCalculator so both the
     * join-side and same-year exit-side are handled consistently and tested.
     * Probation is checked against actual elapsed days, not Zwölftel months.
     *
     * @return array{joinedAt: \DateTimeImmutable, effectiveMonths: int, year: int, probation: bool}|null
     */
    public function proRataHint(Employee $employee): ?array
    {
        $joinedAt = $employee->getJoinedAt();
        $joinYear = (int) $joinedAt->format('Y');

        $effectiveMonths = $this->proRataCalculator->effectiveMonthsForPeriod($joinedAt, $employee->getLeftAt(), $joinYear);
        if ($effectiveMonths >= 12 || 0 === $effectiveMonths) {
            return null;
        }

        $today = $this->clock->now()->setTime(0, 0);
        if ($joinYear < (int) $today->format('Y')) {
            return null;
        }

        return [
            'joinedAt' => $joinedAt,
            'effectiveMonths' => $effectiveMonths,
            'year' => $joinYear,
            'probation' => $employee->isInProbation($today),
        ];
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function buildSchedule(FormInterface $form): WorkSchedule
    {
        $weeklyHours = InputValue::float($form->get('weeklyHours')->getData());
        $mode = InputValue::string($form->get('distributionMode')->getData());

        if (EmployeeType::MODE_MANUAL === $mode) {
            $hoursPerDay = [];
            foreach (EmployeeType::weekdayFieldMap() as [$fieldName, $weekday]) {
                $value = $form->get($fieldName)->getData();
                if (null === $value) {
                    continue;
                }
                $hours = InputValue::float($value);
                if ($hours <= 0.0) {
                    continue;
                }
                $hoursPerDay[$weekday->value] = $hours;
            }

            return WorkSchedule::manual($weeklyHours, $hoursPerDay);
        }

        $dayValues = $form->get('workingDays')->getData();
        if (!\is_array($dayValues) || [] === $dayValues) {
            throw new \InvalidArgumentException('At least one working day is required.');
        }

        $days = [];
        foreach ($dayValues as $value) {
            $days[] = Weekday::from(InputValue::int($value));
        }

        return WorkSchedule::autoDistribute($weeklyHours, $days);
    }

    /**
     * True if every working day has the same hours (within the VO's epsilon
     * tolerance), the canonical "auto-distributed" shape. Anything uneven is
     * shown in manual mode so the admin sees the per-day breakdown they are
     * actually editing.
     */
    private function isEvenlyDistributed(WorkSchedule $schedule): bool
    {
        $days = $schedule->workingDays();
        if (\count($days) <= 1) {
            return true;
        }

        $reference = $schedule->hoursForDay($days[0]);
        foreach ($days as $day) {
            if (abs($schedule->hoursForDay($day) - $reference) > 0.01) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function requireLocation(FormInterface $form): Location
    {
        $location = $form->get('location')->getData();
        if (!$location instanceof Location) {
            throw new \InvalidArgumentException('A location is required.');
        }

        return $location;
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function optionalUser(FormInterface $form): ?User
    {
        $user = $form->get('user')->getData();

        return $user instanceof User ? $user : null;
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function optionalDepartment(FormInterface $form): ?Department
    {
        $department = $form->get('department')->getData();

        return $department instanceof Department ? $department : null;
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function requireDate(FormInterface $form, string $field): \DateTimeImmutable
    {
        $raw = $form->get($field)->getData();
        if (!$raw instanceof \DateTimeInterface) {
            throw new \InvalidArgumentException(\sprintf('%s is required.', $field));
        }

        return \DateTimeImmutable::createFromInterface($raw);
    }

    /**
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function optionalDate(FormInterface $form, string $field): ?\DateTimeImmutable
    {
        $raw = $form->get($field)->getData();
        if (!$raw instanceof \DateTimeInterface) {
            return null;
        }

        return \DateTimeImmutable::createFromInterface($raw);
    }
}
