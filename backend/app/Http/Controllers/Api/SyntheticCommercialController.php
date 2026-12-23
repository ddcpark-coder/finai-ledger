<?php

namespace App\Http\Controllers\Api;

use App\Application\Documents\SyntheticCommercialDocumentChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;

final class SyntheticCommercialController
{
    private function actor(Request $request,int $company): int
    {
        abort_unless(app()->environment('local','testing') &&
            config('finai.synthetic_commercial_chain_enabled',false),404);
        Gate::authorize('company.access',$company);
        abort_unless($request->hasSession() &&
            (int)$request->session()->get('active_company_id')===$company,403);
        return (int)$request->user()->id;
    }
    private function reply(callable $fn): JsonResponse
    {
        try {$data=$fn();}
        catch (\DomainException|\InvalidArgumentException) {abort(409,'Testno dejanje ni bilo izvedeno. Osveži dokument.');}
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }
    private function crmActor(Request $request,int $company): int
    {
        $actor=$this->actor($request,$company);
        abort_unless(config('finai.synthetic_crm_persistence_enabled',false) &&
            \App\Application\CRM\CrmQaDatabase::allowed(),404);
        return $actor;
    }
    public function quoteFromCrm(Request $request,int $companyId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->crmActor($request,$companyId);
        $input=$request->validate(['dealId'=>['required','string','regex:/^SYN-CRM-[A-Z0-9-]{2,40}$/D'],
            'version'=>['required','integer','min:1','max:5'],
            'partnerId'=>['required','integer','min:1','max:9007199254740991'],
            'date'=>['required','date_format:Y-m-d'],'until'=>['required','date_format:Y-m-d'],
            'taxPermille'=>['required','integer','in:0,95,220'],'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===7,422);
        return $this->reply(fn()=>$s->createFromCrm($companyId,$actor,$input['dealId'],(int)$input['version'],
            (int)$input['partnerId'],$input['date'],$input['until'],(int)$input['taxPermille']));
    }
    public function crmInvoiceSettlement(Request $request,int $companyId,int $invoiceId,
        \App\Application\Accounting\SyntheticOpenItemSettlement $s): JsonResponse
    {
        $actor=$this->crmActor($request,$companyId);
        abort_unless(config('finai.synthetic_issued_invoice_policy_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false),404);
        $input=$request->validate(['asOf'=>['required','date_format:Y-m-d']]);
        abort_unless(count($request->all())===1,422);
        return $this->reply(fn()=>$s->crmInvoiceSettlement($companyId,$actor,$invoiceId,$input['asOf']));
    }
    private function view(Request $request): bool
    {
        return $request->validate(['view'=>['required','in:write,approve']])['view']==='approve';
    }
    public function index(Request $request,int $companyId,string $kind,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);$view=$this->view($request);
        return $this->reply(fn()=>$s->workspace($companyId,$actor,$kind,$view));
    }
    public function show(Request $request,int $companyId,string $kind,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);$view=$this->view($request);
        return $this->reply(fn()=>$s->detail($companyId,$actor,$kind,$documentId,$view));
    }
    private function input(Request $request,bool $create): array
    {
        return $request->validate([
            'reference'=>$create?['required','string','regex:/^[0-9]{1,12}$/D']:['prohibited'],
            'partnerId'=>$create?['required','integer','min:1','max:9007199254740991']:['prohibited'],
            'snapshot'=>$create?['prohibited']:['required','string','regex:/^[a-f0-9]{64}$/D'],
            'date'=>['required','date_format:Y-m-d'],'until'=>['required','date_format:Y-m-d'],
            'items'=>['required','array','min:1','max:100'],
            'items.*'=>['required','array:quantity,unitCents,taxPermille,unit'],
            'items.*.unit'=>['sometimes','string','in:kos,m²'],
            'items.*.quantity'=>['required','integer','min:1','max:10000'],
            'items.*.unitCents'=>['required','integer','min:1','max:100000000'],
            'items.*.taxPermille'=>['required','integer','in:0,95,220'],
        ]);
    }
    private function items(array $input): array
    {
        abort_unless(array_is_list($input['items']),422);
        return array_map(fn($i)=>['quantity'=>(int)$i['quantity'],'unitCents'=>(int)$i['unitCents'],
            'taxPermille'=>(int)$i['taxPermille']]+(($i['unit']??'kos')==='m²'?['unit'=>'m²']:[]),$input['items']);
    }
    public function store(Request $request,int $companyId,string $kind,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);$input=$this->input($request,true);
        return $this->reply(fn()=>$s->createDraft($companyId,$actor,$kind,(int)$input['partnerId'],
            $input['reference'],$input['date'],$input['until'],$this->items($input)));
    }
    public function update(Request $request,int $companyId,string $kind,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);$input=$this->input($request,false);
        return $this->reply(fn()=>$s->editDraft($companyId,$actor,$kind,$documentId,$input['snapshot'],
            $input['date'],$input['until'],$this->items($input)));
    }
    public function derive(Request $request,int $companyId,string $kind,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate(['sourceId'=>['required','integer','min:1','max:9007199254740991'],
            'date'=>['required','date_format:Y-m-d'],'confirmed'=>['required','accepted'],
            'items'=>['prohibited'],'partnerId'=>['prohibited'],'totals'=>['prohibited']]);
        return $this->reply(fn()=>$s->deriveDraft($companyId,$actor,$kind,(int)$input['sourceId'],$input['date']));
    }
    public function screenEvidence(Request $request,int $companyId,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        return $this->reply(fn()=>$s->screenEvidence($companyId,$actor,$documentId));
    }
    public function recordScreenEvidence(Request $request,int $companyId,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(strlen($request->getContent())<=24000,413);
        $input=$request->validate(['sourceFingerprint'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'strokes'=>['required','array','min:1','max:16'],'strokes.*'=>['required','array','min:2','max:512'],
            'strokes.*.*'=>['required','array','size:2'],'strokes.*.*.*'=>['required','integer','min:0','max:1000'],
            'confirmed'=>['required','accepted'],'signer'=>['prohibited'],'signature'=>['prohibited'],'receipt'=>['prohibited']]);
        return $this->reply(fn()=>$s->recordScreenEvidence($companyId,$actor,$documentId,$input['sourceFingerprint'],$input['strokes']));
    }
    public function invoiceProgress(Request $request,int $companyId,int $documentId,\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(config('finai.synthetic_issued_invoice_policy_enabled',false),404);
        return $this->reply(fn()=>$s->orderInvoiceProgress($companyId,$actor,$documentId));
    }
    public function progress(Request $request,int $companyId,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        return $this->reply(fn()=>$s->deliveryProgress($companyId,$actor,$documentId));
    }
    public function partialDelivery(Request $request,int $companyId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate(['sourceId'=>['required','integer','min:1','max:9007199254740991'],
            'reference'=>['required','string','regex:/^[0-9]{1,12}$/D'],'date'=>['required','date_format:Y-m-d'],
            'allocation'=>['required','array','min:1','max:100'],'allocation.*'=>['required','integer','min:0','max:10000'],
            'confirmed'=>['required','accepted'],'items'=>['prohibited'],'totals'=>['prohibited'],'partnerId'=>['prohibited']]);
        abort_unless(array_is_list($input['allocation']),422);
        return $this->reply(fn()=>$s->derivePartialDelivery($companyId,$actor,(int)$input['sourceId'],
            $input['reference'],$input['date'],array_map(fn($q)=>(int)$q,$input['allocation'])));
    }
    public function cancelPartial(Request $request,int $companyId,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'reason'=>['required','in:quantity_change,duplicate_draft,no_longer_needed'],'confirmed'=>['required','accepted']]);
        return $this->reply(fn()=>$s->cancelPartialDelivery($companyId,$actor,$documentId,$input['snapshot'],$input['reason']));
    }
    public function revisePartial(Request $request,int $companyId,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'reference'=>['required','string','regex:/^[0-9]{1,12}$/D'],'date'=>['required','date_format:Y-m-d'],
            'allocation'=>['required','array','min:1','max:100'],'allocation.*'=>['required','integer','min:0','max:10000'],
            'confirmed'=>['required','accepted'],'items'=>['prohibited'],'totals'=>['prohibited'],'sourceId'=>['prohibited']]);
        abort_unless(array_is_list($input['allocation']),422);
        return $this->reply(fn()=>$s->revisePartialDelivery($companyId,$actor,$documentId,$input['snapshot'],
            $input['reference'],$input['date'],array_map(fn($q)=>(int)$q,$input['allocation'])));
    }
    public function action(Request $request,int $companyId,string $kind,int $documentId,SyntheticCommercialDocumentChain $s): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate(['action'=>['required','in:approve,release,simulate_acceptance'],
            'snapshot'=>['required_unless:action,simulate_acceptance','prohibited_if:action,simulate_acceptance','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        return $this->reply(function() use($companyId,$kind,$documentId,$actor,$input,$s) {
            if ($input['action']==='approve') {
                $s->approve($companyId,$actor,$kind,$documentId,$input['snapshot']);$status='approved';
            } elseif ($input['action']==='release') {
                $s->release($companyId,$actor,$kind,$documentId,$input['snapshot']);$status='synthetic_released';
            } else {
                abort_unless($kind==='quote',422);
                $s->simulateCustomerAcceptance($companyId,$actor,$documentId);$status='synthetic_accepted';
            }
            return ['companyId'=>$companyId,'kind'=>$kind,'documentId'=>$documentId,'status'=>$status,
                'syntheticOnly'=>true,'sent'=>false,'posted'=>false];
        });
    }

    private function purchaseActor(Request $request,int $company,bool $settlement=false): int
    {
        $actor=$this->actor($request,$company);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_warehouse_transfer_enabled',false) &&
            config('finai.synthetic_persistent_valuation_enabled',false) &&
            (!$settlement || config('finai.synthetic_open_item_settlement_enabled',false)),404);
        return $actor;
    }
    public function purchaseMatch(Request $request,int $companyId,int $orderId,int $invoiceId,
        \App\Application\Procurement\SyntheticPurchaseInvoiceMatch $s): JsonResponse
    {
        $actor=$this->purchaseActor($request,$companyId);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$s->match($companyId,$actor,$orderId,$invoiceId));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$s->match($companyId,$actor,$orderId,$invoiceId,'apply',$input['snapshot']));
    }
    public function purchasePayable(Request $request,int $companyId,int $orderId,int $invoiceId,
        \App\Application\Accounting\SyntheticOpenItemSettlement $s): JsonResponse
    {
        $actor=$this->purchaseActor($request,$companyId,true);
        if ($request->isMethod('GET')) {
            $input=$request->validate(['asOf'=>['required','date_format:Y-m-d']]);
            abort_unless(count($request->all())===1,422);
            return $this->reply(fn()=>$s->purchasePayable($companyId,$actor,$orderId,$invoiceId,$input['asOf']));
        }
        $input=$request->validate(['asOf'=>['required','date_format:Y-m-d'],
            'action'=>['required','in:prepare,register'],'snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===4,422);
        return $this->reply(fn()=>$s->purchasePayable($companyId,$actor,$orderId,$invoiceId,$input['asOf'],
            $input['action'],$input['snapshot']));
    }

    public function archiveEvidence(Request $request,int $companyId,string $kind,int $documentId,
        \App\Application\Documents\SyntheticDocumentVault $vault): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_document_vault_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$vault->previewCommercialArchive($companyId,$actor,$kind,$documentId));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$vault->archiveCommercial($companyId,$actor,$kind,$documentId,$input['snapshot']));
    }
    public function archiveEvidencePdf(Request $request,int $companyId,string $kind,int $documentId,
        \App\Application\Documents\SyntheticDocumentVault $vault): \Illuminate\Http\Response
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_document_vault_enabled',false),404);
        abort_unless(count($request->all())===0,422);
        try {$pdf=$vault->readCommercialArchive($companyId,$actor,$kind,$documentId);}
        catch (\DomainException|\InvalidArgumentException) {abort(409,'Testni arhiv ni potrjen.');}
        return response($pdf,200,['Content-Type'=>'application/pdf',
            'Content-Disposition'=>'attachment; filename="synthetic-archive-'.$kind.'-'.$documentId.'.pdf"',
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function adjustmentWorkflow(Request $request,int $companyId,int $documentId,
        \App\Application\Documents\SyntheticCommercialAdjustmentPlans $plans): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$plans->journalWorkflow($companyId,$actor,$documentId));
        }
        $input=$request->validate(['action'=>['required','in:prepare,approve'],
            'snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===3,422);
        return $this->reply(fn()=>$plans->journalWorkflow($companyId,$actor,$documentId,$input['action'],$input['snapshot']));
    }

    public function correctionCompensation(Request $request,int $companyId,int $documentId,int $itemId,string $date,
        \App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$settlement->compensateCorrection($companyId,$actor,$itemId,$documentId,$date));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$settlement->compensateCorrection($companyId,$actor,$itemId,$documentId,$date,'apply',$input['snapshot']));
    }

    public function correctionReceivable(Request $request,int $companyId,int $documentId,int $itemId,
        \App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$settlement->applyReceivableCorrection($companyId,$actor,$itemId,$documentId));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$settlement->applyReceivableCorrection($companyId,$actor,$itemId,$documentId,'apply',$input['snapshot']));
    }

    public function advanceClearingReversal(Request $request,int $companyId,int $documentId,int $itemId,string $date,
        \App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            config('finai.synthetic_bank_statement_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$settlement->advanceClearingReversal($companyId,$actor,$itemId,$documentId,$date));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$settlement->advanceClearingReversal($companyId,$actor,$itemId,$documentId,$date,'apply',$input['snapshot']));
    }

    public function advanceClearing(Request $request,int $companyId,int $documentId,int $itemId,
        \App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            config('finai.synthetic_bank_statement_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$settlement->advanceClearing($companyId,$actor,$itemId,$documentId));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$settlement->advanceClearing($companyId,$actor,$itemId,$documentId,'prepare',$input['snapshot']));
    }

    public function productionLedgerEvidence(Request $request,int $companyId,string $reference,
        \App\Application\Inventory\SyntheticWarehouseTransfer $inventory): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(DB::connection()->getDriverName()==='sqlite' && DB::connection()->getDatabaseName()===':memory:' &&
            config('finai.synthetic_warehouse_transfer_enabled',false) &&
            config('finai.synthetic_persistent_valuation_enabled',false),404);
        abort_unless(count($request->all())===0,422);
        return $this->reply(fn()=>$inventory->qaProductionLedgerEvidence($companyId,$actor,$reference));
    }

    public function commercialReturnEvidence(Request $request,int $companyId,int $documentId,int $itemId,
        \App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            config('finai.synthetic_warehouse_transfer_enabled',false) &&
            config('finai.synthetic_persistent_valuation_enabled',false),404);
        abort_unless(count($request->all())===0,422);
        return $this->reply(fn()=>$settlement->commercialReturnEvidence($companyId,$actor,$itemId,$documentId));
    }

    public function commercialTaxEvidence(Request $request,int $companyId,int $documentId,int $accountId,string $reference,
        int $itemId,string $month,\App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            config('finai.synthetic_bank_statement_enabled',false),404);
        abort_unless(count($request->all())===0,422);
        $start=$month.'-01';
        $end=(new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');
        return $this->reply(fn()=>$settlement->commercialTaxEvidence($companyId,$actor,$itemId,$documentId,$accountId,$reference,$start,$end));
    }

    public function advanceReceipt(Request $request,int $companyId,int $documentId,int $accountId,string $reference,
        \App\Application\Accounting\SyntheticOpenItemSettlement $settlement): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            config('finai.synthetic_bank_statement_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$settlement->advanceReceipt($companyId,$actor,$documentId,$accountId,$reference));
        }
        $input=$request->validate(['snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===2,422);
        return $this->reply(fn()=>$settlement->advanceReceipt($companyId,$actor,$documentId,$accountId,$reference,'apply',$input['snapshot']));
    }

    public function stockReturn(Request $request,int $companyId,int $documentId,
        \App\Application\Inventory\SyntheticWarehouseTransfer $stock): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            config('finai.synthetic_warehouse_transfer_enabled',false) &&
            config('finai.synthetic_persistent_valuation_enabled',false),404);
        if ($request->isMethod('GET')) {
            abort_unless(count($request->all())===0,422);
            return $this->reply(fn()=>$stock->qaReturnReceipt($companyId,$actor,$documentId));
        }
        $input=$request->validate(['action'=>['required','in:approve,apply'],
            'snapshot'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'confirmed'=>['required','accepted']]);
        abort_unless(count($request->all())===3,422);
        return $this->reply(fn()=>$stock->qaReturnReceipt($companyId,$actor,$documentId,$input['action'],$input['snapshot']));
    }
}
