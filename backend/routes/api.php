<?php

use App\Http\Controllers\Api\ApiReadinessController;
use App\Http\Controllers\Api\ActiveCompanyController;
use App\Http\Controllers\Api\CompanyMemberDirectoryController;
use App\Http\Controllers\Api\CompanyMemberManagementController;
use App\Http\Controllers\Api\WorkspacePreferencesController;
use App\Http\Controllers\Api\AdaptiveWindowPreferencesController;
use App\Http\Controllers\Api\DemoIncomingInvoicesController;
use App\Http\Controllers\Api\SyntheticReceiptSyncController;
use App\Http\Controllers\Api\SyntheticCommerceReviewController;
use App\Http\Controllers\Api\SyntheticLedgerScenarioController;
use App\Http\Controllers\Api\SyntheticCrmPipelineController;
use App\Http\Controllers\Api\UnifiedSyntheticBusinessGraphController;
use App\Http\Middleware\RequirePrivilegedTwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Process liveness only. No DB assertion, version, environment or tenant data.
Route::get('/health', static fn (): JsonResponse => response()
    ->json(['status' => 'ok'])->header('Cache-Control', 'no-store'))
    ->middleware('throttle:30,1');

// Opt-in, limited, DB-only infrastructure probe; no identity or business data.
Route::get('/readiness', ApiReadinessController::class)->middleware('throttle:30,1');

