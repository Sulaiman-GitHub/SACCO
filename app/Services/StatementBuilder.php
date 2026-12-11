<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\Member;
use App\Models\Repayment;
use App\Models\Saving;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Builds member statements as plain data (no HTML), so the staff statement page, the portal preview,
 * the PDF and the CSV all show the same figures.
 *
 * Read-only: statements are computed from the savings and repayment ledgers and the loan record.
 * Nothing here writes, and every query is pinned to the member's own SACCO and member id, so the
 * result is the same whoever is signed in (staff, a member, or nobody).
 *
 * Statement numbers are STM-<year>-<sacco id>-<member id>-<yyyymmddHHmmss>. They are not reserved
 * from DocumentSequence: that counter backs ledger references and must have no gaps, while a
 * statement is generated on every preview and download. The number identifies one generated copy
 * and is what the audit entry records.
 *
 * @phpstan-type SavingsRow array{id: int, date: Carbon, time: string, reference: string, type: string, description: string, notes: ?string, payment_method: string, method_label: string, payment_reference: ?string, deposit: ?float, withdrawal: ?float, balance: float}
 * @phpstan-type RepaymentRow array{id: int, date: Carbon, reference: string, amount: float, payment_method: string, method_label: string, balance: float}
 * @phpstan-type ActivityRow array{date: Carbon, kind: string, reference: string, loan_reference: ?string, amount: float, direction: string}
 */
class StatementBuilder
{
    public const TYPE_SAVINGS = 'savings';

    public const TYPE_LOAN = 'loan';

    public const TYPE_SUMMARY = 'summary';

    public const SUMMARY_ACTIVITY_LIMIT = 10;

    /**
     * Savings statement for a period. With no $from it starts at the first transaction (opening balance 0);
     * with no $to it includes everything recorded so far.
     *
     * @return array{type: string, statement_number: string, generated_at: Carbon, sacco: array{name: string, phone: ?string, email: ?string, address: ?string}, member: array{id: int, full_name: string, member_number: string}, from: ?Carbon, to: ?Carbon, opening_balance: float, transactions: list<SavingsRow>, total_deposits: float, total_withdrawals: float, closing_balance: float}
     */
    public function savingsStatement(Member $member, ?CarbonInterface $from = null, ?CarbonInterface $to = null): array
    {
        $from = $from ? Carbon::parse($from)->startOfDay() : null;
        $to = $to ? Carbon::parse($to)->startOfDay() : null;

        $opening = 0.0;
        if ($from !== null) {
            $before = $this->ownSavings($member)->whereDate('transaction_date', '<', $from->toDateString());
            $opening = round(
                (float) (clone $before)->where('type', 'deposit')->sum('amount') - (float) (clone $before)->where('type', 'withdrawal')->sum('amount'),
                2
            );
        }

        $query = $this->ownSavings($member);
        if ($from !== null) {
            $query->whereDate('transaction_date', '>=', $from->toDateString());
        }
        if ($to !== null) {
            $query->whereDate('transaction_date', '<=', $to->toDateString());
        }

        $balance = $opening;
        $totalDeposits = 0.0;
        $totalWithdrawals = 0.0;
        $rows = [];

        foreach ($query->orderBy('transaction_date')->orderBy('id')->get() as $saving) {
            $amount = (float) $saving->amount;

            if ($saving->isDeposit()) {
                $balance += $amount;
                $totalDeposits += $amount;
            } else {
                $balance -= $amount;
                $totalWithdrawals += $amount;
            }

            $rows[] = [
                'id' => (int) $saving->id,
                'date' => $saving->transaction_date,
                'time' => $saving->created_at?->format('H:i') ?? '',
                'reference' => (string) $saving->transaction_reference,
                'type' => (string) $saving->type,
                'description' => $saving->isDeposit() ? 'Savings deposit' : 'Savings withdrawal',
                'notes' => $saving->notes,
                'payment_method' => (string) $saving->payment_method,
                'method_label' => self::methodLabel($saving->payment_method),
                'payment_reference' => $saving->payment_reference,
                'deposit' => $saving->isDeposit() ? $amount : null,
                'withdrawal' => $saving->isDeposit() ? null : $amount,
                'balance' => round($balance, 2),
            ];
        }

        return [
            'type' => self::TYPE_SAVINGS,
            'statement_number' => $this->statementNumber($member),
            'generated_at' => Carbon::now(),
            'sacco' => $this->saccoHeader($member),
            'member' => $this->memberHeader($member),
            'from' => $from,
            'to' => $to,
            'opening_balance' => $opening,
            'transactions' => $rows,
            'total_deposits' => round($totalDeposits, 2),
            'total_withdrawals' => round($totalWithdrawals, 2),
            'closing_balance' => round($balance, 2),
        ];
    }

