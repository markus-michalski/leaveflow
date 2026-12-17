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

namespace App\Application\Notification\Slack;

use App\Application\Calendar\BlackoutPeriodViolationException;
use App\Application\Input\InputValue;
use App\Application\Leave\BackdatedLeaveRequestException;
use App\Application\Leave\InsufficientLeaveBalanceException;
use App\Application\Leave\LeaveRequestService;
use App\Application\Leave\NoEntitlementForYearException;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Repository\AbsenceTypeRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Modal submission of the /urlaub slash command (Slack `view_submission`
 * payload with callback id `leave_request_submit`). Field errors go back to
 * the modal in the employee's LeaveFlow locale.
 */
final readonly class SlackLeaveRequestSubmissionHandler
{
    public function __construct(
        private SlackUserResolver $userResolver,
        private AbsenceTypeRepository $absenceTypeRepository,
        private LeaveRequestService $leaveRequestService,
        private TranslatorInterface $translator,
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> the immediate JSON answer to Slack
     */
    public function handle(array $payload): array
    {
        /** @var array<string, mixed> $view */
        $view = (array) ($payload['view'] ?? []);
        if ('leave_request_submit' !== InputValue::string($view['callback_id'] ?? null)) {
            return [];
        }

        /** @var array<string, mixed> $slackUser */
        $slackUser = (array) ($payload['user'] ?? []);
        $employee = $this->userResolver->resolveEmployee(InputValue::string($slackUser['id'] ?? null));
        if (null === $employee) {
            return $this->error('absence_type', 'slack.interactive.not_linked_short', $this->defaultLocale);
        }
        $locale = $employee->getUser()?->getLocale() ?? $this->defaultLocale;

        /** @var array<string, mixed> $state */
        $state = (array) ($view['state'] ?? []);
        /** @var array<string, array<string, mixed>> $values */
        $values = (array) ($state['values'] ?? []);

        $absenceTypeId = (int) $this->readSelectedOption($values, 'absence_type');
        $startDateStr = $this->readSelectedDate($values, 'start_date') ?? '';
        $endDateStr = $this->readSelectedDate($values, 'end_date') ?? '';

        if (0 === $absenceTypeId || '' === $startDateStr || '' === $endDateStr) {
            return $this->error('absence_type', 'slack.interactive.missing_fields', $locale);
        }

        $absenceType = $this->absenceTypeRepository->find($absenceTypeId);
        if (null === $absenceType || $absenceType->getCompany() !== $employee->getCompany()) {
            return $this->error('absence_type', 'slack.interactive.invalid_absence_type', $locale);
        }

        try {
            $startDate = new \DateTimeImmutable($startDateStr);
            $endDate = new \DateTimeImmutable($endDateStr);
        } catch (\Throwable) {
            return $this->error('start_date', 'slack.interactive.invalid_date', $locale);
        }

        if ($endDate < $startDate) {
            return $this->error('end_date', 'slack.interactive.end_before_start', $locale);
        }

        try {
            $this->leaveRequestService->create($employee, $absenceType, $startDate, $endDate, LeaveDayType::FullDay);
        } catch (InsufficientLeaveBalanceException) {
            return $this->error('start_date', 'slack.interactive.insufficient_balance', $locale);
        } catch (BackdatedLeaveRequestException) {
            return $this->error('start_date', 'my.leave_requests.error.backdated', $locale);
        } catch (BlackoutPeriodViolationException $e) {
            $reasons = implode(', ', array_map(static fn ($period) => $period->getReason(), $e->blackoutPeriods));

            return $this->error('start_date', 'my.leave_requests.error.blackout_period', $locale, ['%reasons%' => $reasons]);
        } catch (NoEntitlementForYearException $e) {
            return $this->error('start_date', 'my.leave_requests.error.no_entitlement_for_year', $locale, ['%year%' => (string) $e->year]);
        } catch (\InvalidArgumentException $e) {
            return ['response_action' => 'errors', 'errors' => ['start_date' => $e->getMessage()]];
        }

        return ['response_action' => 'clear'];
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array{response_action: string, errors: array<string, string>}
     */
    private function error(string $blockId, string $messageKey, string $locale, array $parameters = []): array
    {
        return [
            'response_action' => 'errors',
            'errors' => [$blockId => $this->translator->trans($messageKey, $parameters, null, $locale)],
        ];
    }

    /**
     * Safely reads a datepicker value from Slack's view.state.values structure.
     * Structure: values[block_id][action_id] = {type: 'datepicker', selected_date: '…'}
     *
     * @param array<string, mixed> $values
     */
    private function readSelectedDate(array $values, string $blockId): ?string
    {
        $input = $this->readInput($values, $blockId);
        $date = $input['selected_date'] ?? null;

        return \is_string($date) && '' !== $date ? $date : null;
    }

    /**
     * Safely reads a static_select value from Slack's view.state.values structure.
     * Structure: values[block_id][action_id] = {type: 'static_select', selected_option: {value: '…'}}
     *
     * @param array<string, mixed> $values
     */
    private function readSelectedOption(array $values, string $blockId): ?string
    {
        $option = $this->readInput($values, $blockId)['selected_option'] ?? null;
        if (!\is_array($option)) {
            return null;
        }
        $value = $option['value'] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    private function readInput(array $values, string $blockId): array
    {
        $block = $values[$blockId] ?? null;
        $input = \is_array($block) ? ($block['value'] ?? null) : null;

        return \is_array($input) ? $input : [];
    }
}
