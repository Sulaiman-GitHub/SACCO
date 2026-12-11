<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Requests\StatementPeriodRequest;
use App\Models\Loan;
use App\Models\Member;
use App\Services\AuditTrail;
use App\Services\StatementBuilder;
use App\Services\StatementExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Members' own statements: savings for a period, one loan, and an account summary, each as an
 * on-screen preview and as a PDF or CSV download. Read-only. The member always comes from the
 * `member` guard and a loan in the URL must be one of theirs (404 otherwise). Downloads are audited
 * and throttled; previews are not audited. Every response is marked no-store, private.
 */
class PortalStatementController extends Controller
{
    public function index(Request $request): Response
    {
        $member = $this->member($request);

        return $this->noStore(response()->view('portal.statements.index', [
            'member' => $member,
            'defaultPeriod' => StatementPeriodRequest::defaultPeriod(),
            'maxYears' => StatementPeriodRequest::MAX_YEARS,
            'loans' => $this->ownLoans($member)->whereNotNull('disbursed_at')->latest('disbursed_at')->latest('id')->get(),
        ]));
    }

    public function savings(StatementPeriodRequest $request, StatementBuilder $statements): Response
    {
        $statement = $statements->savingsStatement($this->member($request), $request->from(), $request->to());

        return $this->noStore(response()->view('portal.statements.savings', ['statement' => $statement]));
    }

    public function downloadSavings(StatementPeriodRequest $request, StatementBuilder $statements, StatementExporter $exporter, string $format): Response
    {
        $member = $this->member($request);

        return $this->download($member, $statements->savingsStatement($member, $request->from(), $request->to()), $exporter, $format);
    }

    public function loan(Request $request, StatementBuilder $statements, string $loan): Response
    {
        $statement = $statements->loanStatement($this->ownLoan($request, $loan));

        return $this->noStore(response()->view('portal.statements.loan', ['statement' => $statement]));
    }

    public function downloadLoan(Request $request, StatementBuilder $statements, StatementExporter $exporter, string $loan, string $format): Response
    {
        return $this->download($this->member($request), $statements->loanStatement($this->ownLoan($request, $loan)), $exporter, $format);
    }

    public function summary(Request $request, StatementBuilder $statements): Response
    {
        $statement = $statements->accountSummary($this->member($request));

        return $this->noStore(response()->view('portal.statements.summary', ['statement' => $statement]));
    }

    public function downloadSummary(Request $request, StatementBuilder $statements, StatementExporter $exporter, string $format): Response
    {
        $member = $this->member($request);

        return $this->download($member, $statements->accountSummary($member), $exporter, $format);
    }

    /**
     * Build the file, record the download in the audit trail, and send it as an attachment.
     *
     * @param  array<string, mixed>  $statement
     */
    private function download(Member $member, array $statement, StatementExporter $exporter, string $format): Response
    {
        abort_unless(in_array($format, StatementExporter::FORMATS, true), 404);

        $content = $format === 'pdf' ? $exporter->pdf($statement) : $exporter->csv($statement);

        app(AuditTrail::class)->record('statement.downloaded', $member, array_filter([
            'member_number' => $member->member_number,
            'statement_type' => StatementExporter::title($statement),
            'statement_number' => $statement['statement_number'],
            'period_from' => isset($statement['from']) ? $statement['from']->toDateString() : null,
            'period_to' => isset($statement['to']) ? $statement['to']->toDateString() : null,
            'loan_reference' => $statement['loan']['reference'] ?? null,
            'format' => strtoupper($format),
            'requested_by' => 'member_portal',
        ], fn ($value) => $value !== null));

        return $this->noStore(response($content, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $exporter->filename($statement, $format)),
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    /**
     * One of the signed-in member's own loans that has been paid out, or a 404. The loan is never taken from anywhere else.
     */
    private function ownLoan(Request $request, string $loanId): Loan
    {
        return $this->ownLoans($this->member($request))->whereNotNull('disbursed_at')->findOrFail($loanId);
    }

    /**
     * @return Builder<Loan>
     */
    private function ownLoans(Member $member)
    {
        return Loan::withoutTenantScope()
            ->where('sacco_id', $member->sacco_id)
            ->where('member_id', $member->id);
    }

    private function member(Request $request): Member
    {
        return $request->user('member');
    }

    private function noStore(Response $response): Response
    {
        return $response->header('Cache-Control', 'no-store, private');
    }
}