    /**
     * Statement for one loan: its terms, every repayment with the balance left after it, and what is owed now.
     *
     * @return array{type: string, statement_number: string, generated_at: Carbon, sacco: array{name: string, phone: ?string, email: ?string, address: ?string}, member: array{id: int, full_name: string, member_number: string}, loan: array{id: int, reference: string, principal: float, interest_rate: float, interest_type: string, total_interest: float, total_payable: float, term_months: int, applied_at: ?Carbon, approved_at: ?Carbon, disbursed_at: ?Carbon, due_date: ?Carbon, status: string, status_label: string}, repayments: list<RepaymentRow>, total_repaid: float, remaining_balance: float}
     */
    public function loanStatement(Loan $loan): array
    {
        $member = Member::withoutTenantScope()->where('sacco_id', $loan->sacco_id)->findOrFail($loan->member_id);

        $repayments = Repayment::withoutTenantScope()
            ->where('sacco_id', $loan->sacco_id)
            ->where('loan_id', $loan->id)
            ->orderBy('repayment_date')
            ->orderBy('id')
            ->get();

        $totalPayable = round((float) $loan->total_amount, 2);
        $repaid = 0.0;
        $rows = [];

        foreach ($repayments as $repayment) {
            $repaid += (float) $repayment->amount;

            $rows[] = [
                'id' => (int) $repayment->id,
                'date' => $repayment->repayment_date,
                'reference' => (string) $repayment->repayment_reference,
                'amount' => (float) $repayment->amount,
                'payment_method' => (string) $repayment->payment_method,
                'method_label' => self::methodLabel($repayment->payment_method),
                // Same rule as Loan::remaining_balance: never shown below zero
                'balance' => max(0.0, round($totalPayable - $repaid, 2)),
            ];
        }

        return [
            'type' => self::TYPE_LOAN,
            'statement_number' => $this->statementNumber($member),
            'generated_at' => Carbon::now(),
            'sacco' => $this->saccoHeader($member),
            'member' => $this->memberHeader($member),
            'loan' => [
                'id' => (int) $loan->id,
                'reference' => (string) $loan->loan_reference,
                'principal' => (float) $loan->principal,
                'interest_rate' => (float) $loan->interest_rate,
                'interest_type' => ucfirst((string) $loan->interest_calculation_type),
                'total_interest' => (float) $loan->total_interest,
                'total_payable' => $totalPayable,
                'term_months' => (int) $loan->term_months,
                'applied_at' => $loan->applied_at,
                'approved_at' => $loan->approved_at,
                'disbursed_at' => $loan->disbursed_at,
                'due_date' => $loan->due_date,
                'status' => (string) $loan->status,
                'status_label' => self::loanStatusLabel((string) $loan->status),
            ],
            'repayments' => $rows,
            'total_repaid' => round($repaid, 2),
            'remaining_balance' => max(0.0, round($totalPayable - $repaid, 2)),
        ];
    }

