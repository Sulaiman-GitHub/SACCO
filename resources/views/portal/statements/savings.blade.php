@extends('layouts.portal')

@section('title', 'Savings statement')
@section('page_title', 'Savings statement')

@section('content')
@php($query = ['from' => $statement['from']->toDateString(), 'to' => $statement['to']->toDateString()])
@include('portal.statements.partials.header', [
    'period' => \App\Services\StatementExporter::periodLabel($statement),
    'downloadRoute' => fn (string $format) => route('portal.statements.savings.download', ['format' => $format] + $query),
])

<div class="row g-3 mb-3">
    <div class="col-6 col-md-3"><div class="sacco-card mb-0 h-100"><div class="stat-title">Opening balance</div><div class="font-monospace fw-bold">UGX {{ number_format($statement['opening_balance'], 2) }}</div></div></div>
    <div class="col-6 col-md-3"><div class="sacco-card mb-0 h-100"><div class="stat-title">Deposits</div><div class="font-monospace fw-bold" style="color: var(--color-risk-low);">UGX {{ number_format($statement['total_deposits'], 2) }}</div></div></div>
    <div class="col-6 col-md-3"><div class="sacco-card mb-0 h-100"><div class="stat-title">Withdrawals</div><div class="font-monospace fw-bold">UGX {{ number_format($statement['total_withdrawals'], 2) }}</div></div></div>
    <div class="col-6 col-md-3"><div class="sacco-card mb-0 h-100"><div class="stat-title">Closing balance</div><div class="font-monospace fw-bold" style="color: var(--color-teal);">UGX {{ number_format($statement['closing_balance'], 2) }}</div></div></div>
</div>

<div class="sacco-card">
    <div class="sacco-card-header">
        <h2 style="font-size: 15px; margin: 0;">Transactions</h2>
        <span class="text-muted" style="font-size: 12px;">Oldest first, with the balance after each one</span>
    </div>

    {{-- Phones get a compact list; tablets and up get the full table. --}}
    <ul class="txn-list d-md-none">
        <li>
            <div class="txn-main"><div>Opening balance</div><div class="txn-meta">{{ $statement['from']->format('d M Y') }}</div></div>
            <div class="txn-amount">{{ number_format($statement['opening_balance'], 2) }}</div>
        </li>
        @forelse($statement['transactions'] as $txn)
            <li>
                <div class="txn-main">
                    <span class="{{ $txn['deposit'] !== null ? 'badge-active' : 'badge-neutral' }}">{{ $txn['description'] }}</span>
                    <div class="mt-1">{{ $txn['date']->format('d M Y') }}</div>
                    <div class="txn-meta">{{ $txn['reference'] }} &bull; {{ $txn['method_label'] }}</div>
                    <div class="txn-meta">Balance UGX {{ number_format($txn['balance'], 2) }}</div>
                </div>
                <div class="txn-amount" style="color: {{ $txn['deposit'] !== null ? 'var(--color-risk-low)' : 'var(--color-slate)' }};">
                    {{ $txn['deposit'] !== null ? '+' : '−' }}{{ number_format($txn['deposit'] ?? $txn['withdrawal'], 2) }}
                </div>
            </li>
        @empty
            <li class="text-muted">No savings transactions in this period.</li>
        @endforelse
        <li>
            <div class="txn-main"><div class="fw-bold">Closing balance</div><div class="txn-meta">{{ $statement['to']->format('d M Y') }}</div></div>
            <div class="txn-amount">{{ number_format($statement['closing_balance'], 2) }}</div>
        </li>
    </ul>

    <div class="table-responsive d-none d-md-block">
        <table class="sacco-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Reference</th>
                    <th>Description</th>
                    <th>Method</th>
                    <th class="text-end">Deposit (UGX)</th>
                    <th class="text-end">Withdrawal (UGX)</th>
                    <th class="text-end">Balance (UGX)</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ $statement['from']->format('d M Y') }}</td>
                    <td></td>
                    <td class="fw-semibold">Opening balance</td>
                    <td></td><td></td><td></td>
                    <td class="text-end font-monospace fw-semibold">{{ number_format($statement['opening_balance'], 2) }}</td>
                </tr>
                @forelse($statement['transactions'] as $txn)
                    <tr>
                        <td>{{ $txn['date']->format('d M Y') }}</td>
                        <td class="font-monospace">{{ $txn['reference'] }}</td>
                        <td>{{ $txn['description'] }}</td>
                        <td>{{ $txn['method_label'] }}</td>
                        <td class="text-end font-monospace">{{ $txn['deposit'] !== null ? number_format($txn['deposit'], 2) : '' }}</td>
                        <td class="text-end font-monospace">{{ $txn['withdrawal'] !== null ? number_format($txn['withdrawal'], 2) : '' }}</td>
                        <td class="text-end font-monospace fw-semibold">{{ number_format($txn['balance'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">No savings transactions in this period.</td></tr>
                @endforelse
                <tr>
                    <td></td><td></td>
                    <td class="fw-semibold">Totals</td>
                    <td></td>
                    <td class="text-end font-monospace fw-semibold">{{ number_format($statement['total_deposits'], 2) }}</td>
                    <td class="text-end font-monospace fw-semibold">{{ number_format($statement['total_withdrawals'], 2) }}</td>
                    <td></td>
                </tr>
                <tr>
                    <td>{{ $statement['to']->format('d M Y') }}</td>
                    <td></td>
                    <td class="fw-bold">Closing balance</td>
                    <td></td><td></td><td></td>
                    <td class="text-end font-monospace fw-bold">{{ number_format($statement['closing_balance'], 2) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    @include('portal.statements.partials.footer')
</div>
@endsection
