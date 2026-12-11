<?php

namespace App\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Turns a statement from StatementBuilder into a PDF or CSV file. Both formats show the same rows as
 * the on-screen preview, and only the fields meant for the member: no notes, scores or staff details.
 */
class StatementExporter
{
    public const FORMATS = ['pdf', 'csv'];

    public const FOOTER = 'This statement is computer generated. Report any difference to your SACCO.';

    /**
     * @param  array<string, mixed>  $statement
     */
    public function pdf(array $statement): string
    {
        return Pdf::loadView('portal.statements.pdf.'.$this->type($statement), ['statement' => $statement])
            ->setPaper('a4', 'portrait')
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'isFontSubsettingEnabled' => true])
            ->output();
    }

    /**
     * UTF-8 with a byte order mark (so spreadsheet programs read the names correctly). Every text cell
     * that a spreadsheet would run as a formula is neutralised.
     *
     * @param  array<string, mixed>  $statement
     */
    public function csv(array $statement): string
    {
        $handle = fopen('php://temp', 'r+');

        foreach ($this->csvRows($statement) as $row) {
            fputcsv($handle, array_map(self::neutraliseFormula(...), $row), ',', '"', '');
        }

        rewind($handle);
        $body = (string) stream_get_contents($handle);
        fclose($handle);

        return "\u{FEFF}".$body;
    }

    /**
     * Download name: the statement number only, never the member's name.
     *
     * @param  array<string, mixed>  $statement
     */
    public function filename(array $statement, string $format): string
    {
        return $statement['statement_number'].'.'.$format;
    }

    /**
     * The statement's period in words, for headers and the audit trail.
     *
     * @param  array<string, mixed>  $statement
     */
    public static function periodLabel(array $statement): string
    {
        $from = $statement['from'] ?? null;
        $to = $statement['to'] ?? null;

        if ($from instanceof CarbonInterface && $to instanceof CarbonInterface) {
            return $from->format('d M Y').' to '.$to->format('d M Y');
        }

        return 'All transactions';
    }

    /**
     * Prefix cells that spreadsheets would execute as formulas (names and references can be typed by people).
     */
    public static function neutraliseFormula(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $statement
     * @return list<list<string|null>>
     */
    private function csvRows(array $statement): array
    {
        $rows = [
            [$this->title($statement)],
            ['SACCO', $statement['sacco']['name']],
            ['Member', $statement['member']['full_name']],
            ['Member number', $statement['member']['member_number']],
        ];

        if ($statement['type'] === StatementBuilder::TYPE_SAVINGS) {
            $rows[] = ['Period', self::periodLabel($statement)];
        }

        $rows[] = ['Statement number', $statement['statement_number']];
        $rows[] = ['Generated', $statement['generated_at']->format('d M Y H:i')];
        $rows[] = [];

        $rows = array_merge($rows, match ($statement['type']) {
            StatementBuilder::TYPE_SAVINGS => $this->savingsRows($statement),
            StatementBuilder::TYPE_LOAN => $this->loanRows($statement),
            StatementBuilder::TYPE_SUMMARY => $this->summaryRows($statement),
        });

        $rows[] = [];
        $rows[] = [self::FOOTER];

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $statement
     * @return list<list<string|null>>
     */
    private function savingsRows(array $statement): array
    {
        $rows = [
            ['Date', 'Reference', 'Description', 'Method', 'Deposit (UGX)', 'Withdrawal (UGX)', 'Balance (UGX)'],
            [$this->date($statement['from']), '', 'Opening balance', '', '', '', $this->amount($statement['opening_balance'])],
        ];

        foreach ($statement['transactions'] as $txn) {
            $rows[] = [
                $this->date($txn['date']),
                $txn['reference'],
                $txn['description'],
                $txn['method_label'],
                $txn['deposit'] !== null ? $this->amount($txn['deposit']) : '',
                $txn['withdrawal'] !== null ? $this->amount($txn['withdrawal']) : '',
                $this->amount($txn['balance']),
            ];
        }

        $rows[] = ['', '', 'Totals', '', $this->amount($statement['total_deposits']), $this->amount($statement['total_withdrawals']), ''];
        $rows[] = [$this->date($statement['to']), '', 'Closing balance', '', '', '', $this->amount($statement['closing_balance'])];

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $statement
     * @return list<list<string|null>>
     */
    private function loanRows(array $statement): array
    {
        $loan = $statement['loan'];

        $rows = [
            ['Loan reference', $loan['reference']],
            ['Status', $loan['status_label']],
            ['Principal (UGX)', $this->amount($loan['principal'])],
            ['Interest rate (% a year)', number_format($loan['interest_rate'], 2, '.', '')],
            ['Interest method', $loan['interest_type']],
            ['Total interest (UGX)', $this->amount($loan['total_interest'])],
            ['Total to repay (UGX)', $this->amount($loan['total_payable'])],
            ['Term (months)', (string) $loan['term_months']],
            ['Applied', $this->date($loan['applied_at'])],
            ['Approved', $this->date($loan['approved_at'])],
            ['Paid out', $this->date($loan['disbursed_at'])],
            ['Due date', $this->date($loan['due_date'])],
            [],
            ['Date', 'Reference', 'Method', 'Amount paid (UGX)', 'Balance owed (UGX)'],
            [$this->date($loan['disbursed_at']), '', 'Total to repay', '', $this->amount($loan['total_payable'])],
        ];

        foreach ($statement['repayments'] as $repayment) {
            $rows[] = [
                $this->date($repayment['date']),
                $repayment['reference'],
                $repayment['method_label'],
                $this->amount($repayment['amount']),
                $this->amount($repayment['balance']),
            ];
        }

        $rows[] = ['', '', 'Total repaid', $this->amount($statement['total_repaid']), ''];
        $rows[] = ['', '', 'Balance owed now', '', $this->amount($statement['remaining_balance'])];

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $statement
     * @return list<list<string|null>>
     */
    private function summaryRows(array $statement): array
    {
        $rows = [
            ['Savings balance (UGX)', $this->amount($statement['savings_balance'])],
            ['Total owed on loans (UGX)', $this->amount($statement['total_owed'])],
            [],
            ['Loans still being repaid'],
            ['Loan reference', 'Status', 'Due date', 'Total to repay (UGX)', 'Balance owed (UGX)'],
        ];

        foreach ($statement['outstanding_loans'] as $loan) {
            $rows[] = [$loan['reference'], $loan['status_label'], $this->date($loan['due_date']), $this->amount($loan['total_payable']), $this->amount($loan['remaining_balance'])];
        }

        if ($statement['outstanding_loans'] === []) {
            $rows[] = ['None'];
        }

        $rows[] = [];
        $rows[] = ['Latest activity'];
        $rows[] = ['Date', 'Type', 'Reference', 'Loan', 'Money in (UGX)', 'Money out (UGX)'];

        foreach ($statement['recent_activity'] as $item) {
            $amount = $this->amount($item['amount']);
            $rows[] = [$this->date($item['date']), $item['kind'], $item['reference'], $item['loan_reference'] ?? '', $item['direction'] === 'in' ? $amount : '', $item['direction'] === 'in' ? '' : $amount];
        }

        if ($statement['recent_activity'] === []) {
            $rows[] = ['None'];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $statement
     */
    public static function title(array $statement): string
    {
        return match ($statement['type']) {
            StatementBuilder::TYPE_SAVINGS => 'Savings statement',
            StatementBuilder::TYPE_LOAN => 'Loan statement',
            StatementBuilder::TYPE_SUMMARY => 'Account summary',
        };
    }

    private function amount(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function date(?CarbonInterface $date): string
    {
        return $date?->format('Y-m-d') ?? '';
    }

    /**
     * @param  array<string, mixed>  $statement
     */
    private function type(array $statement): string
    {
        $type = (string) ($statement['type'] ?? '');

        if (! in_array($type, [StatementBuilder::TYPE_SAVINGS, StatementBuilder::TYPE_LOAN, StatementBuilder::TYPE_SUMMARY], true)) {
            throw new InvalidArgumentException("Unknown statement type [{$type}].");
        }

        return $type;
    }
}
