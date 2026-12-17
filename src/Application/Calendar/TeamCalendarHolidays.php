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

namespace App\Application\Calendar;

use App\Domain\Calculator\HolidayCalculator;
use App\Domain\Entity\Company;
use App\Domain\Enum\FederalState;
use App\Domain\Repository\CompanyHolidayRepository;
use App\Domain\ValueObject\HolidayScope;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Holidays shown in the team calendar, covering the current year ± 1:
 * national public holidays (state-independent) and the company's own
 * holidays. Regional holidays are omitted intentionally — the team calendar
 * has no single federal state context.
 */
final readonly class TeamCalendarHolidays
{
    public function __construct(
        private HolidayCalculator $holidayCalculator,
        private CompanyHolidayRepository $companyHolidayRepository,
        private TranslatorInterface $translator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<array{date: string, name: string}>
     */
    public function forCompany(Company $company): array
    {
        $currentYear = (int) $this->clock->now()->format('Y');
        $years = [$currentYear - 1, $currentYear, $currentYear + 1];
        $seen = [];
        $result = [];

        foreach ($years as $year) {
            // Any state works here — national holidays are state-independent.
            $holidays = $this->holidayCalculator->calculate($year, FederalState::NordrheinWestfalen);
            foreach ($holidays as $holiday) {
                if (HolidayScope::National !== $holiday->scope) {
                    continue;
                }
                $key = $holiday->date->format('Y-m-d');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $result[] = ['date' => $key, 'name' => $this->translator->trans($holiday->nameKey)];
            }
        }

        foreach ($years as $year) {
            foreach ($this->companyHolidayRepository->findByCompanyAndYear($company, $year) as $ch) {
                $key = $ch->getDate()->format('Y-m-d');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $result[] = ['date' => $key, 'name' => $ch->getName()];
            }
        }

        return $result;
    }
}
