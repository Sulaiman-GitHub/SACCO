@extends('portal.statements.pdf.layout')

@section('body')
<div class="section">
    <table class="grid">
        <tr class="strong"><td>Savings balance</td><td class="num">UGX {{ number_format($statement['savings_balance'], 2) }}</td></tr>
        <tr class="strong"><td>Owed on loans</td><td class="num">UGX {{ number_format($statement['total_owed'], 2) }}</td></tr>
    </table>
</div>

<div class="section">
    <p class="section-title">Loans still being repaid</p>
    <table class="grid">
        <thead>
            <tr><th>Loan</th><th>Status</th><th>Due date</th><th class="num">Total to repay (UGX)</th><th class="num">Balance owed (UGX)</th></tr>
        </thead>
        <tbody>
            @forelse($statement['outstanding_loans'] as $loan)
                <tr>
                    <td>{{ $loan['reference'] }}</td>
                    <td>{{ $loan['status_label'] }}</td>
                    <td>{{ $loan['due_date']?->format('d M Y') ?? '—' }}</td>
                    <td class="num">{{ number_format($loan['total_payable'], 2) }}</td>
                    <td class="num">{{ number_format($loan['remaining_balance'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">You owe nothing on loans.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="section">
    <p class="section-title">Latest activity</p>
    <table class="grid">
        <thead>
            <tr><th>Date</th><th>Type</th><th>Reference</th><th>Loan</th><th class="num">Money in (UGX)</th><th class="num">Money out (UGX)</th></tr>
        </thead>
        <tbody>
            @forelse($statement['recent_activity'] as $item)
                <tr>
                    <td>{{ $item['date']->format('d M Y') }}</td>
                    <td>{{ $item['kind'] }}</td>
                    <td>{{ $item['reference'] }}</td>
                    <td>{{ $item['loan_reference'] }}</td>
                    <td class="num">{{ $item['direction'] === 'in' ? number_format($item['amount'], 2) : '' }}</td>
                    <td class="num">{{ $item['direction'] === 'in' ? '' : number_format($item['amount'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">No transactions recorded yet.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection
