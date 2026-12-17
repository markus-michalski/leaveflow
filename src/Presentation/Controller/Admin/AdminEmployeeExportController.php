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

namespace App\Presentation\Controller\Admin;

use App\Application\Company\CurrentCompanyResolver;
use App\Domain\Entity\Employee;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\EmployeeRepository;
use App\Presentation\Csv\CsvBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/employees', name: 'app_admin_employee_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEmployeeExportController extends AbstractController
{
    public function __construct(
        private readonly EmployeeRepository $employeeRepository,
        private readonly CurrentCompanyResolver $companies,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/export', name: 'export', methods: ['POST'])]
    public function export(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('employee-export', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $company = $this->companies->require();
        $today = $this->clock->now();

        $filter = $request->request->getString('filter', 'all');
        if (!\in_array($filter, ['active', 'inactive', 'all'], true)) {
            $filter = 'all';
        }

        $employees = $this->employeeRepository->findByCompanyAndStatus($company, $filter, $today);

        $filename = match ($filter) {
            'active' => 'mitarbeiter-aktive.csv',
            'inactive' => 'mitarbeiter-inaktive.csv',
            default => 'mitarbeiter-alle.csv',
        };

        return new Response(
            CsvBuilder::build($this->header(), $this->rows($employees, $today->setTime(0, 0)), ',', '\\'),
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => \sprintf('attachment; filename="%s"', $filename),
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function header(): array
    {
        return [
            $this->translator->trans('admin.employees.export.csv.name'),
            $this->translator->trans('admin.employees.export.csv.number'),
            $this->translator->trans('admin.employees.export.csv.location'),
            $this->translator->trans('admin.employees.export.csv.status'),
            $this->translator->trans('admin.employees.export.csv.weekly_hours'),
            $this->translator->trans('admin.employees.export.csv.joined_at'),
            $this->translator->trans('admin.employees.export.csv.left_at'),
            $this->translator->trans('admin.employees.export.csv.login'),
        ];
    }

    /**
     * @param list<Employee> $employees
     *
     * @return iterable<list<string>>
     */
    private function rows(array $employees, \DateTimeImmutable $day): iterable
    {
        foreach ($employees as $employee) {
            $isInactive = null !== $employee->getLeftAt() && $employee->getLeftAt() <= $day;

            yield array_map(CsvBuilder::sanitizeCell(...), [
                $employee->getFullName(),
                $employee->getEmployeeNumber(),
                $employee->getLocation()->getName(),
                $isInactive
                    ? $this->translator->trans('admin.employees.status.inactive')
                    : $this->translator->trans('admin.employees.status.active'),
                (string) $employee->getWorkSchedule()->weeklyHours(),
                $employee->getJoinedAt()->format('Y-m-d'),
                $employee->getLeftAt()?->format('Y-m-d') ?? '',
                $employee->getUser()?->getEmail() ?? '',
            ]);
        }
    }
}
