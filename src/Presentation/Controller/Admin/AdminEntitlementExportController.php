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
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\Enum\UserRole;
use App\Domain\Repository\LeaveEntitlementRepository;
use App\Presentation\Csv\CsvBuilder;
use App\Presentation\Http\YearQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/admin/entitlements', name: 'app_admin_entitlement_')]
#[IsGranted(UserRole::ROLE_ADMIN)]
final class AdminEntitlementExportController extends AbstractController
{
    public function __construct(
        private readonly LeaveEntitlementRepository $repository,
        private readonly CurrentCompanyResolver $companies,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/export.csv', name: 'export_csv', methods: ['GET'])]
    public function exportCsv(Request $request): Response
    {
        $company = $this->companies->require();

        $selectedYear = YearQuery::fromRequest($request, (int) $this->clock->now()->format('Y'));

        $entries = $this->repository->findByCompanyAndYear($company, $selectedYear);

        $filename = \sprintf(
            'leaveflow-urlaubskonten-%s.csv',
            null === $selectedYear ? 'alle-jahre' : (string) $selectedYear,
        );

        return new Response(
            CsvBuilder::build($this->header(), $this->rows($entries), ';', ''),
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => \sprintf('attachment; filename="%s"', $filename),
                'Cache-Control' => 'private, no-store',
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function header(): array
    {
        return [
            $this->translator->trans('admin.entitlements.export.col.employee'),
            $this->translator->trans('admin.entitlements.export.col.employee_number'),
            $this->translator->trans('admin.entitlements.export.col.year'),
            $this->translator->trans('admin.entitlements.export.col.type'),
            $this->translator->trans('admin.entitlements.export.col.granted'),
            $this->translator->trans('admin.entitlements.export.col.used'),
            $this->translator->trans('admin.entitlements.export.col.remaining'),
            $this->translator->trans('admin.entitlements.export.col.expires_at'),
        ];
    }

    /**
     * @param iterable<LeaveEntitlement> $entries
     *
     * @return iterable<list<string>>
     */
    private function rows(iterable $entries): iterable
    {
        foreach ($entries as $entry) {
            $employee = $entry->getEmployee();

            yield [
                CsvBuilder::sanitizeCell($employee->getFullName()),
                CsvBuilder::sanitizeCell($employee->getEmployeeNumber()),
                (string) $entry->getYear(),
                LeaveEntitlementType::Regular === $entry->getType()
                    ? $this->translator->trans('admin.entitlements.type.regular')
                    : $this->translator->trans('admin.entitlements.type.carryover'),
                number_format($entry->getHoursGranted(), 2, ',', ''),
                number_format($entry->getHoursUsed(), 2, ',', ''),
                number_format($entry->getHoursRemaining(), 2, ',', ''),
                $entry->getExpiresAt()?->format('Y-m-d') ?? '',
            ];
        }
    }
}
