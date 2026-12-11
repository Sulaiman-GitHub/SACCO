<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Repayment;
use App\Models\Sacco;
use App\Models\Saving;
use App\Models\User;
use App\Services\AuditTrail;
use App\Services\StatementBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PortalStatementsTest extends TestCase
{
    use RefreshDatabase;

    private Sacco $sacco;

    private User $admin;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15 09:30:00');

        $this->sacco = Sacco::factory()->create(['status' => 'active', 'name' => 'Statement Test SACCO']);
        $this->admin = User::factory()->create(['sacco_id' => $this->sacco->id, 'role' => 'sacco_admin', 'status' => 'active']);
        $this->member = $this->portalMember($this->sacco);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RateLimiter::clear('statements:'.$this->member->id);

        parent::tearDown();
    }

    private function portalMember(Sacco $sacco): Member
    {
        $member = Member::factory()->create(['sacco_id' => $sacco->id, 'status' => 'active']);
        $member->forceFill(['portal_enabled' => true, 'portal_must_change_password' => false, 'portal_username' => 'm'.str_pad((string) $member->id, 7, '0', STR_PAD_LEFT)])->save();

        return $member->fresh();
    }

    /**
     * Same as MemberPortalTest: the member is on the `member` guard and `web` stays the default.
     */
    private function signInAsMember(Member $member): static
    {
        $this->actingAs($member, 'member');
        Auth::shouldUse('web');

        return $this;
    }

    private function saving(Member $member, string $type, float $amount, string $date, array $extra = []): Saving
    {
        return Saving::factory()->create(['sacco_id' => $member->sacco_id, 'member_id' => $member->id, 'type' => $type, 'amount' => $amount, 'transaction_date' => $date] + $extra);
    }

    private function ownLoan(array $attributes = []): Loan
    {
        return Loan::factory()->disbursed(Carbon::parse('2026-01-05'))->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'total_amount' => 600000] + $attributes);
    }

    private function csvLines(TestResponse $response): array
    {
        return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", substr($response->getContent(), 3))));
    }

    public function test_statement_pages_require_a_signed_in_member(): void
    {
        $loan = $this->ownLoan();

        foreach ([
            route('portal.statements.index'),
            route('portal.statements.savings'),
            route('portal.statements.savings.download', 'pdf'),
            route('portal.statements.loan', $loan->id),
            route('portal.statements.loan.download', [$loan->id, 'csv']),
            route('portal.statements.summary'),
            route('portal.statements.summary.download', 'pdf'),
        ] as $url) {
            $this->get($url)->assertRedirect(route('portal.login'));
        }

        // A staff session is not a member session
        $this->actingAs($this->admin)->get(route('portal.statements.index'))->assertRedirect(route('portal.login'));
        $this->assertSame(0, AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->count());
    }

    public function test_member_previews_their_savings_statement_with_running_balance(): void
    {
        $this->saving($this->member, 'deposit', 100000, '2026-01-10', ['transaction_reference' => 'SAV-BEFORE']);
        $this->saving($this->member, 'deposit', 50000, '2026-04-02', ['transaction_reference' => 'SAV-IN-1']);
        $this->saving($this->member, 'withdrawal', 20000, '2026-05-02', ['transaction_reference' => 'SAV-IN-2']);

        $response = $this->signInAsMember($this->member)->get(route('portal.statements.savings', ['from' => '2026-03-15', 'to' => '2026-06-15']));

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Statement Test SACCO')
            ->assertSee($this->member->full_name)
            ->assertSee($this->member->member_number)
            ->assertSee('15 Mar 2026 to 15 Jun 2026')
            ->assertSee('SAV-IN-1')
            ->assertSee('SAV-IN-2')
            ->assertDontSee('SAV-BEFORE')
            ->assertSee('100,000.00')
            ->assertSee('130,000.00')
            ->assertSee('This statement is computer generated. Report any difference to your SACCO.');

        $this->assertSame(0, AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->count(), 'Previews are not audited.');
    }

    public function test_the_savings_statement_defaults_to_the_last_three_months(): void
    {
        $this->signInAsMember($this->member)->get(route('portal.statements.savings'))
            ->assertOk()
            ->assertSee('15 Mar 2026 to 15 Jun 2026');

        $this->get(route('portal.statements.index'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('value="2026-03-15"', false)
            ->assertSee('value="2026-06-15"', false);
    }

    public function test_invalid_future_reversed_and_too_long_periods_are_rejected(): void
    {
        $this->signInAsMember($this->member);

        foreach ([
            ['from' => '2026-06-01', 'to' => '2026-05-01'],
            ['from' => '2026-06-01', 'to' => '2026-06-16'],
            ['from' => '2026-06-16', 'to' => '2026-06-20'],
            ['from' => '2021-06-14', 'to' => '2026-06-15'],
            ['from' => 'yesterday', 'to' => '2026-06-15'],
            ['from' => '2026-02-30', 'to' => '2026-06-15'],
            ['from' => '2026-06-01'],
        ] as $period) {
            $this->get(route('portal.statements.savings', $period))->assertRedirect(route('portal.statements.index'))->assertSessionHasErrors();
            $this->get(route('portal.statements.savings.download', ['format' => 'csv'] + $period))->assertRedirect(route('portal.statements.index'))->assertSessionHasErrors();
        }

        // Exactly five years is allowed
        $this->get(route('portal.statements.savings', ['from' => '2021-06-15', 'to' => '2026-06-15']))->assertOk();
        $this->assertSame(0, AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->count());
    }

    public function test_member_downloads_a_savings_statement_pdf_and_it_is_audited(): void
    {
        $this->saving($this->member, 'deposit', 75000, '2026-05-01');

        $response = $this->signInAsMember($this->member)->get(route('portal.statements.savings.download', ['format' => 'pdf', 'from' => '2026-03-15', 'to' => '2026-06-15']));

        $number = "STM-2026-{$this->sacco->id}-{$this->member->id}-20260615093000";
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Disposition', 'attachment; filename='.$number.'.pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringNotContainsString($this->member->full_name, (string) $response->headers->get('Content-Disposition'));

        $entry = AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->sole();
        $details = $entry->detailsArray();
        $this->assertSame($this->sacco->id, (int) $entry->sacco_id);
        $this->assertSame('Member', $entry->entity_type);
        $this->assertSame($this->member->id, (int) $entry->entity_id);
        $this->assertSame($number, $details['statement_number']);
        $this->assertSame('Savings statement', $details['statement_type']);
        $this->assertSame('2026-03-15', $details['period_from']);
        $this->assertSame('2026-06-15', $details['period_to']);
        $this->assertSame('PDF', $details['format']);
        $this->assertSame('Member downloaded a statement', $entry->actionName());
        $this->assertTrue(app(AuditTrail::class)->verify($this->sacco->id)['ok']);
    }

    public function test_savings_csv_has_bom_same_rows_and_matches_the_member_balance(): void
    {
        $this->saving($this->member, 'deposit', 100000, '2026-01-10');
        $this->saving($this->member, 'deposit', 50000, '2026-04-02', ['transaction_reference' => 'SAV-CSV-1', 'payment_method' => 'mtn_momo', 'notes' => 'STAFF-ONLY-NOTE']);
        $this->saving($this->member, 'withdrawal', 20000, '2026-05-02', ['transaction_reference' => 'SAV-CSV-2']);

        $response = $this->signInAsMember($this->member)->get(route('portal.statements.savings.download', ['format' => 'csv', 'from' => '2026-03-15', 'to' => '2026-06-15']));

        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith("\u{FEFF}", $response->getContent());
        $this->assertStringNotContainsString('STAFF-ONLY-NOTE', $response->getContent());

        $lines = $this->csvLines($response);
        $this->assertContains(['Member number', $this->member->member_number], $lines);
        $this->assertContains(['2026-03-15', '', 'Opening balance', '', '', '', '100000.00'], $lines);
        $this->assertContains(['2026-04-02', 'SAV-CSV-1', 'Savings deposit', 'Mtn Momo', '50000.00', '', '150000.00'], $lines);
        $this->assertContains(['', '', 'Totals', '', '50000.00', '20000.00', ''], $lines);
        $this->assertContains(['2026-06-15', '', 'Closing balance', '', '', '', number_format($this->member->savings_balance, 2, '.', '')], $lines);
        $this->assertContains(['This statement is computer generated. Report any difference to your SACCO.'], $lines);

        $this->assertSame('CSV', AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->sole()->detailsArray()['format']);
    }

    public function test_csv_cells_that_look_like_formulas_are_neutralised(): void
    {
        $this->member->update(['full_name' => '=HYPERLINK("http://evil.test","Click")']);
        $this->saving($this->member, 'deposit', 50000, '2026-05-01', ['transaction_reference' => '+SAV-EVIL', 'payment_method' => 'cash']);

        $response = $this->signInAsMember($this->member->fresh())->get(route('portal.statements.savings.download', ['format' => 'csv', 'from' => '2026-03-15', 'to' => '2026-06-15']));

        $lines = $this->csvLines($response);
        $this->assertContains(['Member', '\'=HYPERLINK("http://evil.test","Click")'], $lines);
        $this->assertSame("'+SAV-EVIL", collect($lines)->first(fn ($l) => str_contains($l[1] ?? '', 'SAV-EVIL'))[1]);

        foreach ($lines as $line) {
            foreach ($line as $cell) {
                $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', $cell, 'A cell starts with a formula character.');
            }
        }
    }

    public function test_member_without_transactions_gets_an_empty_but_valid_statement(): void
    {
        $this->signInAsMember($this->member);

        $this->get(route('portal.statements.savings'))->assertOk()->assertSee('No savings transactions in this period.');
        $this->get(route('portal.statements.summary'))->assertOk()->assertSee('You owe nothing on loans.')->assertSee('No transactions recorded yet.');
        $this->get(route('portal.statements.index'))->assertOk()->assertSee('there is no loan statement yet');

        $pdf = $this->get(route('portal.statements.savings.download', 'pdf'));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $lines = $this->csvLines($this->get(route('portal.statements.summary.download', 'csv'))->assertOk());
        $this->assertContains(['Savings balance (UGX)', '0.00'], $lines);
    }

    public function test_member_downloads_their_loan_statement_matching_the_loan_balance(): void
    {
        $loan = $this->ownLoan(['loan_reference' => 'LN-STMT-1', 'risk_score' => 81.25, 'decision' => 'reject', 'decision_reason' => 'SECRET-REASON', 'notes' => 'SECRET-NOTE', 'guarantor_name' => 'SECRET-GUARANTOR']);
        Repayment::factory()->create(['sacco_id' => $this->sacco->id, 'loan_id' => $loan->id, 'member_id' => $this->member->id, 'amount' => 150000, 'repayment_date' => '2026-02-05', 'repayment_reference' => 'REP-STMT-1', 'notes' => 'SECRET-REPAYMENT-NOTE']);

        $this->signInAsMember($this->member);

        $page = $this->get(route('portal.statements.loan', $loan->id))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $page->assertSee('LN-STMT-1')->assertSee('REP-STMT-1')->assertSee('450,000.00');

        $csv = $this->get(route('portal.statements.loan.download', [$loan->id, 'csv']))->assertOk();
        $lines = $this->csvLines($csv);
        $this->assertContains(['', '', 'Balance owed now', '', number_format($loan->fresh()->remaining_balance, 2, '.', '')], $lines);

        foreach ([$page->getContent(), $csv->getContent()] as $output) {
            foreach (['81.25', 'SECRET-REASON', 'SECRET-NOTE', 'SECRET-GUARANTOR', 'SECRET-REPAYMENT-NOTE', 'Credit risk', 'Recommend'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $output);
            }
        }

        $this->get(route('portal.statements.loan.download', [$loan->id, 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('LN-STMT-1', AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->latest('id')->first()->detailsArray()['loan_reference']);
    }

    public function test_another_members_loan_is_not_found_in_the_same_or_another_sacco(): void
    {
        $neighbour = Member::factory()->create(['sacco_id' => $this->sacco->id]);
        $outsider = Member::factory()->create(['sacco_id' => Sacco::factory()->create()->id]);
        $neighbourLoan = Loan::factory()->disbursed()->create(['sacco_id' => $this->sacco->id, 'member_id' => $neighbour->id]);
        $outsiderLoan = Loan::factory()->disbursed()->create(['sacco_id' => $outsider->sacco_id, 'member_id' => $outsider->id]);
        $notPaidOut = $this->ownLoan(['status' => 'pending', 'disbursed_at' => null]);

        $this->signInAsMember($this->member);

        foreach ([$neighbourLoan->id, $outsiderLoan->id, $notPaidOut->id, 999999] as $loanId) {
            $this->get(route('portal.statements.loan', $loanId))->assertNotFound();
            $this->get(route('portal.statements.loan.download', [$loanId, 'pdf']))->assertNotFound();
        }

        $this->get('/portal/statements/loans/'.$neighbourLoan->id.'/download/xlsx')->assertNotFound();
        $this->assertSame(0, AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->count());
    }

    public function test_another_saccos_or_members_data_never_appears(): void
    {
        $neighbour = Member::factory()->create(['sacco_id' => $this->sacco->id, 'full_name' => 'Neighbour Person']);
        $outsider = Member::factory()->create(['sacco_id' => Sacco::factory()->create()->id, 'full_name' => 'Outsider Person']);
        foreach ([$neighbour, $outsider] as $other) {
            $this->saving($other, 'deposit', 777000, '2026-05-01', ['transaction_reference' => 'SAV-OTHER-'.$other->id]);
            $loan = Loan::factory()->disbursed()->create(['sacco_id' => $other->sacco_id, 'member_id' => $other->id, 'loan_reference' => 'LN-OTHER-'.$other->id]);
            Repayment::factory()->create(['sacco_id' => $other->sacco_id, 'loan_id' => $loan->id, 'member_id' => $other->id, 'repayment_reference' => 'REP-OTHER-'.$other->id]);
        }
        $this->saving($this->member, 'deposit', 5000, '2026-05-01');

        $this->signInAsMember($this->member);

        foreach ([
            route('portal.statements.index'),
            route('portal.statements.savings'),
            route('portal.statements.summary'),
            route('portal.statements.savings.download', 'csv'),
            route('portal.statements.summary.download', 'csv'),
        ] as $url) {
            $content = $this->get($url)->assertOk()->getContent();
            foreach ([$neighbour, $outsider] as $other) {
                $this->assertStringNotContainsString('OTHER-'.$other->id, $content, $url);
                $this->assertStringNotContainsString($other->full_name, $content, $url);
            }
            $this->assertStringNotContainsString('777', $content, $url);
        }
    }

    public function test_downloads_are_throttled_per_member_but_previews_are_not(): void
    {
        $this->signInAsMember($this->member);

        for ($i = 0; $i < 10; $i++) {
            $this->get(route('portal.statements.summary.download', 'csv'))->assertOk();
        }

        $this->get(route('portal.statements.summary.download', 'csv'))->assertTooManyRequests();
        $this->get(route('portal.statements.savings.download', 'pdf'))->assertTooManyRequests();
        $this->get(route('portal.statements.summary'))->assertOk();

        $this->assertSame(10, AuditLog::withoutTenantScope()->where('action', 'statement.downloaded')->count());
    }

    public function test_statements_are_read_only(): void
    {
        $this->saving($this->member, 'deposit', 5000, '2026-05-01');
        $loan = $this->ownLoan();
        $before = [Saving::withoutTenantScope()->count(), Repayment::withoutTenantScope()->count(), $loan->fresh()->updated_at->toDateTimeString(), $loan->fresh()->status];

        $this->signInAsMember($this->member);
        $this->get(route('portal.statements.savings.download', 'csv'))->assertOk();
        $this->get(route('portal.statements.loan.download', [$loan->id, 'pdf']))->assertOk();
        $this->get(route('portal.statements.summary.download', 'pdf'))->assertOk();

        $this->assertSame($before, [Saving::withoutTenantScope()->count(), Repayment::withoutTenantScope()->count(), $loan->fresh()->updated_at->toDateTimeString(), $loan->fresh()->status]);
    }

    public function test_pdf_contents_hold_the_header_and_no_internal_details(): void
    {
        $loan = $this->ownLoan(['risk_score' => 66.6, 'decision' => 'require_guarantor', 'decision_reason' => 'SECRET-REASON', 'notes' => 'SECRET-NOTE']);
        $builder = app(StatementBuilder::class);

        foreach ([
            $builder->savingsStatement($this->member, Carbon::parse('2026-03-15'), Carbon::today()),
            $builder->loanStatement($loan),
            $builder->accountSummary($this->member),
        ] as $statement) {
            $html = view('portal.statements.pdf.'.$statement['type'], ['statement' => $statement])->render();

            $this->assertStringContainsString('Statement Test SACCO', $html);
            $this->assertStringContainsString(e($this->member->full_name), $html);
            $this->assertStringContainsString($this->member->member_number, $html);
            $this->assertStringContainsString($statement['statement_number'], $html);
            $this->assertStringContainsString('This statement is computer generated. Report any difference to your SACCO.', $html);
            $this->assertStringNotContainsString('<script', $html);
            $this->assertStringNotContainsString('<!--', $html);
            foreach (['66.6', 'SECRET-REASON', 'SECRET-NOTE', 'national', 'Guarantor'] as $hidden) {
                $this->assertStringNotContainsStringIgnoringCase($hidden, $html);
            }
        }
    }

    public function test_staff_see_statement_downloads_in_plain_words_in_the_audit_log(): void
    {
        $this->signInAsMember($this->member)->get(route('portal.statements.summary.download', 'pdf'))->assertOk();
        Auth::guard('member')->logout();

        $this->actingAs($this->admin)->get(route('tenant.audit_log.index'))
            ->assertOk()
            ->assertSee('Member downloaded a statement')
            ->assertSee('Account summary')
            ->assertSee('Statement number')
            ->assertSee('the member (portal)');
    }

    public function test_the_service_worker_never_caches_statements(): void
    {
        $worker = (string) file_get_contents(public_path('sw.js'));

        // Downloads and previews are page navigations (network-only) and are sent no-store; statements are no static path
        preg_match("/STATIC_PREFIXES = \[(.*?)\]/", $worker, $prefixes);
        $this->assertStringNotContainsString('/portal', $prefixes[1]);
        $this->assertStringNotContainsString('/statements', $prefixes[1]);
    }

    public function test_staff_statement_is_unchanged_and_matches_the_member_balance(): void
    {
        $this->saving($this->member, 'deposit', 100000, '2026-01-01', ['transaction_reference' => 'SAV-STAFF-1', 'notes' => 'Counter deposit']);
        $this->saving($this->member, 'withdrawal', 25000, '2026-02-01', ['transaction_reference' => 'SAV-STAFF-2']);

        $this->actingAs($this->admin)->get(route('tenant.members.savings_statement', $this->member))
            ->assertOk()
            ->assertSee('Counter deposit')
            ->assertSeeInOrder(['SAV-STAFF-2', '75,000.00', 'SAV-STAFF-1', '100,000.00'])
            ->assertSee('UGX '.number_format($this->member->savings_balance, 2));
    }
}
