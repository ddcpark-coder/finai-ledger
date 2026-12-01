<?php

namespace App\Http\Controllers\Api;

use App\Application\Accounting\PreviewSyntheticDraftJournal;
use App\Application\IncomingInvoices\SyntheticApprovedInvoiceJournalWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class SyntheticApprovedInvoiceReviewController
{
    public function index(Request $request, int $companyId,
        SyntheticApprovedInvoiceJournalWorkflow $workflow): JsonResponse
    {
        abort_unless(app()->environment('local', 'testing')
            && config('finai.synthetic_approved_invoice_workflow_enabled', false)
            && config('finai.synthetic_journal_preview_enabled', false), 404);
        Gate::authorize('company.access', $companyId);
        abort_unless($request->hasSession()
            && (int) $request->session()->get('active_company_id') === $companyId, 403);
        $validated = $request->validate(['after_id'=>['sometimes','integer','min:0','max:9007199254740991']]);
        try {
            $data = $workflow->candidates($companyId, (int) $request->user()->id,
                (int) ($validated['after_id'] ?? 0));
        } catch (\DomainException) {
            abort(403, 'Sintetični seznam ni na voljo.');
        }
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, int $companyId, int $invoiceId,
        SyntheticApprovedInvoiceJournalWorkflow $workflow, PreviewSyntheticDraftJournal $drafts): JsonResponse
    {
        abort_unless(app()->environment('local', 'testing')
            && config('finai.synthetic_approved_invoice_workflow_enabled', false)
            && config('finai.synthetic_journal_preview_enabled', false), 404);
        Gate::authorize('company.access', $companyId);
        abort_unless($request->hasSession()
            && (int) $request->session()->get('active_company_id') === $companyId, 403);
        try {
            $data = $workflow->preview($companyId, $invoiceId, (int) $request->user()->id, $drafts);
        } catch (\DomainException) {
            abort(422, 'Sintetični pregled ni na voljo.');
        }
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