// Session-only API. Browser cookies are verified by web guard; bearer tokens
// cannot bypass Fortify's interactive TOTP challenge.
Route::middleware(['auth:web','verified',RequirePrivilegedTwoFactor::class,'throttle:60,1'])->group(function (): void {
    Route::get('/me', function (Request $request): JsonResponse {
        $user = $request->user();

        $companies = $user->companies()
            ->where('companies.active', true)
            ->wherePivot('status', 'active')
            ->get(['companies.id','companies.name']);

        return response()->json(['data'=>[
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'companies' => $companies->map(fn ($company): array => [
                'id' => $company->id,
                'name' => $company->name,
            ])->values()->all(),
        ]])->header('Cache-Control','private, no-store');
    });

    Route::get('/companies/{companyId}/settings/document-approvals',
        [\App\Http\Controllers\Api\CompanyDocumentApprovalPolicyController::class,'show'])->whereNumber('companyId');
    Route::put('/companies/{companyId}/settings/document-approvals',
        [\App\Http\Controllers\Api\CompanyDocumentApprovalPolicyController::class,'update'])->whereNumber('companyId');

    Route::get('/me/active-company', [ActiveCompanyController::class, 'show']);
    Route::put('/me/active-company', [ActiveCompanyController::class, 'update']);

    Route::get('/companies/{companyId}/admin/members', [CompanyMemberDirectoryController::class, 'index'])->whereNumber('companyId');
    Route::patch('/companies/{companyId}/admin/members/{memberId}', [CompanyMemberManagementController::class, 'update'])->whereNumber('companyId')->whereNumber('memberId');

    Route::get('/companies/{companyId}/my/workspace-preferences',
        [WorkspacePreferencesController::class, 'show'])
        ->whereNumber('companyId');

    Route::put('/companies/{companyId}/my/workspace-preferences',
        [WorkspacePreferencesController::class, 'update'])
        ->whereNumber('companyId');
    // Authenticated, tenant-scoped, optimistic-concurrency adaptive view preferences.
    // View is the URL query parameter, and the user ID comes only from the session.
    Route::get('/companies/{companyId}/my/adaptive-views/{moduleKey}',
        [AdaptiveWindowPreferencesController::class, 'show'])
        ->whereNumber('companyId')->where('moduleKey', '[a-z_]+');
    Route::put('/companies/{companyId}/my/adaptive-views/{moduleKey}',
        [AdaptiveWindowPreferencesController::class, 'update'])
        ->whereNumber('companyId')->where('moduleKey', '[a-z_]+');

    // Proof-of-concept only: test/local + explicit flag + session+2FA+verified
    // + company Gate, encrypted synthetic envelope, no real financial side effects.
    Route::get('/companies/{companyId}/demo/sync-receipts/{documentId}',
        [SyntheticReceiptSyncController::class, 'show'])
        ->whereNumber('companyId')->where('documentId', '[A-Z0-9-]+');
    Route::get('/companies/{companyId}/demo/sync-receipts/{documentId}/latest',
        [SyntheticReceiptSyncController::class, 'latest'])
        ->whereNumber('companyId')->where('documentId', '[A-Z0-9-]+');
    Route::post('/companies/{companyId}/demo/sync-receipts/{documentId}',
        [SyntheticReceiptSyncController::class, 'store'])
        ->whereNumber('companyId')->where('documentId', '[A-Z0-9-]+');

    Route::match(['get','post'],'/companies/{companyId}/demo/field-modules',
        [SyntheticReceiptSyncController::class,'modules'])->whereNumber('companyId');
    Route::match(['get','post'],'/companies/{companyId}/demo/sync-receipts/{documentId}/delivery',
        [SyntheticReceiptSyncController::class,'delivery'])->whereNumber('companyId')->where('documentId','[A-Z0-9-]+');

    Route::match(['get','post'],'/companies/{companyId}/demo/sync-receipts/{documentId}/invoices/{invoiceId}/journal',
        [SyntheticReceiptSyncController::class,'fieldJournal'])->whereNumber('companyId')->whereNumber('invoiceId')
        ->where('documentId','[A-Z0-9-]+');

    // Authenticated synthetic inbox only. No external callbacks.
    foreach (['report', 'posAttempt', 'posObserve', 'posReconcile', 'events', 'retry', 'receive', 'reserve', 'approve', 'reconcile', 'webhook', 'plan', 'savePlan', 'reviewPlan', 'purchase', 'issue', 'workDocument', 'startOrder', 'inspectOrder', 'finishOrder', 'order', 'traceSerial', 'partner','purchaseOrder','goodsReceipt','supplierReturn','procurement','ledger','archive','restoreCheck','documents','document','annotate','recovery','postLedger','trialBalance','finance','invoice','closePeriod','statement','openItems','statements','unifiedPreview','unifiedPost','unifiedClose','crmInvoice','shopPreview','shopReserve','shopApprove','shopReturn'] as $operation) {
        $path = '/companies/{companyId}/demo/sp01'.($operation === 'report' ? '' : '/'.$operation);
        Route::match([in_array($operation, ['report','reconcile','ledger','trialBalance'], true) ? 'GET' : 'POST'], $path,
            [\App\Http\Controllers\Api\Sp01Controller::class, 'handle'])
            ->whereNumber('companyId')->name('sp01.'.$operation);
    }

    // Local/testing only + explicit flag + session/verified/TOTP + company RBAC.
    // PII-free synthetic staged orders. No live webhook or booking route.
    Route::get('/companies/{companyId}/demo/commerce-review',
        [SyntheticCommerceReviewController::class, 'index'])
        ->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/commerce-review/{orderId}/decision',
        [SyntheticCommerceReviewController::class, 'decide'])
        ->whereNumber('companyId')->whereNumber('orderId');

    // Local/testing ONLY: isolated synthetic ledger and inventory transaction scenario.
    // No production journal/inventory writes and no real posting endpoints.
    Route::get('/companies/{companyId}/demo/ledger-scenario',
        [SyntheticLedgerScenarioController::class, 'show'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/ledger-scenario/events',
        [SyntheticLedgerScenarioController::class, 'advance'])->whereNumber('companyId');


    Route::get('/companies/{companyId}/demo/commercial-documents/delivery_note/{documentId}/screen-evidence',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'screenEvidence'])->whereNumber('companyId')->whereNumber('documentId');
    Route::post('/companies/{companyId}/demo/commercial-documents/delivery_note/{documentId}/screen-evidence',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'recordScreenEvidence'])->whereNumber('companyId')->whereNumber('documentId');
    Route::get('/companies/{companyId}/demo/commercial-documents/sales_order/{documentId}/invoice-progress',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'invoiceProgress'])->whereNumber('companyId')->whereNumber('documentId');
    Route::get('/companies/{companyId}/demo/commercial-documents/sales_order/{documentId}/delivery-progress',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'progress'])->whereNumber('companyId')->whereNumber('documentId');
    Route::post('/companies/{companyId}/demo/commercial-documents/delivery_note/{documentId}/cancel-partial',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'cancelPartial'])->whereNumber('companyId')->whereNumber('documentId');
    Route::post('/companies/{companyId}/demo/commercial-documents/delivery_note/{documentId}/revise-partial',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'revisePartial'])->whereNumber('companyId')->whereNumber('documentId');
    Route::post('/companies/{companyId}/demo/commercial-documents/delivery_note/partial',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'partialDelivery'])->whereNumber('companyId');

    // R3.2B2: synthetic commercial workspace, local/testing only.
    Route::get('/companies/{companyId}/demo/commercial-documents/{kind}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'index'])->whereNumber('companyId')->whereIn('kind',['quote','proforma_invoice','sales_order','purchase_order','delivery_note']);
    Route::post('/companies/{companyId}/demo/commercial-documents/{kind}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'store'])->whereNumber('companyId')->whereIn('kind',['quote','proforma_invoice','sales_order','purchase_order','delivery_note']);
    Route::post('/companies/{companyId}/demo/commercial-documents/{kind}/derive',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'derive'])->whereNumber('companyId')->whereIn('kind',['quote','proforma_invoice','sales_order','purchase_order','delivery_note']);
    Route::get('/companies/{companyId}/demo/commercial-documents/{kind}/{documentId}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'show'])->whereNumber('companyId')->whereIn('kind',['quote','proforma_invoice','sales_order','purchase_order','delivery_note'])->whereNumber('documentId');
    Route::put('/companies/{companyId}/demo/commercial-documents/{kind}/{documentId}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'update'])->whereNumber('companyId')->whereIn('kind',['quote','proforma_invoice','sales_order','purchase_order','delivery_note'])->whereNumber('documentId');
    Route::post('/companies/{companyId}/demo/commercial-documents/{kind}/{documentId}/action',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'action'])->whereNumber('companyId')->whereIn('kind',['quote','proforma_invoice','sales_order','purchase_order','delivery_note'])->whereNumber('documentId');

    // R3.1C7: synthetic issued invoice workspace, disabled outside local/testing.
    Route::get('/companies/{companyId}/demo/issued-invoices',
        [\App\Http\Controllers\Api\SyntheticIssuedInvoiceController::class,'index'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/issued-invoices',
        [\App\Http\Controllers\Api\SyntheticIssuedInvoiceController::class,'store'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/issued-invoices/from-delivery',
        [\App\Http\Controllers\Api\SyntheticIssuedInvoiceController::class,'fromDelivery'])->whereNumber('companyId');
    Route::get('/companies/{companyId}/demo/issued-invoices/{invoiceId}',
        [\App\Http\Controllers\Api\SyntheticIssuedInvoiceController::class,'show'])->whereNumber('companyId')->whereNumber('invoiceId');
    Route::put('/companies/{companyId}/demo/issued-invoices/{invoiceId}',
        [\App\Http\Controllers\Api\SyntheticIssuedInvoiceController::class,'update'])->whereNumber('companyId')->whereNumber('invoiceId');
    Route::post('/companies/{companyId}/demo/issued-invoices/{invoiceId}/action',
        [\App\Http\Controllers\Api\SyntheticIssuedInvoiceController::class,'action'])->whereNumber('companyId')->whereNumber('invoiceId');

    // R3.1C2: isolated human review, never posts to the ledger.
    Route::get('/companies/{companyId}/demo/pending-invoices',
        [\App\Http\Controllers\Api\SyntheticApprovedInvoiceReviewController::class,'pendingIndex'])
        ->whereNumber('companyId');
    Route::get('/companies/{companyId}/demo/pending-invoices/{invoiceId}',
        [\App\Http\Controllers\Api\SyntheticApprovedInvoiceReviewController::class,'pendingShow'])
        ->whereNumber('companyId')->whereNumber('invoiceId');
    Route::post('/companies/{companyId}/demo/pending-invoices/{invoiceId}/confirm',
        [\App\Http\Controllers\Api\SyntheticApprovedInvoiceReviewController::class,'pendingConfirm'])
        ->whereNumber('companyId')->whereNumber('invoiceId');

    // R3.1B: reviewed invoice, active company and read-only synthetic preview.
    Route::get('/companies/{companyId}/demo/approved-invoices',
        [\App\Http\Controllers\Api\SyntheticApprovedInvoiceReviewController::class, 'index'])
        ->whereNumber('companyId');
    Route::get('/companies/{companyId}/demo/approved-invoices/{invoiceId}/review',
        [\App\Http\Controllers\Api\SyntheticApprovedInvoiceReviewController::class, 'show'])
        ->whereNumber('companyId')->whereNumber('invoiceId');

    // NEXT26: local/testing read-only preview of a real-schema SYN demo draft only.
    // Never expose a production posting endpoint or accept a journal payload to write.
    Route::get('/companies/{companyId}/demo/journal-previews/{journalId}',
        [\App\Http\Controllers\Api\SyntheticJournalPreviewController::class, 'show'])
        ->whereNumber('companyId')->whereNumber('journalId');

    // R64: restore only synthetic valuation positions from a proven original issue.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/stock-return',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'stockReturn'])
        ->whereNumber('companyId')->whereNumber('documentId');

    // R70: read-only explicit commercial tax evidence; not an official VAT register.
    Route::get('/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/advance/{accountId}/{reference}/tax-evidence/{itemId}/{month}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'commercialTaxEvidence'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('accountId')->whereNumber('itemId')
        ->where('reference','SYN-BTX-[0-9]{1,12}')->where('month','20[0-9]{2}-(0[1-9]|1[0-2])');

    // R63: synthetic advance bank evidence and tax control, no actual payment or tax filing.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/advance/{accountId}/{reference}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'advanceReceipt'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('accountId')->where('reference','SYN-BTX-[0-9]{1,12}');

    // R82: read-only production ledger/compensation proof; never a posting endpoint.
    Route::get('/companies/{companyId}/demo/production-ledger/{reference}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'productionLedgerEvidence'])
        ->whereNumber('companyId')->where('reference','SYN-VAL-WO-[0-9]{1,12}');

    // R72: read-only financial and original-cost stock reconciliation.
    Route::get('/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/receivable/{itemId}/return-evidence',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'commercialReturnEvidence'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('itemId');

    // R67: isolated correction compensation, not a payment/refund.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/receivable/{itemId}/compensate/{date}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'correctionCompensation'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('itemId')->where('date','20[0-9]{2}-[0-9]{2}-[0-9]{2}');

    // R62: correction capacity application, never bank payment or journal posting.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/receivable/{itemId}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'correctionReceivable'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('itemId');

    // R66: same-period managed storno; never a bank refund.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/advance-clearing/{itemId}/reverse/{date}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'advanceClearingReversal'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('itemId')->where('date','20[0-9]{2}-[0-9]{2}-[0-9]{2}');

    // R65: final invoice advance clearing preview/prepare, never a posting or payment endpoint.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/advance-clearing/{itemId}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'advanceClearing'])
        ->whereNumber('companyId')->whereNumber('documentId')->whereNumber('itemId');

    // R61: adjustment workflow does not provide a posting or payment API.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/adjustment_document/{documentId}/workflow',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'adjustmentWorkflow'])
        ->whereNumber('companyId')->whereNumber('documentId');

    // R60: source-bound synthetic control documents only, no generic upload or sending.
    Route::match(['get','post'],'/companies/{companyId}/demo/archive-evidence/{kind}/{documentId}',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'archiveEvidence'])
        ->whereNumber('companyId')->whereNumber('documentId')
        ->whereIn('kind',['quote_released','quote_accepted','proforma_invoice','sales_order','purchase_order','delivery_note','issued_invoice','adjustment_document']);
    Route::get('/companies/{companyId}/demo/archive-evidence/{kind}/{documentId}/pdf',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'archiveEvidencePdf'])
        ->whereNumber('companyId')->whereNumber('documentId')
        ->whereIn('kind',['quote_released','quote_accepted','proforma_invoice','sales_order','purchase_order','delivery_note','issued_invoice','adjustment_document']);

    // R58: explicit synthetic review only, no posting/payment route.
    Route::match(['get','post'],'/companies/{companyId}/demo/purchase-orders/{orderId}/invoices/{invoiceId}/match',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'purchaseMatch'])
        ->whereNumber('companyId')->whereNumber('orderId')->whereNumber('invoiceId');
    Route::match(['get','post'],'/companies/{companyId}/demo/purchase-orders/{orderId}/invoices/{invoiceId}/payable',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'purchasePayable'])
        ->whereNumber('companyId')->whereNumber('orderId')->whereNumber('invoiceId');

    // R46: in-memory QA only, existing first-party session/MFA middleware.
    Route::post('/companies/{companyId}/demo/crm/quote-from-opportunity',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'quoteFromCrm'])->whereNumber('companyId');
    Route::get('/companies/{companyId}/demo/crm/invoices/{invoiceId}/settlement',
        [\App\Http\Controllers\Api\SyntheticCommercialController::class,'crmInvoiceSettlement'])->whereNumber('companyId')->whereNumber('invoiceId');
    // NEXT12: explicitly enabled local/testing synthetic CRM only; no public ERP writes.
    Route::get('/companies/{companyId}/demo/crm/opportunities',
        [SyntheticCrmPipelineController::class, 'index'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/crm/opportunities',
        [SyntheticCrmPipelineController::class, 'store'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/crm/opportunities/{dealId}/advance',
        [SyntheticCrmPipelineController::class, 'advance'])
        ->whereNumber('companyId')->where('dealId', 'SYN-CRM-[A-Z0-9-]+');

    // NEXT22: read-only unified CRM/order/audit view and non-posting stock plans.
    // Local/testing + three explicit flags + existing session/verified/TOTP/RBAC.
    Route::get('/companies/{companyId}/demo/business-graph',
        [UnifiedSyntheticBusinessGraphController::class, 'index'])
        ->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/business-graph/stock-plans',
        [UnifiedSyntheticBusinessGraphController::class, 'plan'])
        ->whereNumber('companyId');

    // Synthetic-only, explicit feature flag; never an accounting or OCR endpoint.
    Route::get('/companies/{companyId}/demo/incoming-invoices',
        [DemoIncomingInvoicesController::class, 'index'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/incoming-invoices',
        [DemoIncomingInvoicesController::class, 'store'])->whereNumber('companyId');
    Route::post('/companies/{companyId}/demo/incoming-invoices/{invoiceId}/approve',
        [DemoIncomingInvoicesController::class, 'approve'])
        ->whereNumber('companyId')->whereNumber('invoiceId');
});
