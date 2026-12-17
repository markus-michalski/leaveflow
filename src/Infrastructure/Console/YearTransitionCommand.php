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

namespace App\Infrastructure\Console;

use App\Application\Entitlement\YearTransitionServiceInterface;
use App\Application\Entitlement\YearTransitionStatus;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates carryover entitlements from the given source year to the next year.
 *
 * Intended to be run manually once per year-end by an admin:
 *     bin/console app:entitlement:year-transition --year=2026
 *
 * `--dry-run` prints the report without persisting. Existing Carryover rows
 * for the target year are left untouched — rerun the command after manually
 * deleting them if you need to retry.
 */
#[AsCommand(
    name: 'app:entitlement:year-transition',
    description: 'Create carryover leave entitlements from remaining Regular balances.',
)]
final class YearTransitionCommand extends Command
{
    public function __construct(
        private readonly YearTransitionServiceInterface $service,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'year',
                null,
                InputOption::VALUE_REQUIRED,
                'Source year whose Regular entitlements are rolled over (defaults to last year).',
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Compute and print the report without persisting changes.',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $yearOption = $input->getOption('year');
        if (null === $yearOption) {
            $sourceYear = (int) $this->clock->now()->format('Y') - 1;
        } elseif (\is_string($yearOption) && 1 === preg_match('/^[1-9]\d{3}\z/', $yearOption)) {
            $sourceYear = (int) $yearOption;
        } else {
            $io->error('The --year option must be a four-digit year, e.g. 2026.');

            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $io->title(\sprintf(
            'Year transition %d → %d%s',
            $sourceYear,
            $sourceYear + 1,
            $dryRun ? ' (dry run)' : '',
        ));

        try {
            $entries = $this->service->transition($sourceYear, $dryRun);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        if ([] === $entries) {
            $io->info('No Regular entitlements found for source year — nothing to do.');

            return Command::SUCCESS;
        }

        $rows = array_map(
            static fn ($entry) => [
                $entry->employee->getFullName(),
                $entry->employee->getEmployeeNumber(),
                number_format($entry->hoursCarriedOver, 2, '.', ''),
                $entry->status->value,
            ],
            $entries,
        );
        $io->table(['Employee', 'Nr.', 'Hours', 'Status'], $rows);

        $created = array_filter($entries, static fn ($e): bool => YearTransitionStatus::Created === $e->status);
        $skippedEmpty = array_filter($entries, static fn ($e): bool => YearTransitionStatus::SkippedEmptyBalance === $e->status);
        $skippedExists = array_filter($entries, static fn ($e): bool => YearTransitionStatus::SkippedAlreadyExists === $e->status);

        $io->success(\sprintf(
            '%s%d created, %d skipped (empty balance), %d skipped (carryover already exists).',
            $dryRun ? 'Dry run: ' : '',
            \count($created),
            \count($skippedEmpty),
            \count($skippedExists),
        ));

        return Command::SUCCESS;
    }
}
