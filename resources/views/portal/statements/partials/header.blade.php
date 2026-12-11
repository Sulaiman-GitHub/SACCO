{{-- Statement header and download buttons, shared by the three preview pages. Needs $statement and $downloadRoute (a closure taking the format). --}}
<div class="mb-3">
    <a href="{{ route('portal.statements.index') }}" class="text-decoration-none" style="font-size: 13px;"><i class="bi bi-arrow-left"></i> All statements</a>
</div>

<div class="sacco-card">
    <div class="d-flex flex-column flex-md-row justify-content-between gap-3">
        <div style="min-width: 0;">
            <div class="stat-title">{{ $statement['sacco']['name'] }}</div>
            <div class="fw-bold" style="font-size: 17px; overflow-wrap: anywhere;">{{ $statement['member']['full_name'] }}</div>
            <div class="text-muted" style="font-size: 13px;">Member number {{ $statement['member']['member_number'] }}</div>
            @isset($period)
                <div class="mt-1" style="font-size: 13px;">Period: <strong>{{ $period }}</strong></div>
            @endisset
        </div>
        <div class="text-md-end" style="font-size: 12px;">
            <div class="text-muted">Statement number</div>
            <div class="font-monospace fw-semibold" style="overflow-wrap: anywhere;">{{ $statement['statement_number'] }}</div>
            <div class="text-muted mt-1">Generated {{ $statement['generated_at']->format('d M Y H:i') }}</div>
        </div>
    </div>

    <div class="d-flex flex-column flex-sm-row gap-2 mt-3">
        <a href="{{ $downloadRoute('pdf') }}" class="btn btn-brand-primary" data-statement-download data-busy-label="Preparing PDF..." rel="nofollow">
            <i class="bi bi-file-earmark-pdf me-1"></i> Download PDF
        </a>
        <a href="{{ $downloadRoute('csv') }}" class="btn btn-brand-outline" data-statement-download data-busy-label="Preparing CSV..." rel="nofollow">
            <i class="bi bi-filetype-csv me-1"></i> Download CSV
        </a>
    </div>
</div>

@push('scripts')
<script>
    {{-- Same idea as the form lock elsewhere: one click per download, and nothing starts while offline. --}}
    (function () {
        document.querySelectorAll('[data-statement-download]').forEach(function (link) {
            link.addEventListener('click', function (event) {
                if (navigator.onLine === false) {
                    event.preventDefault();
                    if (window.SaccoUI && window.SaccoUI.toast) {
                        window.SaccoUI.toast("You're offline. Statements can be downloaded once you reconnect.");
                    }
                    return;
                }
                if (link.dataset.busy === '1') {
                    event.preventDefault();
                    return;
                }
                var idle = link.innerHTML;
                link.dataset.busy = '1';
                link.setAttribute('aria-disabled', 'true');
                link.classList.add('disabled');
                setTimeout(function () { link.textContent = link.dataset.busyLabel; }, 0);
                setTimeout(function () {
                    link.innerHTML = idle;
                    link.classList.remove('disabled');
                    link.removeAttribute('aria-disabled');
                    delete link.dataset.busy;
                }, 4000);
            });
        });
    })();
</script>
@endpush