    /**
     * One-page summary: savings balance, loans still owing, and the latest savings and repayment activity.
     *
     * @return array{type: string, statement_number: string, generated_at: Carbon, sacco: array{name: string, phone: ?string, email: ?string, address: ?string}, member: array{id: int, full_name: string, member_number: string}, savings_balance: float, outstanding_loans: list<array{id: int, reference: string, status_label: string, due_date: ?Carbon, total_payable: float, remaining_balance: float}>, total_owed: float, recent_activity: list<ActivityRow>}
     */
    public function accountSummary(Member $member): array
    {
        $savings = $this->ownSavings($member);
        $savingsBalance = round(
            (float) (clone $savings)->where('type', 'deposit')->sum('amount') - (float) (clone $savings)->where('type', 'withdrawal')->sum('amount'),
            2
        );

        $loans = Loan::withoutTenantScope()
            ->where('sacco_id', $member->sacco_id)
            ->where('member_id', $member->id)
            ->whereIn('status', Loan::STATUS_GROUPS['outstanding'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        $outstanding = [];
        foreach ($loans as $loan) {
            $remaining = $loan->remaining_balance;
            if ($remaining <= 0) {
                continue;
            }

            $outstanding[] = [
                'id' => (int) $loan->id,
                'reference' => (string) $loan->loan_reference,
                'status_label' => self::loanStatusLabel((string) $loan->status),
                'due_date' => $loan->due_date,
                'total_payable' => (float) $loan->total_amount,
                'remaining_balance' => $remaining,
            ];
        }

        $recentSavings = $this->ownSavings($member)
            ->orderByDesc('transaction_date')->orderByDesc('id')
            ->take(self::SUMMARY_ACTIVITY_LIMIT)->get()
            ->map(fn (Saving $saving) => [
                'date' => $saving->transaction_date,
                'kind' => $saving->isDeposit() ? 'Savings deposit' : 'Savings withdrawal',
                'reference' => (string) $saving->transaction_reference,
                'loan_reference' => null,
                'amount' => (float) $saving->amount,
                'direction' => $saving->isDeposit() ? 'in' : 'out',
                'sort' => [$saving->transaction_date->toDateString(), $saving->created_at?->toDateTimeString() ?? '', 1, $saving->id],
            ]);

        $recentRepayments = Repayment::withoutTenantScope()
            ->where('sacco_id', $member->sacco_id)
            ->where('member_id', $member->id)
            ->with(['loan' => fn ($query) => $query->withoutTenantScope()])
            ->orderByDesc('repayment_date')->orderByDesc('id')
            ->take(self::SUMMARY_ACTIVITY_LIMIT)->get()
            ->map(fn (Repayment $repayment) => [
                'date' => $repayment->repayment_date,
                'kind' => 'Loan repayment',
                'reference' => (string) $repayment->repayment_reference,
                'loan_reference' => $repayment->loan?->loan_reference,
                'amount' => (float) $repayment->amount,
                'direction' => 'out',
                'sort' => [$repayment->repayment_date->toDateString(), $repayment->created_at?->toDateTimeString() ?? '', 0, $repayment->id],
            ]);

        $activity = $recentSavings->concat($recentRepayments)
            ->sort(fn (array $a, array $b) => $b['sort'] <=> $a['sort'])
            ->take(self::SUMMARY_ACTIVITY_LIMIT)
            ->map(function (array $row) {
                unset($row['sort']);

                return $row;
            })
            ->values()
            ->all();

        return [
            'type' => self::TYPE_SUMMARY,
            'statement_number' => $this->statementNumber($member),
            'generated_at' => Carbon::now(),
            'sacco' => $this->saccoHeader($member),
            'member' => $this->memberHeader($member),
            'savings_balance' => $savingsBalance,
            'outstanding_loans' => $outstanding,
            'total_owed' => round(array_sum(array_column($outstanding, 'remaining_balance')), 2),
            'recent_activity' => $activity,
        ];
    }

    /**
     * Readable payment method, e.g. "mtn_momo" becomes "Mtn Momo" (same wording as the portal pages).
     */
    public static function methodLabel(?string $method): string
    {
        return ucwords(str_replace('_', ' ', (string) $method));
    }

    /**
     * Loan status in words a member understands.
     */
    public static function loanStatusLabel(string $status): string
    {
        return match ($status) {
            'pending' => 'Waiting for a decision',
            'approved' => 'Approved, not yet paid out',
            'rejected' => 'Not approved',
            'disbursed' => 'Being repaid',
            'overdue' => 'Overdue',
            'defaulted' => 'In default',
            'closed' => 'Fully repaid',
            default => ucfirst($status),
        };
    }

    /**
     * The member's savings ledger, pinned to their SACCO regardless of who is signed in.
     *
     * @return Builder<Saving>
     */
    private function ownSavings(Member $member)
    {
        return Saving::withoutTenantScope()
            ->where('sacco_id', $member->sacco_id)
            ->where('member_id', $member->id);
    }

    private function statementNumber(Member $member): string
    {
        $now = Carbon::now();

        return sprintf('STM-%s-%d-%d-%s', $now->format('Y'), (int) $member->sacco_id, (int) $member->id, $now->format('YmdHis'));
    }

    /**
     * @return array{name: string, phone: ?string, email: ?string, address: ?string}
     */
    private function saccoHeader(Member $member): array
    {
        $sacco = $member->sacco()->first();

        return [
            'name' => (string) ($sacco?->name ?? 'SACCO'),
            'phone' => $sacco?->phone,
            'email' => $sacco?->email,
            'address' => $sacco?->address,
        ];
    }

    /**
     * Only what identifies the member on paper: no national ID, phone or address.
     *
     * @return array{id: int, full_name: string, member_number: string}
     */
    private function memberHeader(Member $member): array
    {
        return [
            'id' => (int) $member->id,
            'full_name' => (string) $member->full_name,
            'member_number' => (string) $member->member_number,
        ];
    }
}
