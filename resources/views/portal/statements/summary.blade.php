@extends('layouts.portal')

@section('title', 'Account summary')
@section('page_title', 'Account summary')

@section('content')
@include('portal.statements.partials.header', [
    'downloadRoute' => fn (string $format) => route('portal.statements.summary.download', ['format' => $format]),
])

<div class="row g-3 mb-3">
    <div class="col-6"><div class="sacco-card mb-0 h-100"><div class="stat-title">Savings balance</div><div class="font-monospace fw-bold" style="color: var(--color-teal);">UGX {{ number_format($statement['savings_balance'], 2) }}</div></div></div>
    <div class="col-6"><div class="sacco-card mb-0 h-100"><div class="stat-title">Owed on loans</div><div class="font-monospace fw-bold">UGX {{ number_format($statement['total_owed'], 2) }}</div></div></div>
</div>

<div class="sacco-card">
    <div class="sacco-card-header"><h2 style="font-size: 15px; margin: 0;">Loans still being repaid</h2></div>
    <ul class="txn-list">
        @forelse($statement['outstanding_loans'] as $loan)
            <li>
                <div class="txn-main">
                    <div class="font-monospace fw-semibold">{{ $loan['reference'] }}</div>
                    <div class="txn-meta">{{ $loan['status_label'] }} &bull; due {{ $loan['due_date']?->format('d M Y') ?? '—' }} &bull; total UGX {{ number_format($loan['total_payable'], 2) }}</div>
                </div>
                <div class="txn-amount">{{ number_format($loan['remaining_balance'], 2) }}</div>
            </li>
        @empty
            <li class="text-muted">You owe nothing on loans.</li>
        @endforelse
    </ul>
</div>

<div class="sacco-card">
    <div class="sacco-card-header"><h2 style="font-size: 15px; margin: 0;">Latest activity</h2></div>
    <ul class="txn-list">
        @forelse($statement['recent_activity'] as $item)
            <li>
                <div class="txn-main">
                    <div>{{ $item['kind'] }}</div>
                    <div class="txn-meta">{{ $item['date']->format('d M Y') }} &bull; {{ $item['reference'] }}@if($item['loan_reference']) &bull; {{ $item['loan_reference'] }}@endif</div>
                </div>
                <div class="txn-amount" style="color: {{ $item['direction'] === 'in' ? 'var(--color-risk-low)' : 'var(--color-slate)' }};">
                    {{ $item['direction'] === 'in' ? '+' : '−' }}{{ number_format($item['amount'], 2) }}
                </div>
            </li>
        @empty
            <li class="text-muted">No transactions recorded yet.</li>
        @endforelse
    </ul>
    @include('portal.statements.partials.footer')
</div>
@endsection
