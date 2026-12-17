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

namespace App\Tests\Integration\Manager;

use App\DataFixtures\AppFixtures;
use App\Domain\Entity\AbsenceType;
use App\Domain\Entity\Company;
use App\Domain\Entity\Department;
use App\Domain\Entity\Employee;
use App\Domain\Entity\LeaveRequest;
use App\Domain\Entity\LeaveRequestAuditEntry;
use App\Domain\Entity\Location;
use App\Domain\Entity\User;
use App\Domain\Enum\LeaveDayStatus;
use App\Domain\Enum\LeaveDayType;
use App\Domain\Enum\LeaveRequestStatus;
use App\Domain\Enum\UserRole;
use App\Domain\Enum\Weekday;
use App\Domain\ValueObject\LeaveBreakdown;
use App\Domain\ValueObject\LeaveDay;
use App\Domain\ValueObject\WorkSchedule;
use App\Tests\Support\VersionBumpOnFlush;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ManagerApprovalControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Company $company;
    private Employee $leadEmployee;
    private Employee $deputyEmployee;
    private Employee $teamMember;
    private Employee $outsideEmployee;
    private AbsenceType $urlaub;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    #[Test]
    public function adminSeesAllPendingRequestsCompanyWide(): void
    {
        $this->storeRequest($this->teamMember);
        $this->storeRequest($this->outsideEmployee);
        $this->em->flush();

        $this->loginAs('admin@leaveflow.test');
        $this->client->request('GET', '/manager/approvals');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->client->getCrawler()->filter('[data-testid^="manager-approval-row-"]'));
    }

    #[Test]
    public function leadSeesOnlyTheirTeamsRequests(): void
    {
        $this->storeRequest($this->teamMember);
        $this->storeRequest($this->outsideEmployee);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('GET', '/manager/approvals');

        self::assertResponseIsSuccessful();
        // Only teamMember's request — outsideEmployee is in a different dept.
        self::assertCount(1, $this->client->getCrawler()->filter('[data-testid^="manager-approval-row-"]'));
    }

    #[Test]
    public function leadCannotSeeOwnRequestInApprovalList(): void
    {
        // Four-eyes: the lead's own request should NOT appear in their approval list.
        $this->storeRequest($this->leadEmployee);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('GET', '/manager/approvals');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="manager-approvals-empty"]');
    }

    #[Test]
    public function employeeIsForbidden(): void
    {
        $this->loginAs('member@leaveflow.test');

        $this->client->request('GET', '/manager/approvals');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    #[Test]
    public function leadCanApproveTeamMemberRequest(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');

        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/manager/approvals/'.$request->getId().'/approve"]')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');

        $this->em->clear();
        /** @var LeaveRequest $reloaded */
        $reloaded = $this->em->getRepository(LeaveRequest::class)->find($request->getId());
        self::assertSame(LeaveRequestStatus::Approved, $reloaded->getStatus());

        // Audit entry recorded with the lead as actor.
        $entries = $this->em->getRepository(LeaveRequestAuditEntry::class)->findAll();
        self::assertCount(1, $entries);
        self::assertSame('approve', $entries[0]->getTransition());
    }

    #[Test]
    public function approvalWithInsufficientBalanceShowsAnErrorAndNotifiesNobody(): void
    {
        // Only 16h left, the request needs 40h.
        $this->em->persist(new \App\Domain\Entity\LeaveEntitlement(
            $this->teamMember,
            2099,
            \App\Domain\Enum\LeaveEntitlementType::Regular,
            16.0,
        ));
        $this->em->flush();
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $requestId = $request->getId();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[action="/manager/approvals/'.$requestId.'/approve"]')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Das Urlaubskontingent reicht für diese Genehmigung nicht aus.');

        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::Pending, $reloaded->getStatus());
        self::assertCount(0, $this->em->getRepository(\App\Domain\Entity\Notification::class)->findAll());
        self::assertCount(0, $this->em->getRepository(LeaveRequestAuditEntry::class)->findAll());
    }

    #[Test]
    public function approvalAnnouncesTheDecisionToTeamsAfterTheCommit(): void
    {
        $this->company->enableTeams();
        $this->company->setTeamsWebhookUrl('https://outlook.office.com/webhook/test');
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $requestId = $request->getId();

        $connection = $this->em->getConnection();
        $levelBefore = $connection->getTransactionNestingLevel();
        $levelAtSend = null;
        $statusAtSend = null;
        $teams = $this->createMock(\App\Application\Notification\Teams\TeamsNotifierInterface::class);
        $teams->expects(self::once())->method('send')->willReturnCallback(
            static function () use ($connection, $requestId, &$levelAtSend, &$statusAtSend): void {
                $levelAtSend = $connection->getTransactionNestingLevel();
                $statusAtSend = $connection->fetchOne('SELECT status FROM leave_requests WHERE id = ?', [$requestId]);
            },
        );
        $this->client->disableReboot();
        self::getContainer()->set(\App\Application\Notification\Teams\TeamsNotifierInterface::class, $teams);

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[action="/manager/approvals/'.$requestId.'/approve"]')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        self::assertSame('approved', $statusAtSend, 'The decision must be saved before it is announced.');
        self::assertSame($levelBefore, $levelAtSend, 'The decision must be committed before it is announced.');
    }

    #[Test]
    public function approvalSendsTheDecisionMailToTheEmployee(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $form = $crawler->filter('form[action="/manager/approvals/'.$request->getId().'/approve"]')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        self::assertEmailCount(1);
    }

    #[Test]
    public function aVersionConflictShowsAConflictMessageAndSendsNoMail(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $requestId = $request->getId();
        $entitlement = $this->em->getRepository(\App\Domain\Entity\LeaveEntitlement::class)
            ->findOneBy(['employee' => $this->teamMember, 'year' => 2099]);
        self::assertNotNull($entitlement);

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[action="/manager/approvals/'.$requestId.'/approve"]')->form();

        // Another process books on the entitlement while this decision runs.
        $connection = $this->em->getConnection();
        $entitlementId = $entitlement->getId();
        $this->client->disableReboot();
        // The client rebooted the kernel for the GET above: use its current EntityManager.
        $currentEm = self::getContainer()->get(EntityManagerInterface::class);
        $currentEm->getEventManager()->addEventListener(\Doctrine\ORM\Events::onFlush, new class($connection, $entitlementId) {
            public function __construct(private readonly \Doctrine\DBAL\Connection $connection, private readonly ?int $id)
            {
            }

            public function onFlush(): void
            {
                $this->connection->executeStatement('UPDATE leave_entitlements SET version = version + 1 WHERE id = ?', [$this->id]);
            }
        });
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'gleichzeitig geändert');
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::Pending, $reloaded->getStatus());
    }

    #[Test]
    public function leadCanConfirmACancellationAndTheHoursComeBack(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $workflow = self::getContainer()->get(\App\Application\Approval\ApprovalWorkflow::class);
        $workflow->approve($request, $this->leadEmployee);
        $workflow->requestCancel($request, $this->teamMember);
        $this->em->flush();
        $requestId = $request->getId();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[action="/manager/approvals/'.$requestId.'/confirm-cancel"]')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::Cancelled, $reloaded->getStatus());
        $hoursUsed = $this->em->getConnection()->fetchOne(
            'SELECT hours_used FROM leave_entitlements WHERE employee_id = ? AND year = 2099',
            [$this->teamMember->getId()],
        );
        self::assertIsNumeric($hoursUsed);
        self::assertSame(0.0, (float) $hoursUsed);
    }

    #[Test]
    public function confirmingACancellationThatCannotBeBookedBackShowsAnErrorAndKeepsItOpen(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $workflow = self::getContainer()->get(\App\Application\Approval\ApprovalWorkflow::class);
        $workflow->approve($request, $this->leadEmployee);
        $workflow->requestCancel($request, $this->teamMember);
        $this->em->flush();
        $requestId = $request->getId();
        // An admin lowered the booked hours in the meantime.
        $this->em->getConnection()->executeStatement(
            'UPDATE leave_entitlements SET hours_used = 0 WHERE employee_id = ? AND year = 2099',
            [$this->teamMember->getId()],
        );

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[action="/manager/approvals/'.$requestId.'/confirm-cancel"]')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'lassen sich nicht zurückbuchen');
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::CancelRequested, $reloaded->getStatus());
    }

    #[Test]
    public function leadCanRejectWithReason(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');

        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $rejectForm = $crawler->filter('form[data-testid="reject-form"]')->form();
        $name = $rejectForm->getName();
        $this->client->submit($rejectForm, [
            $name.'[reason]' => 'Teambesetzung im Zeitraum kritisch',
        ]);

        self::assertResponseRedirects('/manager/approvals');

        $this->em->clear();
        /** @var LeaveRequest $reloaded */
        $reloaded = $this->em->getRepository(LeaveRequest::class)->find($request->getId());
        self::assertSame(LeaveRequestStatus::Rejected, $reloaded->getStatus());

        $entry = $this->em->getRepository(LeaveRequestAuditEntry::class)->findOneBy(['transition' => 'reject']);
        self::assertNotNull($entry);
        self::assertSame('Teambesetzung im Zeitraum kritisch', $entry->getReason());
    }

    #[Test]
    public function rejectingARequestThatWasChangedAtTheSameTimeShowsAConflictMessage(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $requestId = $request->getId();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[data-testid="reject-form"]')->form();

        $this->client->disableReboot();
        VersionBumpOnFlush::install(self::getContainer()->get(EntityManagerInterface::class), 'leave_requests', (int) $requestId);
        $this->client->submit($form, [$form->getName().'[reason]' => 'Teambesetzung im Zeitraum kritisch']);

        self::assertResponseRedirects('/manager/approvals');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'gleichzeitig geändert');
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::Pending, $reloaded->getStatus());
    }

    #[Test]
    public function confirmingACancellationThatWasChangedAtTheSameTimeShowsAConflictMessage(): void
    {
        $requestId = $this->storeCancelRequestedRequest();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[action="/manager/approvals/'.$requestId.'/confirm-cancel"]')->form();

        $this->client->disableReboot();
        VersionBumpOnFlush::install(self::getContainer()->get(EntityManagerInterface::class), 'leave_requests', $requestId);
        $this->client->submit($form);

        self::assertResponseRedirects('/manager/approvals');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'gleichzeitig geändert');
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::CancelRequested, $reloaded->getStatus());
    }

    #[Test]
    public function denyingACancellationThatWasChangedAtTheSameTimeShowsAConflictMessage(): void
    {
        $requestId = $this->storeCancelRequestedRequest();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$requestId);
        $form = $crawler->filter('form[data-testid="deny-cancel-form"]')->form();

        $this->client->disableReboot();
        VersionBumpOnFlush::install(self::getContainer()->get(EntityManagerInterface::class), 'leave_requests', $requestId);
        $this->client->submit($form, [$form->getName().'[reason]' => 'Projektphase, Urlaub bleibt bestehen']);

        self::assertResponseRedirects('/manager/approvals');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'gleichzeitig geändert');
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::CancelRequested, $reloaded->getStatus());
    }

    #[Test]
    public function confirmingACancellationRejectsAnInvalidCsrfToken(): void
    {
        $requestId = $this->storeCancelRequestedRequest();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('POST', '/manager/approvals/'.$requestId.'/confirm-cancel', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->em->clear();
        self::assertSame(LeaveRequestStatus::CancelRequested, $this->em->find(LeaveRequest::class, $requestId)?->getStatus());
    }

    private function storeCancelRequestedRequest(): int
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();
        $workflow = self::getContainer()->get(\App\Application\Approval\ApprovalWorkflow::class);
        $workflow->approve($request, $this->leadEmployee);
        $workflow->requestCancel($request, $this->teamMember);
        $this->em->flush();

        return (int) $request->getId();
    }

    #[Test]
    public function rejectWithoutReasonIsUnprocessable(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');

        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $rejectForm = $crawler->filter('form[data-testid="reject-form"]')->form();
        $name = $rejectForm->getName();
        $this->client->submit($rejectForm, [
            $name.'[reason]' => '',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->em->clear();
        /** @var LeaveRequest $reloaded */
        $reloaded = $this->em->getRepository(LeaveRequest::class)->find($request->getId());
        self::assertSame(LeaveRequestStatus::Pending, $reloaded->getStatus());
    }

    #[Test]
    public function leadCanDenyCancellationWithReason(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $workflow = self::getContainer()->get(\App\Application\Approval\ApprovalWorkflow::class);
        $workflow->approve($request, $this->leadEmployee);
        $workflow->requestCancel($request, $this->teamMember);
        $this->em->flush();
        self::assertSame(LeaveRequestStatus::CancelRequested, $request->getStatus());

        $this->loginAs('lead@leaveflow.test');

        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $form = $crawler->filter('form[data-testid="deny-cancel-form"]')->form();
        $this->client->submit($form, [
            $form->getName().'[reason]' => 'Projektphase, Urlaub bleibt bestehen',
        ]);

        self::assertResponseRedirects('/manager/approvals');

        $requestId = $request->getId();
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $requestId);
        self::assertNotNull($reloaded);
        self::assertSame(LeaveRequestStatus::Approved, $reloaded->getStatus());
        $entry = $this->em->getRepository(LeaveRequestAuditEntry::class)->findOneBy([
            'leaveRequest' => $reloaded,
            'transition' => 'deny_cancel',
        ]);
        self::assertNotNull($entry);
        self::assertSame('Projektphase, Urlaub bleibt bestehen', $entry->getReason());
    }

    #[Test]
    public function leadCannotAccessOwnRequestDetailPage(): void
    {
        $request = $this->storeRequest($this->leadEmployee);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');

        $this->client->request('GET', '/manager/approvals/'.$request->getId());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    #[Test]
    public function approveWithoutValidTokenIsForbidden(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('POST', '/manager/approvals/'.$request->getId().'/approve', ['_token' => 'invalid']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStatusOf($request, LeaveRequestStatus::Pending);
    }

    #[Test]
    public function confirmCancelWithoutValidTokenIsForbidden(): void
    {
        $request = $this->storeCancelRequested();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('POST', '/manager/approvals/'.$request->getId().'/confirm-cancel', ['_token' => 'invalid']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStatusOf($request, LeaveRequestStatus::CancelRequested);
    }

    #[Test]
    public function rejectWithAWhitespaceOnlyReasonIsUnprocessable(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $form = $crawler->filter('form[data-testid="reject-form"]')->form();
        $this->client->submit($form, [$form->getName().'[reason]' => '   ']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorExists('form[data-testid="reject-form"]');
        $this->assertStatusOf($request, LeaveRequestStatus::Pending);
    }

    #[Test]
    public function denyCancelWithoutReasonIsUnprocessable(): void
    {
        $request = $this->storeCancelRequested();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $form = $crawler->filter('form[data-testid="deny-cancel-form"]')->form();
        $this->client->submit($form, [$form->getName().'[reason]' => '']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertStatusOf($request, LeaveRequestStatus::CancelRequested);
    }

    #[Test]
    public function denyCancelWithAWhitespaceOnlyReasonIsUnprocessable(): void
    {
        $request = $this->storeCancelRequested();

        $this->loginAs('lead@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        $form = $crawler->filter('form[data-testid="deny-cancel-form"]')->form();
        $this->client->submit($form, [$form->getName().'[reason]' => '   ']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorExists('form[data-testid="deny-cancel-form"]');
        $this->assertStatusOf($request, LeaveRequestStatus::CancelRequested);
    }

    #[Test]
    public function adminWithoutEmployeeRecordCannotDecide(): void
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $this->loginAs('admin@leaveflow.test');
        $crawler = $this->client->request('GET', '/manager/approvals/'.$request->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action="/manager/approvals/'.$request->getId().'/approve"]')->form());

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertStatusOf($request, LeaveRequestStatus::Pending);
    }

    #[Test]
    public function managerWithoutEmployeeRecordSeesAnEmptyList(): void
    {
        $this->storeRequest($this->teamMember);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User($this->company, 'unlinked-manager@leaveflow.test', UserRole::Manager);
        $user->setHashedPassword($hasher->hashPassword($user, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($user);
        $this->em->flush();

        $this->loginAs('unlinked-manager@leaveflow.test');
        $this->client->request('GET', '/manager/approvals');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="manager-approvals-empty"]');
    }

    private function storeCancelRequested(): LeaveRequest
    {
        $request = $this->storeRequest($this->teamMember);
        $this->em->flush();

        $workflow = self::getContainer()->get(\App\Application\Approval\ApprovalWorkflow::class);
        $workflow->approve($request, $this->leadEmployee);
        $workflow->requestCancel($request, $this->teamMember);
        $this->em->flush();

        return $request;
    }

    private function assertStatusOf(LeaveRequest $request, LeaveRequestStatus $expected): void
    {
        $id = $request->getId();
        $this->em->clear();
        $reloaded = $this->em->find(LeaveRequest::class, $id);
        self::assertInstanceOf(LeaveRequest::class, $reloaded);
        self::assertSame($expected, $reloaded->getStatus());
    }

    private function storeRequest(Employee $employee): LeaveRequest
    {
        // Approval booking needs a 2099 entitlement to deduct from. One per
        // employee is enough — repeat calls hit the same row.
        $existing = $this->em->getRepository(\App\Domain\Entity\LeaveEntitlement::class)
            ->findOneBy(['employee' => $employee, 'year' => 2099]);
        if (null === $existing) {
            $this->em->persist(new \App\Domain\Entity\LeaveEntitlement(
                $employee,
                2099,
                \App\Domain\Enum\LeaveEntitlementType::Regular,
                240.0,
            ));
        }

        $request = new LeaveRequest(
            employee: $employee,
            absenceType: $this->urlaub,
            startDate: new \DateTimeImmutable('2099-07-06'),
            endDate: new \DateTimeImmutable('2099-07-10'),
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2099-04-01 09:00:00'),
        );
        $request->applyBreakdown(new LeaveBreakdown([
            new LeaveDay(new \DateTimeImmutable('2099-07-06'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-07'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-08'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-09'), 8.0, LeaveDayStatus::Working),
            new LeaveDay(new \DateTimeImmutable('2099-07-10'), 8.0, LeaveDayStatus::Working),
        ]));
        $this->em->persist($request);

        return $request;
    }

    private function seed(): void
    {
        $this->company = new Company('Acme GmbH', 36);
        $this->em->persist($this->company);

        $location = new Location($this->company, 'HQ', 'DE', 'DE-BE', 'Berlin');
        $this->em->persist($location);

        $schedule = WorkSchedule::autoDistribute(40.0, [
            Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday,
        ]);

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        // admin — company-wide approver
        $adminUser = new User($this->company, 'admin@leaveflow.test', UserRole::Admin);
        $adminUser->setHashedPassword($hasher->hashPassword($adminUser, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($adminUser);

        // team lead — Manager role, also an employee
        $leadUser = new User($this->company, 'lead@leaveflow.test', UserRole::Manager);
        $leadUser->setHashedPassword($hasher->hashPassword($leadUser, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($leadUser);

        $this->leadEmployee = new Employee(
            company: $this->company,
            fullName: 'Max Lead',
            employeeNumber: 'EMP-LEAD',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2018-01-01'),
            user: $leadUser,
        );
        $this->em->persist($this->leadEmployee);

        // deputy — Manager role
        $deputyUser = new User($this->company, 'deputy@leaveflow.test', UserRole::Manager);
        $deputyUser->setHashedPassword($hasher->hashPassword($deputyUser, AppFixtures::DEFAULT_PASSWORD));
        $this->em->persist($deputyUser);

        $this->deputyEmployee = new Employee(
            company: $this->company,
            fullName: 'Maria Deputy',
            employeeNumber: 'EMP-DEP',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2019-01-01'),
            user: $deputyUser,
        );
        $this->em->persist($this->deputyEmployee);

        // regular team member — Employee role
        $memberUser = new User($this->company, 'member@leaveflow.test', UserRole::Employee);
        $memberUser->setHashedPassword($hasher->hashPassword($memberUser, AppFixtures::DEFAULT_PASSWORD));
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

        // Engineering dept: lead + deputy, teamMember assigned to it.
        $engineering = new Department($this->company, 'Engineering', lead: $this->leadEmployee, deputy: $this->deputyEmployee);
        $this->em->persist($engineering);

        $this->leadEmployee->assignToDepartment($engineering);
        $this->deputyEmployee->assignToDepartment($engineering);
        $this->teamMember->assignToDepartment($engineering);

        // Sales dept: a different team with its own lead — needed to assert
        // scope isolation.
        $salesLead = new Employee(
            company: $this->company,
            fullName: 'Sam Sales Lead',
            employeeNumber: 'EMP-SAL-LEAD',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2017-01-01'),
        );
        $this->em->persist($salesLead);
        $sales = new Department($this->company, 'Sales', lead: $salesLead);
        $this->em->persist($sales);
        $salesLead->assignToDepartment($sales);

        $this->outsideEmployee = new Employee(
            company: $this->company,
            fullName: 'Oliver Outside',
            employeeNumber: 'EMP-OUT',
            location: $location,
            workSchedule: $schedule,
            joinedAt: new \DateTimeImmutable('2020-01-01'),
        );
        $this->em->persist($this->outsideEmployee);
        $this->outsideEmployee->assignToDepartment($sales);

        $this->urlaub = new AbsenceType($this->company, 'Urlaub', true, true, '#3B82F6');
        $this->em->persist($this->urlaub);

        $this->em->flush();
    }

    #[Test]
    public function defaultFilterShowsOnlyActionableRequests(): void
    {
        $pending = $this->storeRequest($this->teamMember);
        // Approve a second request from the team member so we have one of
        // each status — pending + approved.
        $approved = $this->storeRequestStarting('2099-09-01', $this->teamMember);
        $reflection = new \ReflectionProperty(LeaveRequest::class, 'status');
        $reflection->setValue($approved, LeaveRequestStatus::Approved);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('GET', '/manager/approvals');

        self::assertResponseIsSuccessful();
        // Default = Open: pending visible, approved not.
        self::assertSelectorExists('[data-testid="manager-approval-row-'.$pending->getId().'"]');
        self::assertSelectorNotExists('[data-testid="manager-approval-row-'.$approved->getId().'"]');
    }

    #[Test]
    public function allFilterShowsTeamHistoryIncludingDecidedRequests(): void
    {
        $pending = $this->storeRequest($this->teamMember);
        $approved = $this->storeRequestStarting('2099-09-01', $this->teamMember);
        $reflection = new \ReflectionProperty(LeaveRequest::class, 'status');
        $reflection->setValue($approved, LeaveRequestStatus::Approved);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('GET', '/manager/approvals?filter=all');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="manager-approval-row-'.$pending->getId().'"]');
        // Approved is now visible because filter=all drops the status filter.
        self::assertSelectorExists('[data-testid="manager-approval-row-'.$approved->getId().'"]');
    }

    #[Test]
    public function allFilterStillScopesToOwnTeamForLead(): void
    {
        $teamRequest = $this->storeRequest($this->teamMember);
        $foreignRequest = $this->storeRequest($this->outsideEmployee);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        $this->client->request('GET', '/manager/approvals?filter=all');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="manager-approval-row-'.$teamRequest->getId().'"]');
        // Different department — still hidden under filter=all.
        self::assertSelectorNotExists('[data-testid="manager-approval-row-'.$foreignRequest->getId().'"]');
    }

    #[Test]
    public function leadCanViewDecidedRequestFromTheirTeam(): void
    {
        $approved = $this->storeRequest($this->teamMember);
        $reflection = new \ReflectionProperty(LeaveRequest::class, 'status');
        $reflection->setValue($approved, LeaveRequestStatus::Approved);
        $this->em->flush();

        $this->loginAs('lead@leaveflow.test');
        // Show route now uses the View attribute — the lead can pull up an
        // approved request to look at the audit trail in the history tab.
        $this->client->request('GET', '/manager/approvals/'.$approved->getId());

        self::assertResponseIsSuccessful();
    }

    /**
     * Single-day request at a configurable start date. Caller is responsible
     * for ensuring an entitlement exists (typically via a prior storeRequest
     * call which creates a 2099 entitlement on first use).
     */
    private function storeRequestStarting(string $isoStart, Employee $employee): LeaveRequest
    {
        $start = new \DateTimeImmutable($isoStart);
        if (\in_array($start->format('N'), ['6', '7'], true)) {
            $start = $start->modify('next monday');
        }
        $request = new LeaveRequest(
            employee: $employee,
            absenceType: $this->urlaub,
            startDate: $start,
            endDate: $start,
            dayType: LeaveDayType::FullDay,
            requestedAt: new \DateTimeImmutable('2099-04-01 09:00:00'),
        );
        $request->applyBreakdown(new LeaveBreakdown([
            new LeaveDay($start, 8.0, LeaveDayStatus::Working),
        ]));
        $this->em->persist($request);

        return $request;
    }

    private function loginAs(string $email): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form[data-testid="login-form"]')->form([
            '_username' => $email,
            '_password' => AppFixtures::DEFAULT_PASSWORD,
        ]);
        $this->client->submit($form);
        $this->client->followRedirect();
    }
}
