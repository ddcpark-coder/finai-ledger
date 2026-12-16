<?php

namespace App\Http\Controllers\Api;

use App\Application\Integrations\CompanyWorkflowAccess;
use App\Application\Sp01\CommerceEngine;
use App\Application\Sp01\MaterialPlan;
use App\Application\Sp01\ProductionOrder;
use App\Application\Sp01\GeneralLedger;
use App\Application\Sp01\FinanceBook;
use App\Application\Sp01\CrmInvoiceBridge;
use App\Application\Sp01\ShopFulfilment;
use App\Application\Sp01\BankBook;
use App\Application\Sp01\FinancialStatements;
use App\Application\Sp01\UnifiedFinancialPreview;
use App\Application\Sp01\UnifiedJournal;
use Illuminate\Support\Facades\DB;
use App\Application\Sp01\DocumentRegister;
use App\Application\Sp01\FullRecovery;
use App\Application\Sp01\Procurement;
use App\Application\Sp01\LedgerArchive;
use App\Application\Sp01\SerialTrace;
use App\Application\Sp01\WorkDocument;
use App\Application\Sp01\StockLedger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class Sp01Controller extends Controller
{
    public function handle(Request $request, int $companyId, CommerceEngine $engine,
        StockLedger $ledger): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) &&
            config('finai.synthetic_commerce_staging_enabled', false), 404);
        $actor = (int) $request->user()->id;
        $action = $request->route()->getName();
        try {
            CompanyWorkflowAccess::requirePermission($companyId, $actor,
                in_array($action, ['sp01.posAttempt','sp01.posReconcile','sp01.shopPreview','sp01.report','sp01.reconcile','sp01.plan','sp01.reviewPlan','sp01.workDocument','sp01.order','sp01.traceSerial','sp01.procurement','sp01.ledger','sp01.restoreCheck','sp01.documents','sp01.document','sp01.trialBalance','sp01.postLedger','sp01.recovery','sp01.finance','sp01.closePeriod','sp01.openItems','sp01.statements','sp01.unifiedPreview'], true) ? 'orders.read' : 'orders.write');
            if (in_array($action,['sp01.posAttempt','sp01.posObserve','sp01.posReconcile','sp01.postLedger','sp01.trialBalance','sp01.recovery','sp01.finance','sp01.closePeriod','sp01.openItems','sp01.statements','sp01.unifiedPreview','sp01.unifiedPost','sp01.unifiedClose','sp01.invoice','sp01.statement','sp01.supplierReturn'],true)) {
                CompanyWorkflowAccess::requirePermission($companyId,$actor,'ledger.read');
            }
            if (in_array($action,['sp01.posReconcile','sp01.shopApprove','sp01.shopReturn'],true)) {
                CompanyWorkflowAccess::requirePermission($companyId,$actor,'orders.approve');
            }
            if ($action==='sp01.crmInvoice') {
                foreach (['crm.read','orders.read','invoices.write','ledger.read','ledger.post'] as $permission) {
                    CompanyWorkflowAccess::requirePermission($companyId,$actor,$permission);
                }
            }
            if (in_array($action,['sp01.closePeriod','sp01.unifiedClose'],true)) {
                CompanyWorkflowAccess::requirePermission($companyId,$actor,'ledger.close_period');
            }
            if (in_array($action,['sp01.unifiedPost','sp01.unifiedClose','sp01.postLedger','sp01.invoice','sp01.statement','sp01.supplierReturn'],true)) {
                CompanyWorkflowAccess::requirePermission($companyId,$actor,'ledger.post');
            }
        } catch (\DomainException) {
            abort(403);
        }
        $key = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'];
        $bom = ['units'=>'required|integer|between:1,10000',
            'lines'=>'required|array|min:1|max:30'];
        $period = ['required','string','regex:/\A[0-9]{4}-(0[1-9]|1[0-2])\z/'];
        $posKey=['required','string','regex:/^SYN-[A-Z0-9_-]{1,48}$/D'];
        $rules = match ($action) {
            'sp01.posAttempt' => ['attempt'=>$posKey],
            'sp01.posObserve' => ['attempt'=>$posKey,'amount_cents'=>'required|integer|between:1,1000000000',
                'outcome'=>'required|string|in:approved,declined,cancelled,disconnected,timeout,unknown'],
            'sp01.posReconcile' => ['attempt'=>$posKey,'evidence'=>$posKey,
                'outcome'=>'required|string|in:approved,declined,cancelled'],
            'sp01.statement' => ['period'=>$period,'statement'=>$key,'lines'=>'required|array|min:1|max:100',
                'lines.*'=>'required|array:reference,direction,amount_cents','lines.*.reference'=>$key,
                'lines.*.direction'=>'required|string|in:in,out',
                'lines.*.amount_cents'=>'required|integer|between:1,2000000000'],
            'sp01.unifiedPost','sp01.unifiedClose','sp01.unifiedPreview' =>
                ($action==='sp01.unifiedPreview'?[]:['digest'=>['required','string','regex:/^[a-f0-9]{64}$/D']]) + ['period'=>$period,'links'=>'present|array|max:10000',
                'links.*'=>'required|array:stock,invoice','links.*.stock'=>'required|string|regex:/\\A[A-Za-z0-9._:-]{1,96}\\z/',
                'links.*.invoice'=>$key],
            'sp01.openItems','sp01.statements','sp01.finance','sp01.closePeriod' => ['period'=>$period],
            'sp01.shopPreview','sp01.shopApprove','sp01.shopReturn','sp01.shopReserve' =>
                ['order_id'=>'required|integer|between:1,999999999999']+
                ($action==='sp01.shopPreview'?[]:['digest'=>['required','string','regex:/^[a-f0-9]{64}$/D']])+
                ($action==='sp01.shopReserve'?['lots'=>'required|array|min:1|max:10','lots.*'=>$key]:[]),
            'sp01.crmInvoice' => ['period'=>$period,'invoice_id'=>'required|integer|between:1,999999999999'],
            'sp01.invoice' => ['period'=>$period,'document'=>$key,
                'kind'=>'required|string|in:issued,received,advance,credit',
                'net_cents'=>'required|integer|between:1,1000000000',
                'tax_cents'=>'required_without:vat_bps|integer|between:0,1000000000',
                'vat_bps'=>'required_without:tax_cents|integer|between:0,10000',
                'source'=>['sometimes', ...$key],'advance'=>['sometimes', ...$key],
                'refund'=>'sometimes|boolean|prohibited_unless:kind,credit'],
            'sp01.documents' => ['q'=>['sometimes', ...$key],'after_id'=>'sometimes|integer|min:0'],
            'sp01.document' => ['document'=>$key],
            'sp01.annotate' => ['document'=>$key,'key'=>$key,'version'=>'required|integer|min:0',
                'note'=>'required|string|max:500'],
            'sp01.recovery','sp01.postLedger','sp01.trialBalance' => [],
            'sp01.partner' => ['partner'=>$key,'kind'=>'required|string|in:supplier,subcontractor'],
            'sp01.purchaseOrder' => ['document'=>$key,'partner'=>$key],
            'sp01.supplierReturn' => ['document'=>$key,'receipt'=>$key,'sku'=>$key,'lot'=>$key,
                'serial'=>['sometimes',...$key],'period'=>$period,'quantity'=>'required|integer|between:1,10000',
                'invoice'=>$key,'credit'=>$key,'digest'=>'required|string|regex:/^[a-f0-9]{64}$/D'],
            'sp01.goodsReceipt' => ['document'=>$key,'serial'=>['sometimes',...$key],'receipt'=>$key,'sku'=>$key,'lot'=>$key,
                'quantity'=>'required|integer|between:1,10000','unit_cents'=>'required|integer|between:1,100000000'],
            'sp01.procurement','sp01.archive','sp01.restoreCheck' => ['document'=>$key],
            'sp01.ledger' => [],
            'sp01.startOrder' => ['document'=>$key,'sku'=>$key,'partner'=>['sometimes', ...$key],
                'external_cents'=>'sometimes|integer|between:0,1000000000'],
            'sp01.inspectOrder' => ['document'=>$key,'decision'=>'required|string|in:pass,hold','reference'=>$key],
            'sp01.finishOrder' => ['document'=>$key,'serials'=>'required|array|min:1|max:10000'],
            'sp01.order' => ['document'=>$key],
            'sp01.traceSerial' => ['serial'=>$key],
            'sp01.plan' => $bom,
            'sp01.savePlan' => $bom + ['document'=>$key,'digest'=>'required|string|size:64'],
            'sp01.reviewPlan','sp01.purchase','sp01.workDocument' => ['document'=>$key],
            'sp01.issue' => ['document'=>$key,'labor_cents'=>'sometimes|integer|between:0,1000000000',
                'overhead_cents'=>'sometimes|integer|between:0,1000000000'],
            'sp01.reconcile' => [],
            'sp01.webhook' => [],
            'sp01.reserve' => ['lines' => 'required|array|min:1|max:50',
                'lines.*' => 'required|array:source,sku,lot,quantity,total_cents',
                'lines.*.source' => $key, 'lines.*.sku' => $key, 'lines.*.lot' => $key],
            'sp01.approve' => ['sources' => 'required|array|min:1|max:50', 'sources.*' => $key],
            'sp01.report' => ['after_id' => 'sometimes|integer|min:0'],
            'sp01.retry' => ['event_key' => $key],
            'sp01.receive' => ['warehouse_id'=>'sometimes|integer|between:1,999999999999','source' => $key, 'sku' => $key, 'lot' => $key,
                'quantity' => 'required|integer|between:1,10000',
                'unit_cents' => 'required|integer|between:1,100000000'],
            'sp01.events' => ['serial'=>['sometimes', ...$key],'event_key' => $key, 'sku' => $key,
                'channel' => 'required|in:commerce,pos,rma',
                'quantity' => 'required|integer|between:1,10000',
                'unit_cents' => 'required|integer|between:1,100000000',
                'lot' => ['sometimes', ...$key], 'source_key' => ['sometimes', ...$key]],
        };
        $input = [];
        if ($action !== 'sp01.webhook') {
            abort_if((bool) array_diff(array_keys($request->all()), array_keys($rules)), 422);
            $input = $request->validate($rules);
            abort_if($action==='sp01.invoice' && preg_match('/^(SP02CRM_|SYN-OUT-)/i',$input['document']),422);
            foreach (['amount_cents','order_id','warehouse_id','invoice_id','vat_bps','net_cents','tax_cents','quantity', 'unit_cents','labor_cents','overhead_cents','external_cents'] as $field) {
                abort_if(isset($input[$field]) && !is_int($input[$field]), 422);
            }
        }
        try {
            $data = match ($action) {
                'sp01.posAttempt','sp01.posObserve','sp01.posReconcile' =>
                    app(\App\Application\Sp01\PosAttemptRegister::class)->run($companyId,$actor,$input,
                        match($action) {'sp01.posAttempt'=>'show','sp01.posObserve'=>'observe','sp01.posReconcile'=>'reconcile'}),
                'sp01.supplierReturn' => app(\App\Application\Sp01\SupplierReturn::class)->run($companyId,$actor,$input),
                'sp01.statement','sp01.openItems' => app(BankBook::class)->run($companyId,$actor,$input,$action),
                'sp01.unifiedPost','sp01.unifiedClose' => app(UnifiedJournal::class)->run(
                    $companyId,$actor,$input['period'],$input['links'],$input['digest'],$action==='sp01.unifiedClose'),
                'sp01.unifiedPreview' => app(UnifiedFinancialPreview::class)->report($companyId,$actor,$input['period'],$input['links']),
                'sp01.statements' => app(FinancialStatements::class)->report($companyId,$actor,$input['period']),
                'sp01.shopPreview','sp01.shopReserve','sp01.shopApprove','sp01.shopReturn' =>
                    app(ShopFulfilment::class)->run($companyId,$actor,$input['order_id'],strtolower(substr($action,9)),
                        $input['digest'] ?? null,$input['lots'] ?? []),
                'sp01.crmInvoice' => app(CrmInvoiceBridge::class)->import($companyId,$actor,$input['invoice_id'],$input['period']),
                'sp01.finance' => app(FinanceBook::class)->run($companyId,$actor,$input,$action)+[
                    'unified_close_required'=>\Illuminate\Support\Facades\Schema::hasTable('sp02_postings'),
                    'crm_import_available'=>CrmInvoiceBridge::available()],
                'sp01.invoice' => app(FinanceBook::class)->run($companyId,$actor,$input,$action),
                'sp01.closePeriod' => DB::transaction(function () use ($companyId,$actor,$input,$action) {
                    DB::table('companies')->where('id',$companyId)->lockForUpdate()->first();
                    if (\Illuminate\Support\Facades\Schema::hasTable('sp02_postings')) {
                        throw new \DomainException('Use reconciled close.');
                    }
                    app(GeneralLedger::class)->run($companyId,$actor,false);
                    $pending = DB::table('sp01_journal as j')->where('j.company_id',$companyId)
                        ->where('j.posted_at','like',$input['period'].'-%')
                        ->whereNotExists(function ($query) {
                            $query->selectRaw('1')->from('sp01_gl_lines as g')
                                ->whereColumn('g.company_id','j.company_id')->whereColumn('g.journal_id','j.id');
                        })->exists();
                    if ($pending) {
                        throw new \DomainException('Pending journal.');
                    }
                    app(FinancialStatements::class)->report($companyId,$actor,$input['period']);
                    return app(FinanceBook::class)->run($companyId,$actor,$input,$action);
                }),
                'sp01.documents','sp01.document','sp01.annotate' =>
                    app(DocumentRegister::class)->run($companyId,$actor,$input,$action),
                'sp01.recovery' => app(FullRecovery::class)->run($companyId,$actor),
                'sp01.postLedger','sp01.trialBalance' =>
                    app(GeneralLedger::class)->run($companyId,$actor,$action === 'sp01.postLedger'),
                'sp01.ledger','sp01.archive','sp01.restoreCheck' =>
                    app(LedgerArchive::class)->run($companyId,$actor,$action,$input),
                'sp01.partner','sp01.purchaseOrder','sp01.goodsReceipt','sp01.procurement' =>
                    app(Procurement::class)->run($companyId,$actor,$input,$action),
                'sp01.startOrder','sp01.inspectOrder','sp01.finishOrder','sp01.order' =>
                    app(ProductionOrder::class)->run($companyId,$actor,$input,$action),
                'sp01.traceSerial' => app(SerialTrace::class)->find($companyId,$actor,$input['serial']),
                'sp01.purchase','sp01.issue','sp01.workDocument' =>
                    app(WorkDocument::class)->run($companyId,$actor,$input,$action),
                'sp01.plan','sp01.savePlan','sp01.reviewPlan' =>
                    app(MaterialPlan::class)->run($companyId,$actor,$input,$action),
                'sp01.webhook' => $engine->webhook($companyId, $actor,
                    (string) $request->header('X-Sp01-Time'),
                    (string) $request->header('X-Sp01-Signature'), $request->getContent()),
                'sp01.reserve' => $ledger->reserveBatch($companyId, $actor, $input['lines']),
                'sp01.approve' => $ledger->approveBatch($companyId, $actor, $input['sources']),
                'sp01.reconcile' => $ledger->reconcile($companyId, $actor),
                'sp01.report' => $engine->report($companyId, $actor, (int) ($input['after_id'] ?? 0))+
                    ['shop_available'=>ShopFulfilment::available()],
                'sp01.events' => $engine->ingest($companyId, $actor, $input),
                'sp01.retry' => $engine->retry($companyId, $actor, $input['event_key']),
                'sp01.receive' => isset($input['warehouse_id']) ? app(ShopFulfilment::class)->receive(
                    $companyId,$actor,$input) : $ledger->receive($companyId, $actor, $input['source'],
                    $input['sku'], $input['lot'], $input['quantity'], $input['unit_cents']),
            };
        } catch (\DomainException) {
            abort(409, 'Synthetic operation rejected.');
        }
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
