@extends('portal.statements.pdf.layout')

@section('body')
@php($loan = $statement['loan'])
<div class="section">
    <p class="section-title">Loan {{ $loan['reference'] }} &middot; {{ $loan['status_label'] }}</p>
    <table class="grid">
        <tr>
            <td>Principal</td><td class="num">UGX {{ number_format($loan['principal'], 2) }}</td>
            <td>Interest</td><td class="num">{{ number_format($loan['interest_rate'], 2) }}% a year ({{ $loan['interest_type'] }})</td>
        </tr>
        <tr>
            <td>Total interest</td><td class="num">UGX {{ number_format($loan['total_interest'], 2) }}</td>
            <td>Total to repay</td><td class="num">UGX {{ number_format($loan['total_payable'], 2) }}</td>
        </tr>
        <tr>
            <td>Term</td><td class="num">{{ $loan['term_months'] }} months</td>
            <td>Applied</td><td class="num">{{ $loan['applied_at']?->format('d M Y') ?? '—' }}</td>
        </tr>
        <tr>
            <td>Approved</td><td class="num">{{ $loan['approved_at']?->format('d M Y') ?? '—' }}</td>
            <td>Paid out</td><td class="num">{{ $loan['disbursed_at']?->format('d M Y') ?? '—' }}</td>
        </tr>
        <tr>
            <td>Due date</td><td class="num">{{ $loan['due_date']?->format('d M Y') ?? '—' }}</td>
            <td>Balance owed now</td><td class="num"><strong>UGX {{ number_format($statement['remaining_balance'], 2) }}</strong></td>
        </tr>
    </table>
</div>

<div class="section">
    <p class="section-title">Repayments</p>
    <table class="grid">
        <thead>
            <tr>
                <th>Date</th>
                <th>Reference</th>
                <th>Method</th>
                <th class="num">Amount paid (UGX)</th>
                <th class="num">Balance owed (UGX)</th>
            </tr>
        </thead>
        <tbody>
            <tr class="strong">
                <td>{{ $loan['disbursed_at']?->format('d M Y') }}</td><td></td><td>Total to repay</td><td></td>
                <td class="num">{{ number_format($loan['total_payable'], 2) }}</td>
            </tr>
            @forelse($statement['repayments'] as $repayment)
                <tr>
                    <td>{{ $repayment['date']->format('d M Y') }}</td>
                    <td>{{ $repayment['reference'] }}</td>
                    <td>{{ $repayment['method_label'] }}</td>
                    <td class="num">{{ number_format($repayment['amount'], 2) }}</td>
                    <td class="num">{{ number_format($repayment['balance'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">No repayments recorded for this loan yet.</td></tr>
            @endforelse
            <tr class="strong">
                <td></td><td></td><td>Total repaid and balance owed now</td>
                <td class="num">{{ number_format($statement['total_repaid'], 2) }}</td>
                <td class="num">{{ number_format($statement['remaining_balance'], 2) }}</td>
            </tr>
        </tbody>
    </table>
</div>
@endsection
