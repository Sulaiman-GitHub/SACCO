@extends('layouts.portal')

@section('title', 'Statements')
@section('page_title', 'My statements')

@section('content')
<p class="text-muted" style="font-size: 14px;">View a statement on screen, or download it as a PDF to print or share, or as a CSV file to open in a spreadsheet.</p>

<div class="sacco-card">
    <div class="sacco-card-header">
        <h2 style="font-size: 15px; margin: 0;"><i class="bi bi-wallet2 me-1"></i> Savings statement</h2>
    </div>
    <form method="GET" action="{{ route('portal.statements.savings') }}" novalidate>
        <div class="row g-3">
            <div class="col-12 col-md-4">
                <label for="from" class="form-label fw-semibold" style="font-size: 13px;">From</label>
                <input type="date" id="from" name="from" class="form-control @error('from') is-invalid @enderror"
                       value="{{ old('from', $defaultPeriod['from']) }}" max="{{ $defaultPeriod['to'] }}" required>
                @error('from')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12 col-md-4">
                <label for="to" class="form-label fw-semibold" style="font-size: 13px;">To</label>
                <input type="date" id="to" name="to" class="form-control @error('to') is-invalid @enderror"
                       value="{{ old('to', $defaultPeriod['to']) }}" max="{{ $defaultPeriod['to'] }}" required>
                @error('to')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12 col-md-4 d-flex align-items-end">
                <button type="submit" class="btn btn-brand-primary w-100"><i class="bi bi-eye me-1"></i> View statement</button>
            </div>
        </div>
        <div class="text-muted mt-2" style="font-size: 12px;">The last 3 months are filled in for you. A statement can cover up to {{ $maxYears }} years, ending today at the latest.</div>
    </form>
</div>

<div class="sacco-card">
    <div class="sacco-card-header">
        <h2 style="font-size: 15px; margin: 0;"><i class="bi bi-cash-stack me-1"></i> Loan statements</h2>
    </div>
    @if($loans->isEmpty())
        <div class="text-muted" style="font-size: 13px;">You have no loans that have been paid out, so there is no loan statement yet.</div>
    @else
        <ul class="txn-list">
            @foreach($loans as $loan)
                <li>
                    <div class="txn-main">
                        <div class="font-monospace fw-semibold">{{ $loan->loan_reference }}</div>
                        <div class="txn-meta">Paid out {{ $loan->disbursed_at?->format('d M Y') }} &bull; UGX {{ number_format($loan->principal, 2) }}</div>
                    </div>
                    <a href="{{ route('portal.statements.loan', $loan->id) }}" class="btn btn-sm btn-brand-outline">View</a>
                </li>
            @endforeach
        </ul>
    @endif
</div>

<div class="sacco-card">
    <div class="sacco-card-header">
        <h2 style="font-size: 15px; margin: 0;"><i class="bi bi-clipboard-data me-1"></i> Account summary</h2>
    </div>
    <p class="text-muted" style="font-size: 13px;">One page with your savings balance, what you still owe on loans, and your latest transactions.</p>
    <a href="{{ route('portal.statements.summary') }}" class="btn btn-brand-outline btn-block-mobile"><i class="bi bi-eye me-1"></i> View account summary</a>
</div>
@endsection
