@extends('layouts.portal')

@section('title', 'Loan statement')
@section('page_title', 'Loan statement')

@section('content')
@php($loan = $statement['loan'])
@include('portal.statements.partials.header', [
    'downloadRoute' => fn (string $format) => route('portal.statements.loan.download', ['loan' => $loan['id'], 'format' => $format]),
])

<div class="sacco-card">
    <div class="sacco-card-header">
        <h2 class="font-monospace" style="font-size: 15px; margin: 0;">{{ $loan['reference'] }}</h2>
        <span class="badge-neutral">{{ $loan['status_label'] }}</span>
    </div>
    <div class="row g-3" style="font-size: 13px;">
        <div class="col-6 col-md-3"><div class="stat-title">Principal</div>UGX {{ number_format($loan['principal'], 2) }}</div>
        <div class="col-6 col-md-3"><div class="stat-title">Interest</div>{{ number_format($loan['interest_rate'], 2) }}% a year ({{ $loan['interest_type'] }})</div>
        <div class="col-6 col-md-3"><div class="stat-title">Total interest</div>UGX {{ number_format($loan['total_interest'], 2) }}</div>
        <div class="col-6 col-md-3"><div class="stat-title">Total to repay</div>UGX {{ number_format($loan['total_payable'], 2) }}</div>
        <div class="col-6 col-md-3"><div class="stat-title">Term</div>{{ $loan['term_months'] }} months</div>
        <div class="col-6 col-md-3"><div class="stat-title">Applied</div>{{ $loan['applied_at']?->format('d M Y') ?? '—' }}</div>
        <div class="col-6 col-md-3"><div class="stat-title">Paid out</div>{{ $loan['disbursed_at']?->format('d M Y') ?? '—' }}</div>
        <div class="col-6 col-md-3"><div class="stat-title">Due date</div>{{ $loan['due_date']?->format('d M Y') ?? '—' }}</div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-6"><div class="sacco-card mb-0 h-100"><div class="stat-title">Repaid so far</div><div class="font-monospace fw-bold" style="color: var(--color-risk-low);">UGX {{ number_format($statement['total_repaid'], 2) }}</div></div></div>
    <div class="col-6"><div class="sacco-card mb-0 h-100"><div class="stat-title">Balance owed now</div><div class="font-monospace fw-bold">UGX {{ number_format($statement['remaining_balance'], 2) }}</div></div></div>
</div>

<div class="sacco-card">
    <div class="sacco-card-header">
        <h2 style="font-size: 15px; margin: 0;">Repayments</h2>
        <span class="text-muted" style="font-size: 12px;">Oldest first, with the balance owed after each one</span>
    </div>

    <ul class="txn-list d-md-none">
        @forelse($statement['repayments'] as $repayment)
            <li>
                <div class="txn-main">
                    <div>{{ $repayment['date']->format('d M Y') }}</div>
                    <div class="txn-meta">{{ $repayment['reference'] }} &bull; {{ $repayment['method_label'] }}</div>
                    <div class="txn-meta">Balance owed UGX {{ number_format($repayment['balance'], 2) }}</div>
                </div>
                <div class="txn-amount">{{ number_format($repayment['amount'], 2) }}</div>
            </li>
        @empty
            <li class="text-muted">No repayments recorded for this loan yet.</li>
        @endforelse
    </ul>

    <div class="table-responsive d-none d-md-block">
        <table class="sacco-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Reference</th>
                    <th>Method</th>
                    <th class="text-end">Amount paid (UGX)</th>
                    <th class="text-end">Balance owed (UGX)</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ $loan['disbursed_at']?->format('d M Y') }}</td>
                    <td></td>
                    <td class="fw-semibold">Total to repay</td>
                    <td></td>
                    <td class="text-end font-monospace fw-semibold">{{ number_format($loan['total_payable'], 2) }}</td>
                </tr>
                @forelse($statement['repayments'] as $repayment)
                    <tr>
                        <td>{{ $repayment['date']->format('d M Y') }}</td>
                        <td class="font-monospace">{{ $repayment['reference'] }}</td>
                        <td>{{ $repayment['method_label'] }}</td>
                        <td class="text-end font-monospace">{{ number_format($repayment['amount'], 2) }}</td>
                        <td class="text-end font-monospace fw-semibold">{{ number_format($repayment['balance'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-4">No repayments recorded for this loan yet.</td></tr>
                @endforelse
                <tr>
                    <td></td><td></td>
                    <td class="fw-bold">Total repaid and balance owed now</td>
                    <td class="text-end font-monospace fw-semibold">{{ number_format($statement['total_repaid'], 2) }}</td>
                    <td class="text-end font-monospace fw-bold">{{ number_format($statement['remaining_balance'], 2) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
    @include('portal.statements.partials.footer')
</div>
@endsection
