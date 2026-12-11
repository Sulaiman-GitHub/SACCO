<?php

namespace Tests\Feature;

use App\Models\Loan;
use App\Models\Member;
use App\Models\Repayment;
use App\Models\Sacco;
use App\Models\Saving;
use App\Models\User;
use App\Services\StatementBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class StatementBuilderTest extends TestCase
{
    use RefreshDatabase;

    private Sacco $sacco;

    private Member $member;

    private StatementBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-06-15 09:30:00');

        $this->sacco = Sacco::factory()->create(['status' => 'active']);
        $admin = User::factory()->create(['sacco_id' => $this->sacco->id, 'role' => 'sacco_admin', 'status' => 'active']);
        $this->member = Member::factory()->consented($admin)->create(['sacco_id' => $this->sacco->id, 'status' => 'active']);
        $this->builder = app(StatementBuilder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function saving(string $type, float $amount, string $date, ?Member $member = null): Saving
    {
        $member ??= $this->member;

        return Saving::factory()->create([
            'sacco_id' => $member->sacco_id, 'member_id' => $member->id, 'type' => $type, 'amount' => $amount, 'transaction_date' => $date,
        ]);
    }

    private function seedLedger(): void
    {
        $this->saving('deposit', 100000, '2026-01-10');
        $this->saving('deposit', 50000, '2026-02-20');
        $this->saving('withdrawal', 30000, '2026-03-05');
        $this->saving('deposit', 20000, '2026-04-01');
        $this->saving('withdrawal', 10000, '2026-05-15');
    }

    public function test_opening_balance_is_everything_before_the_period(): void
    {
        $this->seedLedger();

        $statement = $this->builder->savingsStatement($this->member, Carbon::parse('2026-03-01'), Carbon::parse('2026-06-15'));

        $this->assertSame(150000.0, $statement['opening_balance']);
    }

    public function test_running_balance_and_totals_cover_a_period_spanning_a_withdrawal(): void
    {
        $this->seedLedger();

        $statement = $this->builder->savingsStatement($this->member, Carbon::parse('2026-02-01'), Carbon::parse('2026-04-30'));

        $this->assertSame(100000.0, $statement['opening_balance']);
        $this->assertSame([150000.0, 120000.0, 140000.0], array_column($statement['transactions'], 'balance'));
        $this->assertSame(['deposit', 'withdrawal', 'deposit'], array_column($statement['transactions'], 'type'));
        $this->assertSame(70000.0, $statement['total_deposits']);
        $this->assertSame(30000.0, $statement['total_withdrawals']);
        $this->assertSame(140000.0, $statement['closing_balance']);
        $this->assertSame(
            $statement['opening_balance'] + $statement['total_deposits'] - $statement['total_withdrawals'],
            $statement['closing_balance']
        );
    }

    public function test_transactions_on_the_same_day_are_ordered_by_entry(): void
    {
        $first = $this->saving('deposit', 5000, '2026-06-01');
        $second = $this->saving('withdrawal', 2000, '2026-06-01');

        $statement = $this->builder->savingsStatement($this->member, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01'));

        $this->assertSame([$first->id, $second->id], array_column($statement['transactions'], 'id'));
        $this->assertSame([5000.0, 3000.0], array_column($statement['transactions'], 'balance'));
    }

    public function test_an_empty_period_is_a_valid_statement_carrying_the_balance(): void
    {
        $this->seedLedger();

        $statement = $this->builder->savingsStatement($this->member, Carbon::parse('2026-05-20'), Carbon::parse('2026-06-10'));

        $this->assertSame([], $statement['transactions']);
        $this->assertSame(0.0, $statement['total_deposits']);
        $this->assertSame(0.0, $statement['total_withdrawals']);
        $this->assertSame(130000.0, $statement['opening_balance']);
        $this->assertSame(130000.0, $statement['closing_balance']);
    }

    public function test_closing_balance_to_today_equals_the_member_savings_balance(): void
    {
        $this->seedLedger();

        foreach (['2026-01-01', '2026-03-05', '2026-06-15'] as $from) {
            $statement = $this->builder->savingsStatement($this->member, Carbon::parse($from), Carbon::today());
            $this->assertSame($this->member->savings_balance, $statement['closing_balance'], "From {$from}");
        }

        $allTime = $this->builder->savingsStatement($this->member);
        $this->assertSame(0.0, $allTime['opening_balance']);
        $this->assertSame($this->member->savings_balance, $allTime['closing_balance']);
    }

    public function test_other_members_and_other_saccos_never_appear(): void
    {
        $this->seedLedger();
        $neighbour = Member::factory()->create(['sacco_id' => $this->sacco->id]);
        $outsider = Member::factory()->create(['sacco_id' => Sacco::factory()->create()->id]);
        $this->saving('deposit', 999000, '2026-03-01', $neighbour);
        $this->saving('deposit', 888000, '2026-03-01', $outsider);

        $statement = $this->builder->savingsStatement($this->member, Carbon::parse('2026-01-01'), Carbon::today());

        $this->assertCount(5, $statement['transactions']);
        $this->assertNotContains(999000.0, array_column($statement['transactions'], 'deposit'));
        $this->assertNotContains(888000.0, array_column($statement['transactions'], 'deposit'));
    }

    public function test_loan_statement_remaining_balance_matches_the_loan(): void
    {
        $loan = Loan::factory()->disbursed(Carbon::parse('2026-01-01'))->create([
            'sacco_id' => $this->sacco->id, 'member_id' => $this->member->id,
            'principal' => 1000000, 'total_interest' => 60000, 'total_amount' => 1060000, 'term_months' => 6,
        ]);
        foreach ([['2026-02-01', 200000], ['2026-03-01', 300000], ['2026-03-01', 60000]] as [$date, $amount]) {
            Repayment::factory()->create(['sacco_id' => $this->sacco->id, 'loan_id' => $loan->id, 'member_id' => $this->member->id, 'amount' => $amount, 'repayment_date' => $date]);
        }

        $statement = $this->builder->loanStatement($loan);

        $this->assertSame([860000.0, 560000.0, 500000.0], array_column($statement['repayments'], 'balance'));
        $this->assertSame(560000.0, $statement['total_repaid']);
        $this->assertSame($loan->fresh()->remaining_balance, $statement['remaining_balance']);
        $this->assertSame(1060000.0, $statement['loan']['total_payable']);
        $this->assertSame($this->member->member_number, $statement['member']['member_number']);
    }

    public function test_a_fully_repaid_loan_shows_nothing_owed(): void
    {
        $loan = Loan::factory()->disbursed()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'total_amount' => 500000, 'status' => 'closed']);
        Repayment::factory()->create(['sacco_id' => $this->sacco->id, 'loan_id' => $loan->id, 'member_id' => $this->member->id, 'amount' => 500000]);

        $statement = $this->builder->loanStatement($loan);

        $this->assertSame(0.0, $statement['remaining_balance']);
        $this->assertSame($loan->fresh()->remaining_balance, $statement['remaining_balance']);
        $this->assertSame('Fully repaid', $statement['loan']['status_label']);
    }

    public function test_account_summary_lists_balance_outstanding_loans_and_the_latest_ten_transactions(): void
    {
        $this->seedLedger();
        $owing = Loan::factory()->disbursed()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'total_amount' => 300000]);
        Loan::factory()->create(['sacco_id' => $this->sacco->id, 'member_id' => $this->member->id, 'status' => 'pending']);
        foreach (range(1, 7) as $day) {
            Repayment::factory()->create(['sacco_id' => $this->sacco->id, 'loan_id' => $owing->id, 'member_id' => $this->member->id, 'amount' => 10000, 'repayment_date' => '2026-06-0'.$day]);
        }

        $summary = $this->builder->accountSummary($this->member);

        $this->assertSame($this->member->savings_balance, $summary['savings_balance']);
        $this->assertCount(1, $summary['outstanding_loans']);
        $this->assertSame($owing->fresh()->remaining_balance, $summary['outstanding_loans'][0]['remaining_balance']);
        $this->assertSame(230000.0, $summary['total_owed']);
        $this->assertCount(10, $summary['recent_activity']);
        $this->assertSame('2026-06-07', $summary['recent_activity'][0]['date']->toDateString());
        $this->assertSame('Loan repayment', $summary['recent_activity'][0]['kind']);
        $this->assertSame('2026-03-05', $summary['recent_activity'][9]['date']->toDateString());
    }

    public function test_statement_number_and_generated_time_are_set(): void
    {
        $statement = $this->builder->savingsStatement($this->member, Carbon::parse('2026-01-01'), Carbon::today());

        $this->assertSame("STM-2026-{$this->sacco->id}-{$this->member->id}-20260615093000", $statement['statement_number']);
        $this->assertTrue($statement['generated_at']->equalTo(Carbon::now()));
    }
}
