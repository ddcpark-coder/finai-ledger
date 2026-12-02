<?php

namespace App\Http\Controllers\Api;

use App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class SyntheticIssuedInvoiceController
{
    private function actor(Request $request,int $companyId): int
    {
        abort_unless(app()->environment('local','testing') &&
            config('finai.synthetic_issued_invoice_policy_enabled',false),404);
        Gate::authorize('company.access',$companyId);
        abort_unless($request->hasSession() &&
            (int)$request->session()->get('active_company_id')===$companyId,403);
        return (int)$request->user()->id;
    }

    private function reply(callable $fn): JsonResponse
    {
        try {$data=$fn();}
        catch (\DomainException|\InvalidArgumentException) {abort(409,'Sintetično dejanje ni bilo izvedeno. Osveži pregled.');}
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }

    private function permission(Request $request): string
    {
        $input=$request->validate(['view'=>['required','in:write,approve']]);
        return $input['view']==='write'?'invoices.write':'invoices.approve';
    }

    public function index(Request $request,int $companyId,SyntheticPolicyInvoiceIssue $service): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $permission=$this->permission($request);
        return $this->reply(fn()=>$service->workspace($companyId,$actor,$permission));
    }

    public function show(Request $request,int $companyId,int $invoiceId,SyntheticPolicyInvoiceIssue $service): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $permission=$this->permission($request);
        return $this->reply(fn()=>$service->draftDetail($companyId,$invoiceId,$actor,$permission));
    }

    private function draftInput(Request $request,bool $create): array
    {
        return $request->validate([
            'partnerId'=>['required','integer','min:1','max:9007199254740991'],
            'reference'=>$create?['required','string','regex:/^SYN-OUT-[0-9]{1,12}$/D']:['prohibited'],
            'snapshot'=>$create?['prohibited']:['required','string','regex:/^[a-f0-9]{64}$/D'],
            'issueDate'=>['required','date_format:Y-m-d'],
            'dueDate'=>['required','date_format:Y-m-d'],
            'items'=>['required','array','min:1','max:100'],
            'items.*'=>['required','array:quantity,unitCents,taxPermille'],
            'items.*.quantity'=>['required','integer','min:1','max:10000'],
            'items.*.unitCents'=>['required','integer','min:1','max:100000000'],
            'items.*.taxPermille'=>['required','integer','in:0,95,220'],
        ]);
    }

    private function items(array $input): array
    {
        abort_unless(array_is_list($input['items']),422);
        return array_map(fn($i)=>['quantity'=>(int)$i['quantity'],'unitCents'=>(int)$i['unitCents'],
            'taxPermille'=>(int)$i['taxPermille']],$input['items']);
    }

    public function store(Request $request,int $companyId,SyntheticPolicyInvoiceIssue $service): JsonResponse
    {
        $actor=$this->actor($request,$companyId);$input=$this->draftInput($request,true);
        return $this->reply(fn()=>$service->createDraft($companyId,$actor,(int)$input['partnerId'],
            $input['reference'],$input['issueDate'],$input['dueDate'],$this->items($input))+['companyId'=>$companyId]);
    }

    public function fromDelivery(Request $request,int $companyId,SyntheticPolicyInvoiceIssue $service): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        abort_unless(config('finai.synthetic_commercial_chain_enabled',false),404);
        $input=$request->validate([
            'deliveryId'=>['required','integer','min:1','max:9007199254740991'],
            'reference'=>['required','string','regex:/^SYN-OUT-[0-9]{1,12}$/D'],
            'issueDate'=>['required','date_format:Y-m-d'],
            'dueDate'=>['required','date_format:Y-m-d'],
            'confirmed'=>['required','accepted'],
            'items'=>['prohibited'],'partnerId'=>['prohibited'],'totals'=>['prohibited'],
        ]);
        return $this->reply(fn()=>$service->createFromDelivery($companyId,$actor,(int)$input['deliveryId'],
            $input['reference'],$input['issueDate'],$input['dueDate'])+['companyId'=>$companyId]);
    }

    public function update(Request $request,int $companyId,int $invoiceId,SyntheticPolicyInvoiceIssue $service): JsonResponse
    {
        $actor=$this->actor($request,$companyId);$input=$this->draftInput($request,false);
        return $this->reply(fn()=>$service->editDraft($companyId,$invoiceId,$actor,$input['snapshot'],(int)$input['partnerId'],
            $input['issueDate'],$input['dueDate'],$this->items($input))+['companyId'=>$companyId]);
    }

    public function action(Request $request,int $companyId,int $invoiceId,SyntheticPolicyInvoiceIssue $service): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate(['action'=>['required','in:approve,issue,simulate_delivery'],
            'snapshot'=>['required_unless:action,simulate_delivery','prohibited_if:action,simulate_delivery','string','regex:/^[a-f0-9]{64}$/D'],
            'confirmed'=>['required','accepted']]);
        return $this->reply(function() use($input,$service,$companyId,$invoiceId,$actor): array {
            if ($input['action']==='approve') {
                $service->approve($companyId,$invoiceId,$actor,$input['snapshot']);
                $result=['invoiceId'=>$invoiceId,'syntheticOnly'=>true,'status'=>'approved','sent'=>false,'posted'=>false];
            } elseif ($input['action']==='issue') {
                $result=$service->issue($companyId,$invoiceId,$actor,$input['snapshot']);
            } else {
                $result=$service->simulateDelivery($companyId,$invoiceId,$actor);
            }
            return $result+['companyId'=>$companyId];
        });
    }
}
