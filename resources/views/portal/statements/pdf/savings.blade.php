@extends('portal.statements.pdf.layout')

@section('body')
<div class="section">
    <table class="grid">
        <thead>
            <tr>
                <th>Date</th>
                <th>Reference</th>
                <th>Description</th>
                <th>Method</th>
                <th class="num">Deposit (UGX)</th>
                <th class="num">Withdrawal (UGX)</th>
                <th class="num">Balance (UGX)</th>
            </tr>
        </thead>
        <tbody>
            <tr class="strong">
                <td>{{ $statement['from']?->format('d M Y') }}</td><td></td><td>Opening balance</td><td></td><td></td><td></td>
                <td class="num">{{ number_format($statement['opening_balance'], 2) }}</td>
            </tr>
            @forelse($statement['transactions'] as $txn)
                <tr>
                    <td>{{ $txn['date']->format('d M Y') }}</td>
                    <td>{{ $txn['reference'] }}</td>
                    <td>{{ $txn['description'] }}</td>
                    <td>{{ $txn['method_label'] }}</td>
                    <td class="num">{{ $txn['deposit'] !== null ? number_format($txn['deposit'], 2) : '' }}</td>
                    <td class="num">{{ $txn['withdrawal'] !== null ? number_format($txn['withdrawal'], 2) : '' }}</td>
                    <td class="num">{{ number_format($txn['balance'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="muted">No savings transactions in this period.</td></tr>
            @endforelse
            <tr class="strong">
                <td></td><td></td><td>Totals</td><td></td>
                <td class="num">{{ number_format($statement['total_deposits'], 2) }}</td>
                <td class="num">{{ number_format($statement['total_withdrawals'], 2) }}</td>
                <td></td>
            </tr>
            <tr class="strong">
                <td>{{ $statement['to']?->format('d M Y') }}</td><td></td><td>Closing balance</td><td></td><td></td><td></td>
                <td class="num">{{ number_format($statement['closing_balance'], 2) }}</td>
            </tr>
        </tbody>
    </table>
</div>
@endsection
