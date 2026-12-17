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

namespace App\Tests\Integration\Webhook;

use App\Application\Notification\Slack\SlackNotifierInterface;
use App\Application\Security\EncryptionServiceInterface;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\BlackoutPeriod;
use App\Domain\Entity\Company;
use App\Domain\Entity\Department;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveEntitlement;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\LeaveRequestAuditEntry;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\LeaveDayStatus;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\LeaveEntitlementType;
use App\Domain\Enum\LeaveRequestStatus;
use App\Domain\Enum\UserRole;
use App\Domain\Enum\Weekday;
use App\Domain\ValueObject\LeaveBreakdown;
use App\Domain\ValueObject\LeaveDay;
use App\Domain\ValueObject\WorkSchedule;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class SlackInteractiveControllerTest extends WebTestCase
{
    private const string SIGNING_SECRET = 'test-signing-secret';
    private const string LEAD_SLACK_ID = 'U0LEAD';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Company $company;
    private Employee $teamMember;
    private AbsenceType $urlaub;
    private LeaveRequest $pending;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function approveButtonApprovesThePendingRequest(): void
    {
        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Approved, $this->reloadedStatus());
    }

    #[Test]
    public function rejectButtonRejectsThePendingRequest(): void
    {
        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'actions' => [['action_id' => 'reject:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Rejected, $this->reloadedStatus());
    }

    #[Test]
    public function approvalReplacesTheOriginalSlackMessage(): void
    {
        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/1',
            self::callback(static fn (array $payload): bool => true === ($payload['replace_original'] ?? null)
                && \is_string($payload['text'] ?? null)
                && str_contains($payload['text'], 'Genehmigt')
                && str_contains($payload['text'], 'Max Lead')),
        );
        $this->useNotifier($notifier);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/1',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Approved, $this->reloadedStatus());
    }

    #[Test]
    public function rejectionReplacesTheOriginalSlackMessage(): void
    {
        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/2',
            self::callback(static fn (array $payload): bool => \is_string($payload['text'] ?? null)
                && str_contains($payload['text'], 'Abgelehnt')),
        );
        $this->useNotifier($notifier);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/2',
            'actions' => [['action_id' => 'reject:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Rejected, $this->reloadedStatus());
    }

    #[Test]
    public function approvalWithInsufficientBalanceAnswersWithAnErrorMessage(): void
    {
        $entitlement = $this->em->getRepository(LeaveEntitlement::class)->findOneBy(['employee' => $this->teamMember]);
        self::assertNotNull($entitlement);
        $entitlement->consume(235.0); // 5h left, the request needs 16h
        // Channel posting configured, so a decision message would go out.
        $this->company->setSlackBotToken(self::getContainer()->get(EncryptionServiceInterface::class)->encrypt('xoxb-test'));
        $this->company->setSlackChannelId('C0TEST');
        $this->em->flush();

        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::never())->method('postMessage');
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/3',
            self::callback(static fn (array $payload): bool => false === ($payload['replace_original'] ?? null)
                && \is_string($payload['text'] ?? null)
                && str_contains($payload['text'], 'Urlaubskontingent reicht')),
        );
        $this->useNotifier($notifier);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/3',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function approvalPostsTheDecisionToTheChannelAfterTheCommit(): void
    {
        $this->configureChannelPosting();
        $connection = $this->em->getConnection();
        $levelBefore = $connection->getTransactionNestingLevel();

        $levelAtPost = null;
        $statusAtPost = null;
        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('postMessage')->willReturnCallback(
            function () use ($connection, &$levelAtPost, &$statusAtPost): ?string {
                $levelAtPost = $connection->getTransactionNestingLevel();
                $statusAtPost = $connection->fetchOne('SELECT status FROM leave_requests WHERE id = ?', [$this->pending->getId()]);

                return null;
            },
        );
        $this->useNotifier($notifier);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('approved', $statusAtPost, 'The decision must be saved before it is announced.');
        self::assertSame($levelBefore, $levelAtPost, 'The decision must be committed before it is announced.');
    }

    #[Test]
    public function aFailedApprovalInAMultiActionPayloadStopsTheRemainingActions(): void
    {
        $entitlement = $this->em->getRepository(LeaveEntitlement::class)->findOneBy(['employee' => $this->teamMember]);
        self::assertNotNull($entitlement);
        $entitlement->consume(235.0); // 5h left, each request needs 16h
        $second = $this->createSecondPendingRequest();
        $this->em->flush();

        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/4',
            self::callback(static fn (array $payload): bool => \is_string($payload['text'] ?? null)
                && str_contains($payload['text'], 'Urlaubskontingent reicht')),
        );
        $this->useNotifier($notifier);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/4',
            'actions' => [
                ['action_id' => 'approve:'.$this->pending->getId()],
                ['action_id' => 'approve:'.$second->getId()],
            ],
        ]);

        // The closed EntityManager cannot save a second decision; the
        // webhook still answers normally, so Slack does not retry.
        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
        $reloaded = $this->em->find(LeaveRequest::class, $second->getId());
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::Pending, $reloaded->getStatus());
    }

    #[Test]
    public function aVersionConflictAnswersWithAConflictMessage(): void
    {
        $entitlement = $this->em->getRepository(LeaveEntitlement::class)->findOneBy(['employee' => $this->teamMember]);
        self::assertNotNull($entitlement);
        $entitlementId = $entitlement->getId();
        $this->em->flush();

        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/5',
            self::callback(static fn (array $payload): bool => false === ($payload['replace_original'] ?? null)
                && \is_string($payload['text'] ?? null)
                && str_contains($payload['text'], 'gleichzeitig geändert')),
        );
        $this->useNotifier($notifier);

        // Someone else books on the entitlement after the controller loaded
        // it: the version bump happens between load and flush.
        $connection = $this->em->getConnection();
        $listener = new class($connection, $entitlementId) {
            public function __construct(private readonly \Doctrine\DBAL\Connection $connection, private readonly ?int $id)
            {
            }

            public function onFlush(): void
            {
                $this->connection->executeStatement('UPDATE leave_entitlements SET version = version + 1 WHERE id = ?', [$this->id]);
            }
        };
        $this->em->getEventManager()->addEventListener(\Doctrine\ORM\Events::onFlush, $listener);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/5',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function unknownSlackUserCannotDecide(): void
    {
        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => 'U0STRANGER'],
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($response);
        self::assertIsString($response['text'] ?? null);
        self::assertStringContainsString('nicht mit LeaveFlow verknüpft', $response['text']);
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function ownRequestCannotBeDecidedAndTheReplyFollowsTheDefaultLocale(): void
    {
        $this->expectEphemeralReply('Du bist nicht berechtigt');

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => 'U0MEMBER'],
            'response_url' => 'https://hooks.slack.test/r/9',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function personalRepliesFollowTheLocaleOfTheActor(): void
    {
        $user = $this->teamMember->getUser();
        self::assertNotNull($user);
        $user->setLocale('en');
        $this->em->flush();
        $this->expectEphemeralReply('You are not allowed');

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => 'U0MEMBER'],
            'response_url' => 'https://hooks.slack.test/r/9',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function rejectionStoresTheReasonInTheDefaultLocale(): void
    {
        $lead = $this->em->getRepository(User::class)->findOneBy(['email' => 'lead@leaveflow.test']);
        self::assertNotNull($lead);
        $lead->setLocale('en');
        $this->em->flush();

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'actions' => [['action_id' => 'reject:'.$this->pending->getId()]],
        ]);

        self::assertSame(LeaveRequestStatus::Rejected, $this->reloadedStatus());
        $audit = $this->em->getRepository(LeaveRequestAuditEntry::class)->findOneBy([
            'leaveRequest' => $this->pending->getId(),
            'transition' => 'reject',
        ]);
        self::assertNotNull($audit);
        self::assertSame('Abgelehnt über Slack', $audit->getReason());
    }

    #[Test]
    public function modalSubmissionWithMissingFieldsAnswersWithAFieldError(): void
    {
        $this->postModal(['absence_type' => ['value' => ['selected_option' => ['value' => (string) $this->urlaub->getId()]]]]);

        self::assertSame(
            ['response_action' => 'errors', 'errors' => ['absence_type' => 'Bitte alle Felder ausfüllen.']],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function modalSubmissionWithEndBeforeStartAnswersInTheLocaleOfTheEmployee(): void
    {
        $user = $this->teamMember->getUser();
        self::assertNotNull($user);
        $user->setLocale('en');
        $this->em->flush();

        $this->postModal([
            'absence_type' => ['value' => ['selected_option' => ['value' => (string) $this->urlaub->getId()]]],
            'start_date' => ['value' => ['selected_date' => '2099-08-04']],
            'end_date' => ['value' => ['selected_date' => '2099-08-03']],
        ]);

        self::assertSame(
            ['response_action' => 'errors', 'errors' => ['end_date' => 'The end date must not be before the start date.']],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function modalSubmissionFromAnUnknownSlackUserIsRejected(): void
    {
        $this->post([
            'type' => 'view_submission',
            'user' => ['id' => 'U0STRANGER'],
            'view' => ['callback_id' => 'leave_request_submit'],
        ]);

        self::assertSame(
            ['response_action' => 'errors', 'errors' => ['absence_type' => 'Dein Slack-Account ist nicht mit LeaveFlow verknüpft.']],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function payloadWithoutTypeIsAnsweredWithAnEmptyObject(): void
    {
        $this->post(['user' => ['id' => self::LEAD_SLACK_ID]]);

        self::assertResponseIsSuccessful();
        self::assertSame('[]', (string) $this->client->getResponse()->getContent());
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function modalSubmissionCreatesALeaveRequest(): void
    {
        $this->post([
            'type' => 'view_submission',
            'user' => ['id' => 'U0MEMBER'],
            'view' => [
                'callback_id' => 'leave_request_submit',
                'state' => ['values' => [
                    'absence_type' => ['value' => ['selected_option' => ['value' => (string) $this->urlaub->getId()]]],
                    'start_date' => ['value' => ['selected_date' => '2099-08-03']],
                    'end_date' => ['value' => ['selected_date' => '2099-08-04']],
                ]],
            ],
        ]);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"clear"', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        $created = $this->em->getRepository(LeaveRequest::class)->findOneBy([
            'startDate' => new \DateTimeImmutable('2099-08-03'),
        ]);
        self::assertNotNull($created);
        self::assertSame('Jane Member', $created->getEmployee()->getFullName());
    }

    #[Test]
    public function modalSubmissionWithAnotherCallbackIsIgnored(): void
    {
        $this->post([
            'type' => 'view_submission',
            'user' => ['id' => 'U0MEMBER'],
            'view' => ['callback_id' => 'something_else'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('[]', (string) $this->client->getResponse()->getContent());
    }

    #[Test]
    public function requestWithoutValidSignatureIsForbidden(): void
    {
        $body = http_build_query(['payload' => json_encode(['type' => 'block_actions'], \JSON_THROW_ON_ERROR)]);
        $this->client->request('POST', '/webhook/slack/interactive', [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) time(),
            'HTTP_X_SLACK_SIGNATURE' => 'v0=deadbeef',
        ], $body);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    #[Test]
    public function theReplacedChannelMessageStaysInTheDefaultLocaleForAnEnglishApprover(): void
    {
        $leadUser = $this->em->getRepository(User::class)->findOneBy(['slackUserId' => self::LEAD_SLACK_ID]);
        self::assertNotNull($leadUser);
        $leadUser->setLocale('en');
        $this->em->flush();

        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/3',
            ['replace_original' => true, 'text' => 'Genehmigt ✓ von Max Lead'],
        );
        $this->useNotifier($notifier);

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/3',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function anAdminWithoutADepartmentMayDecide(): void
    {
        $this->addSlackEmployee('U0ADMIN', 'Ada Admin', UserRole::Admin);
        $this->em->flush();

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => 'U0ADMIN'],
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertSame(LeaveRequestStatus::Approved, $this->reloadedStatus());
    }

    #[Test]
    public function theDeputyOfTheDepartmentMayDecide(): void
    {
        $deputy = $this->addSlackEmployee('U0DEPUTY', 'Dana Deputy', UserRole::Employee);
        $department = $this->teamMember->getDepartment();
        self::assertNotNull($department);
        $department->assignDeputy($deputy);
        $this->em->flush();

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => 'U0DEPUTY'],
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertSame(LeaveRequestStatus::Approved, $this->reloadedStatus());
    }

    #[Test]
    public function aColleagueWhoIsNeitherLeadNorDeputyMayNotDecide(): void
    {
        $colleague = $this->addSlackEmployee('U0COLL', 'Carl Colleague', UserRole::Employee);
        $colleague->assignToDepartment($this->teamMember->getDepartment());
        $this->em->flush();
        $this->expectEphemeralReply('nicht berechtigt');

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => 'U0COLL'],
            'response_url' => 'https://hooks.slack.test/r/9',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function theLeadOfADeactivatedDepartmentMayNotDecide(): void
    {
        $department = $this->teamMember->getDepartment();
        self::assertNotNull($department);
        $department->deactivate();
        $this->em->flush();
        $this->expectEphemeralReply('nicht berechtigt');

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/9',
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);

        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    #[Test]
    public function decidingARequestThatIsNoLongerPendingAnswersWithAnEphemeralHint(): void
    {
        $this->expectEphemeralReply('nicht mehr geändert');
        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'actions' => [['action_id' => 'approve:'.$this->pending->getId()]],
        ]);
        self::assertSame(LeaveRequestStatus::Approved, $this->reloadedStatus());

        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'response_url' => 'https://hooks.slack.test/r/9',
            'actions' => [['action_id' => 'reject:'.$this->pending->getId()]],
        ]);

        self::assertSame(LeaveRequestStatus::Approved, $this->reloadedStatus());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ignoredActionIds(): iterable
    {
        yield 'unknown transition' => ['frobnicate:%d'];
        yield 'no separator' => ['approve'];
        yield 'zero id' => ['approve:0'];
        yield 'negative id' => ['approve:-3'];
        yield 'not a number' => ['approve:abc'];
        yield 'unknown request' => ['approve:999999'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('ignoredActionIds')]
    public function malformedOrUnknownActionsLeaveTheRequestUntouched(string $actionId): void
    {
        $this->post([
            'type' => 'block_actions',
            'user' => ['id' => self::LEAD_SLACK_ID],
            'actions' => [['action_id' => \sprintf($actionId, $this->pending->getId())]],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(LeaveRequestStatus::Pending, $this->reloadedStatus());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>}>
     */
    public static function invalidModalInputs(): iterable
    {
        yield 'absence type of nobody' => [
            ['absence_type' => 999999, 'start_date' => '2099-08-03', 'end_date' => '2099-08-04'],
            ['absence_type' => 'Ungültige Abwesenheitsart.'],
        ];
        yield 'unparsable date' => [
            ['absence_type' => 'urlaub', 'start_date' => 'garbage', 'end_date' => '2099-08-04'],
            ['start_date' => 'Ungültiges Datumsformat.'],
        ];
        yield 'start in the past' => [
            ['absence_type' => 'urlaub', 'start_date' => '2000-01-03', 'end_date' => '2000-01-04'],
            ['start_date' => 'Anträge können nicht rückwirkend gestellt werden. Wende dich an die Administration, falls eine Korrektur nötig ist.'],
        ];
        yield 'year without an entitlement' => [
            ['absence_type' => 'urlaub', 'start_date' => '2098-08-04', 'end_date' => '2098-08-05'],
            ['start_date' => 'Für 2098 wurde noch kein Urlaubsanspruch angelegt. Bitte wende dich an die Administration.'],
        ];
        yield 'more days than the entitlement' => [
            ['absence_type' => 'urlaub', 'start_date' => '2099-09-01', 'end_date' => '2099-10-30'],
            ['start_date' => 'Nicht genügend Urlaubstage verfügbar.'],
        ];
    }

    /**
     * @param array{absence_type: int|string, start_date: string, end_date: string} $input
     * @param array<string, string>                                                  $expectedErrors
     */
    #[Test]
    #[DataProvider('invalidModalInputs')]
    public function modalSubmissionReportsTheErrorOnTheRightField(array $input, array $expectedErrors): void
    {
        $typeId = 'urlaub' === $input['absence_type'] ? (string) $this->urlaub->getId() : (string) $input['absence_type'];

        $this->postModal([
            'absence_type' => ['value' => ['selected_option' => ['value' => $typeId]]],
            'start_date' => ['value' => ['selected_date' => $input['start_date']]],
            'end_date' => ['value' => ['selected_date' => $input['end_date']]],
        ]);

        self::assertSame(
            ['response_action' => 'errors', 'errors' => $expectedErrors],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function modalSubmissionInsideABlackoutPeriodIsRejectedOnTheStartDate(): void
    {
        $this->em->persist(new BlackoutPeriod(
            company: $this->company,
            startDate: new \DateTimeImmutable('2099-09-20'),
            endDate: new \DateTimeImmutable('2099-09-25'),
            reason: 'Inventur',
            now: new \DateTimeImmutable('2099-01-01 09:00:00'),
        ));
        $this->em->flush();

        $this->postModal([
            'absence_type' => ['value' => ['selected_option' => ['value' => (string) $this->urlaub->getId()]]],
            'start_date' => ['value' => ['selected_date' => '2099-09-21']],
            'end_date' => ['value' => ['selected_date' => '2099-09-22']],
        ]);

        self::assertSame(
            ['response_action' => 'errors', 'errors' => ['start_date' => 'Der gewählte Zeitraum überschneidet eine Sperrfrist: Inventur.']],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function modalSubmissionWithAnAbsenceTypeOfAnotherCompanyIsRejected(): void
    {
        $other = new Company('Other GmbH', 30);
        $this->em->persist($other);
        $foreign = new AbsenceType($other, 'Fremd', true, true, '#000000');
        $this->em->persist($foreign);
        $this->em->flush();

        $this->postModal([
            'absence_type' => ['value' => ['selected_option' => ['value' => (string) $foreign->getId()]]],
            'start_date' => ['value' => ['selected_date' => '2099-08-03']],
            'end_date' => ['value' => ['selected_date' => '2099-08-04']],
        ]);

        self::assertSame(
            ['response_action' => 'errors', 'errors' => ['absence_type' => 'Ungültige Abwesenheitsart.']],
            json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    private function addSlackEmployee(string $slackId, string $name, UserRole $role): Employee
    {
        $user = new User($this->company, strtolower($slackId).'@leaveflow.test', $role);
        $user->setSlackUserId($slackId);
        $this->em->persist($user);
        $employee = new Employee(
            company: $this->company,
            fullName: $name,
            employeeNumber: 'EMP-'.$slackId,
            location: $this->teamMember->getLocation(),
            workSchedule: WorkSchedule::standardFullTime(),
            joinedAt: new \DateTimeImmutable('2019-01-01'),
            user: $user,
        );
        $this->em->persist($employee);

        return $employee;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(array $payload): void
    {
        $fields = ['payload' => json_encode($payload, \JSON_THROW_ON_ERROR)];
        // Slack signs the raw form-encoded body; the controller reads the parsed field.
        $body = http_build_query($fields);
        $timestamp = (string) time();
        $signature = 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$body}", self::SIGNING_SECRET);

        $this->client->request('POST', '/webhook/slack/interactive', $fields, [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_X_SLACK_REQUEST_TIMESTAMP' => $timestamp,
            'HTTP_X_SLACK_SIGNATURE' => $signature,
        ], $body);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function postModal(array $values): void
    {
        $this->post([
            'type' => 'view_submission',
            'user' => ['id' => 'U0MEMBER'],
            'view' => ['callback_id' => 'leave_request_submit', 'state' => ['values' => $values]],
        ]);
        self::assertResponseIsSuccessful();
    }

    private function expectEphemeralReply(string $text): void
    {
        $notifier = $this->createMock(SlackNotifierInterface::class);
        $notifier->expects(self::once())->method('sendResponseUrl')->with(
            'https://hooks.slack.test/r/9',
            self::callback(static fn (array $payload): bool => 'ephemeral' === ($payload['response_type'] ?? null)
                && \is_string($payload['text'] ?? null)
                && str_contains($payload['text'], $text)),
        );
        $this->useNotifier($notifier);
    }

    private function configureChannelPosting(): void
    {
        $this->company->setSlackBotToken(self::getContainer()->get(EncryptionServiceInterface::class)->encrypt('xoxb-test'));
        $this->company->setSlackChannelId('C0TEST');
        $this->em->flush();
    }

    private function createSecondPendingRequest(): LeaveRequest
    {
        $request = new LeaveRequest(
            employee: $this->teamMember,
            absenceType: $this->urlaub,
            startDate: new \DateTimeImmutable('2099-08-03'),
            endDate: new \DateTimeImmutable('2099-08-04'),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2099-04-02 09:00:00'),
        );
        $request->applyBreakdown(new LeaveBreakdown([
            new LeaveDay(new \DateTimeImmutable('2099-08-03'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-08-04'), 8.0, LeaveDayStatus::Working),
        ]));
        $this->em->persist($request);

        return $request;
    }

    private function useNotifier(SlackNotifierInterface $notifier): void
    {
        $this->client->disableReboot();
        self::getContainer()->set(SlackNotifierInterface::class, $notifier);
    }

    private function reloadedStatus(): LeaveRequestStatus
    {
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $this->pending->getId());
        self::assertNotNull($reloaded);

        return $reloaded->getStatus();
    }

    private function seed(): void
    {
        $encryption = self::getContainer()->get(EncryptionServiceInterface::class);

        $this->company = new Company('Acme GmbH', 36);
        $this->company->enableSlack();
        $this->company->setSlackSigningSecret($encryption->encrypt(self::SIGNING_SECRET));
        $this->em->persist($this->company);

        $location = new Location($this->company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);

        $schedule = WorkSchedule::autoDistribute(40.0, [
            Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday,
        ]);

        $leadUser = new User($this->company, 'lead@leaveflow.test', UserRole::Manager);
        $leadUser->setSlackUserId(self::LEAD_SLACK_ID);
        $this->em->persist($leadUser);
        $lead = new Employee(
            company: $this->company,
            fullName: 'Max Lead',
            employeeNumber: 'EMP-LEAD',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2018-01-01'),
            user: $leadUser,
        );
        $this->em->persist($lead);

        $memberUser = new User($this->company, 'member@leaveflow.test', UserRole::Employee);
        $memberUser->setSlackUserId('U0MEMBER');
        $this->em->persist($memberUser);
        $this->teamMember = new Employee(
            company: $this->company,
            fullName: 'Jane Member',
            employeeNumber: 'EMP-MEM',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2020-01-01'),
            user: $memberUser,
        );
        $this->em->persist($this->teamMember);

        $department = new Department($this->company, 'Engineering', lead: $lead);
        $this->em->persist($department);
        $lead->assignToDepartment($department);
        $this->teamMember->assignToDepartment($department);

        $this->urlaub = new AbsenceType($this->company, 'Urlaub', true, true, '#3B82F6');
        $this->em->persist($this->urlaub);

        $this->em->persist(new LeaveEntitlement($this->teamMember, 2099, LeaveEntitlementType::Regular, 240.0));

        $this->pending = new LeaveRequest(
            employee: $this->teamMember,
            absenceType: $this->urlaub,
            startDate: new \DateTimeImmutable('2099-07-06'),
            endDate: new \DateTimeImmutable('2099-07-07'),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2099-04-01 09:00:00'),
        );
        $this->pending->applyBreakdown(new LeaveBreakdown([
            new LeaveDay(new \DateTimeImmutable('2099-07-06'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-07'), 8.0, LeaveDayStatus::Working),
        ]));
        $this->em->persist($this->pending);

        $this->em->flush();
    }
}
