<?php

namespace Tests\Feature;

use App\Models\ConsentChangeRequest;
use App\Models\Loan;
use App\Models\Member;
use App\Models\PaymentTransaction;
use App\Models\Repayment;
use App\Models\Sacco;
use App\Models\SaccoPaymentSetting;
use App\Models\Saving;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Notifications\StaffInvitationNotification;
use App\Notifications\StaffPasswordResetNotification;
use App\Services\StaffInvitations;
use App\Services\StatementBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Nothing about how the system is built may appear on a screen real users see: module numbers,
 * file names, database field names, or internal terms. This renders every screen for each kind
 * of user and checks the visible text.
 */
class NoInternalLanguageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Patterns that must never appear in visible text.
     */
    private const FORBIDDEN = [
        '/\bModules? \d/i',
        '/Modules? (Roadmap|Progression)/i',
        '/Architecture/i',
        '/SYSTEM_ARCHITECTURE|CLAUDE\.md|\.md\b/',
        '/\bsacco_id\b|\bmember_id\b|\bloan_id\b|\btenure_months\b|\bscoring_consent\b/',
        '/microservice|heuristic|calibrated|synthetic|champion|logistic|\bAlgorithm\b/i',
        '/\bTenants?\b|\bmulti-?tenan/i',
        '/isolated|isolation/i',
        '/SHA-?256|cryptographic|digest/i',
        '/append-?only|immutable/i',
        '/rule engine/i',
        '/\bML\b/',
        '/\bDPPA\b/',
        '/Eloquent|Laravel|Python|FastAPI|query scoping/i',
        '/\b[a-z]+\.[a-z_]+ recorded\b|\bsavings\.recorded\b|\bloan\.(applied|approved|rejected|disbursed)\b|\bpolicy\.updated\b|\bconsent\.change_/',
    ];

    private Sacco $sacco;

    private User $admin;

    private User $officer;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        // The scoring service is "down", so loan pages also show the wording used when it is unavailable.
        Http::fake(['*/score' => Http::failedConnection()]);

        $this->sacco = Sacco::factory()->create(['status' => 'active']);
        $this->admin = User::factory()->create(['sacco_id' => $this->sacco->id, 'role' => 'sacco_admin', 'status' => 'active']);
        $this->officer = User::factory()->create(['sacco_id' => $this->sacco->id, 'role' => 'loan_officer', 'status' => 'active']);
        $this->member = Member::factory()->consented($this->admin)->create(['sacco_id' => $this->sacco->id, 'status' => 'active']);
    }

    /**
     * What a person sees on the page: no scripts, styles, tags or hidden markup.
     */
    private function visibleText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b.*?</\1>#is', ' ', $html);
        $html = preg_replace('#<[^>]+>#', ' ', (string) $html);
        $text = html_entity_decode((string) $html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (string) preg_replace('#\s+#', ' ', $text);
    }

    /**
     * Tooltips and placeholders are visible to users too, so they are checked as well.
     */
    private function attributeText(string $html): string
    {
        preg_match_all('#\b(?:title|placeholder|aria-label|alt)="([^"]*)"#i', $html, $matches);

        return implode(' | ', $matches[1]);
    }

    private function assertCleanPage(string $path): void
    {
        $response = $this->get($path);
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringNotContainsString('<!--', $html, "{$path} ships HTML comments to the browser.");

        $haystack = $this->visibleText($html).' | '.$this->attributeText($html);

        foreach (self::FORBIDDEN as $pattern) {
            $this->assertSame(0, preg_match($pattern, $haystack, $hit), "{$path} shows internal language matching {$pattern}: ".($hit[0] ?? ''));
        }
    }

    private function makeWithdrawalRequest(): WithdrawalRequest
    {
        return WithdrawalRequest::withoutTenantScope()->create([
            'sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'reference' => 'WDR-TEST-00001', 'amount' => 50000, 'net_amount' => 50000,
            'destination_phone' => '+256772123456', 'available_from' => now()->toDateString(),
        ]);
    }

    /**
     * Give the SACCO enough data that every card, table and state on the staff screens renders.
     */
    private function seedActivity(): Loan
    {
        Saving::factory()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'type' => 'deposit', 'amount' => 300000]);
        $loan = Loan::factory()->disbursed()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'risk_score' => 22.5, 'decision' => 'approve', 'decision_reason' => 'Recommended for approval.']);
        Repayment::factory()->create(['sacco_id' => $this->sacco->id, 'loan_id' => $loan->id, 'member_id' => $this->member->id, 'amount' => 50000]);
        ConsentChangeRequest::openFor($this->member, ConsentChangeRequest::TYPE_WITHDRAW_SCORING, null);
        $this->member->issuePortalCredentials();

        // Online payments switched on, with one finished and one open payment to render
        SaccoPaymentSetting::withoutTenantScope()->create(['sacco_id' => $this->sacco->id, 'provider' => 'fake', 'environment' => 'sandbox', 'enabled' => true]);
        foreach (['successful', 'pending', 'failed'] as $i => $status) {
            PaymentTransaction::withoutTenantScope()->create([
                'sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'purpose' => 'deposit', 'tx_ref' => 'PAY-TEST-'.$i,
                'provider' => 'fake', 'amount' => 5000, 'currency' => 'UGX', 'network' => 'mtn', 'status' => $status,
                'failure_reason' => $status === 'failed' ? 'Insufficient funds' : null,
            ]);
        }

        return $loan;
    }

    public function test_every_loan_state_contains_no_internal_language(): void
    {
        $this->seedActivity();

        $states = [
            Loan::factory()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'status' => 'pending', 'risk_score' => 61.0, 'decision' => 'require_guarantor', 'decision_reason' => 'Guarantor required by policy.']),
            Loan::factory()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'status' => 'pending', 'risk_score' => 82.0, 'decision' => 'reject', 'decision_reason' => 'Recommended for rejection.']),
            Loan::factory()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'status' => 'approved']),
            Loan::factory()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'status' => 'rejected', 'rejection_reason' => 'Insufficient savings.']),
            Loan::factory()->disbursed(now()->subMonths(8))->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'term_months' => 3, 'status' => 'overdue']),
            Loan::factory()->disbursed(now()->subMonths(12))->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'term_months' => 3, 'status' => 'defaulted']),
        ];

        $this->actingAs($this->admin);

        foreach ($states as $loan) {
            $this->assertCleanPage(route('tenant.loans.show', $loan));
        }

        $this->assertCleanPage(route('tenant.savings.show', Saving::firstOrFail()));
        $this->assertCleanPage(route('tenant.repayments.show', Repayment::firstOrFail()));
    }

    public function test_staff_screens_contain_no_internal_language(): void
    {
        $loan = $this->seedActivity();
        $withdrawalRequest = $this->makeWithdrawalRequest();

        $this->actingAs($this->admin);

        foreach ([
            route('tenant.dashboard'),
            route('tenant.members.index'),
            route('tenant.members.create'),
            route('tenant.members.show', $this->member),
            route('tenant.members.edit', $this->member),
            route('tenant.members.savings_statement', $this->member),
            route('tenant.savings.index'),
            route('tenant.savings.create'),
            route('tenant.loans.index'),
            route('tenant.payments.index'),
            route('tenant.loans.index', ['source' => 'member_portal']),
            route('tenant.loans.create'),
            route('tenant.loans.show', $loan),
            route('tenant.repayments.index'),
            route('tenant.repayments.create'),
            route('tenant.staff.index'),
            route('tenant.staff.create'),
            route('tenant.reports.index'),
            route('tenant.audit_log.index'),
            route('tenant.lending_policy.edit'),
            route('tenant.withdrawal_policy.edit'),
            route('tenant.withdrawals.index'),
            route('tenant.withdrawals.show', $withdrawalRequest),
        ] as $url) {
            $this->assertCleanPage($url);
        }
    }

    public function test_invitation_and_password_reset_screens_contain_no_internal_language(): void
    {
        $invited = User::factory()->unverified()->create(['sacco_id' => $this->sacco->id, 'role' => 'loan_officer', 'status' => 'active']);
        $token = app(StaffInvitations::class)->issue($invited, $this->admin);

        $this->assertCleanPage(route('password.request'));
        $this->assertCleanPage(route('password.reset', ['token' => 'abc', 'email' => 'a@b.test']));
        $this->assertCleanPage(route('staff.invitation.show', $token));

        // A link that cannot be used renders its own page, with a 410 status.
        $html = $this->get(route('staff.invitation.show', 'unknown'))->assertStatus(410)->getContent();
        $this->assertSame(0, preg_match(self::FORBIDDEN[0], $this->visibleText($html)));
        $this->assertStringNotContainsString('<!--', $html);

        $this->actingAs($this->admin);
        $this->assertCleanPage(route('tenant.staff.index'));
        $this->assertCleanPage(route('tenant.staff.temporary_password.edit', $invited));
    }

    public function test_staff_emails_contain_no_internal_language(): void
    {
        $invitation = (new StaffInvitationNotification('tok', $this->sacco, 48))->toMail($this->officer)->render();
        $reset = (new StaffPasswordResetNotification('tok'))->toMail($this->officer)->render();

        foreach ([$invitation, $reset] as $html) {
            $text = $this->visibleText($html);

            foreach (self::FORBIDDEN as $pattern) {
                $this->assertSame(0, preg_match($pattern, $text, $hit), "An email shows internal language matching {$pattern}: ".($hit[0] ?? ''));
            }
        }
    }

    public function test_a_loan_officers_screens_contain_no_internal_language(): void
    {
        $this->seedActivity();

        $this->actingAs($this->officer);

        foreach ([route('tenant.dashboard'), route('tenant.members.show', $this->member), route('tenant.loans.index')] as $url) {
            $this->assertCleanPage($url);
        }
    }

    public function test_a_member_with_no_loans_sees_a_plain_credit_assessment_message(): void
    {
        $this->actingAs($this->admin)->get(route('tenant.members.show', $this->member))
            ->assertOk()
            ->assertSee('Credit Risk Assessment')
            ->assertSee('A credit risk assessment will appear here once this member applies for a loan.');
    }

    public function test_the_dashboard_has_no_build_progress_section(): void
    {
        $this->actingAs($this->admin)->get(route('tenant.dashboard'))
            ->assertOk()
            ->assertDontSee('Roadmap')
            ->assertDontSee('COMPLETED');
    }

    public function test_the_audit_log_uses_plain_words_for_actions_and_details(): void
    {
        $this->seedActivity();

        $this->actingAs($this->admin)->get(route('tenant.audit_log.index'))
            ->assertOk()
            ->assertSee('Savings transaction recorded')
            ->assertSee('Loan application submitted')
            ->assertSee('Repayment recorded')
            ->assertSee('Member consent recorded')
            ->assertSee('Member asked to change consent');
    }

    public function test_super_admin_and_login_screens_contain_no_internal_language(): void
    {
        $this->get(route('login'))->assertOk();
        $this->assertCleanPage(route('login'));
        $this->assertCleanPage(route('portal.login'));

        $superAdmin = User::factory()->create(['sacco_id' => null, 'role' => 'super_admin', 'status' => 'active']);
        $this->actingAs($superAdmin);

        foreach ([
            route('super_admin.dashboard'),
            route('super_admin.saccos.index'),
            route('super_admin.saccos.create'),
            route('super_admin.saccos.show', $this->sacco),
        ] as $url) {
            $this->assertCleanPage($url);
        }
    }

    public function test_member_portal_screens_contain_no_internal_language(): void
    {
        $loan = $this->seedActivity();
        $withdrawalRequest = $this->makeWithdrawalRequest();
        $this->member->forceFill(['portal_enabled' => true, 'portal_must_change_password' => false])->save();
        $this->actingAs($this->member->fresh(), 'member');
        Auth::shouldUse('web');

        foreach ([route('portal.dashboard'), route('portal.savings'), route('portal.loans'), route('portal.loan_requests.create'), route('portal.deposits.create'), route('portal.repayments.create', $loan->id), route('portal.payments.show', 'PAY-TEST-0'), route('portal.payments.show', 'PAY-TEST-1'), route('portal.payments.show', 'PAY-TEST-2'), route('portal.consent'), route('portal.password.edit'), route('portal.withdrawals.create'), route('portal.withdrawals.index'), route('portal.withdrawals.show', $withdrawalRequest->id), route('portal.statements.index'), route('portal.statements.savings'), route('portal.statements.loan', $loan->id), route('portal.statements.summary')] as $url) {
            $this->assertCleanPage($url);
        }
    }

    public function test_statement_downloads_contain_no_internal_language(): void
    {
        $loan = $this->seedActivity();
        $this->member->forceFill(['portal_enabled' => true, 'portal_must_change_password' => false])->save();
        $this->actingAs($this->member->fresh(), 'member');
        Auth::shouldUse('web');

        $builder = app(StatementBuilder::class);
        $statements = [$builder->savingsStatement($this->member, now()->subMonths(3), now()), $builder->loanStatement($loan), $builder->accountSummary($this->member)];

        foreach ($statements as $statement) {
            $html = view('portal.statements.pdf.'.$statement['type'], ['statement' => $statement])->render();
            $this->assertStringNotContainsString('<!--', $html);
            $this->assertNoInternalLanguage($this->visibleText($html), 'The '.$statement['type'].' PDF');
        }

        foreach ([route('portal.statements.savings.download', 'csv'), route('portal.statements.loan.download', [$loan->id, 'csv']), route('portal.statements.summary.download', 'csv')] as $url) {
            $this->assertNoInternalLanguage($this->get($url)->assertOk()->getContent(), $url);
        }
    }

    private function assertNoInternalLanguage(string $text, string $where): void
    {
        foreach (self::FORBIDDEN as $pattern) {
            $this->assertSame(0, preg_match($pattern, $text, $hit), "{$where} shows internal language matching {$pattern}: ".($hit[0] ?? ''));
        }
    }

    public function test_the_loan_page_describes_the_unavailable_scoring_service_in_plain_words(): void
    {
        $loan = $this->seedActivity();

        $this->actingAs($this->admin)->get(route('tenant.loans.show', $loan))
            ->assertOk()
            ->assertSee('Simplified estimate')
            ->assertSee('The credit scoring service was unavailable.')
            ->assertSee('Lending Policy Recommendation');
    }
}
