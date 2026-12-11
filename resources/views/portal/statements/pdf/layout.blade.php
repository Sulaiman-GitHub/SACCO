{{-- Printable statement for the PDF download. Plain HTML and inline styles only: no scripts, no remote files. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $statement['statement_number'] }}</title>
    <style>
        @page { margin: 28px 32px 56px 32px; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #0F172A; }
        .brand-bar { height: 4px; background: #1FAE5C; margin-bottom: 12px; }
        h1 { font-size: 16px; margin: 0 0 2px 0; }
        .sacco { font-size: 13px; font-weight: bold; color: #1B7A6E; }
        .muted { color: #4A5058; }
        table { width: 100%; border-collapse: collapse; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .grid th { background: #F1F3F5; color: #4A5058; font-size: 9px; text-transform: uppercase; text-align: left; padding: 6px 5px; border-bottom: 1px solid #D8DCE0; }
        .grid td { padding: 5px; border-bottom: 1px solid #E5E8EB; }
        .num { text-align: right; white-space: nowrap; }
        .strong td { font-weight: bold; background: #F8F9FA; }
        .section { margin-top: 14px; }
        .section-title { font-size: 11px; font-weight: bold; margin: 0 0 6px 0; }
        .footer { position: fixed; bottom: -36px; left: 0; right: 0; font-size: 8.5px; color: #4A5058; border-top: 1px solid #D8DCE0; padding-top: 4px; }
    </style>
</head>
<body>
    <div class="footer">{{ \App\Services\StatementExporter::FOOTER }} &nbsp;&middot;&nbsp; {{ $statement['statement_number'] }}</div>
    <div class="brand-bar"></div>

    <table class="meta">
        <tr>
            <td style="width: 60%;">
                <div class="sacco">{{ $statement['sacco']['name'] }}</div>
                @if($statement['sacco']['address'])<div class="muted">{{ $statement['sacco']['address'] }}</div>@endif
                @if($statement['sacco']['phone'] || $statement['sacco']['email'])
                    <div class="muted">{{ collect([$statement['sacco']['phone'], $statement['sacco']['email']])->filter()->implode(' · ') }}</div>
                @endif
            </td>
            <td style="width: 40%; text-align: right;">
                <h1>{{ \App\Services\StatementExporter::title($statement) }}</h1>
                <div class="muted">Statement number</div>
                <div><strong>{{ $statement['statement_number'] }}</strong></div>
                <div class="muted">Generated {{ $statement['generated_at']->format('d M Y H:i') }}</div>
            </td>
        </tr>
    </table>

    <table class="meta section">
        <tr>
            <td style="width: 60%;">
                <div class="muted">Member</div>
                <div><strong>{{ $statement['member']['full_name'] }}</strong></div>
                <div>Member number {{ $statement['member']['member_number'] }}</div>
            </td>
            <td style="width: 40%; text-align: right;">
                @if($statement['type'] === \App\Services\StatementBuilder::TYPE_SAVINGS)
                    <div class="muted">Period</div>
                    <div><strong>{{ \App\Services\StatementExporter::periodLabel($statement) }}</strong></div>
                @endif
            </td>
        </tr>
    </table>

    @yield('body')
</body>
</html>
