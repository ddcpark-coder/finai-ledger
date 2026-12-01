<?php

namespace App\Http\Controllers\Api;

use App\Domain\Documents\DocumentApprovalPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CompanyDocumentApprovalPolicyController
{
    private function actor(Request $request,int $companyId): int
    {
        // No production activation or migration implicit in source publication.
        abort_unless(app()->environment('local','testing'),404);
        Gate::authorize('company.access',$companyId);
        $actor=$request->user();
        abort_unless($request->hasSession() &&
            (int)$request->session()->get('active_company_id') === $companyId &&
            $actor->two_factor_confirmed_at,403);
        $allowed=DB::table('company_user as m')
            ->join('roles as r','r.id','=','m.role_id')
            ->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')
            ->where('m.company_id',$companyId)->where('m.user_id',$actor->id)
            ->where('m.status','active')->whereIn('r.key',['owner','admin'])
            ->where('p.key','settings.manage')->exists();
        abort_unless($allowed,403);
        return (int)$actor->id;
    }

    private function read(int $companyId): array
    {
        $policy=DocumentApprovalPolicy::forCompany($companyId);
        return ['companyId'=>$companyId,'version'=>$policy['version'],
            'defaultMode'=>$policy['defaultMode'],'overrides'=>(object)$policy['overrides'],
            'documentTypes'=>DocumentApprovalPolicy::TYPES];
    }

    public function show(Request $request,int $companyId): JsonResponse
    {
        $this->actor($request,$companyId);
        return response()->json(['data'=>$this->read($companyId)])->header('Cache-Control','private, no-store');
    }

    public function update(Request $request,int $companyId): JsonResponse
    {
        $actor=$this->actor($request,$companyId);
        $input=$request->validate([
            'defaultMode'=>['required','in:direct,approval_required'],
            'overrides'=>['present','array','max:'.count(DocumentApprovalPolicy::TYPES)],
            'overrides.*'=>['required','in:direct,approval_required'],
            'expectedVersion'=>['required','integer','min:0','max:2147483646'],
        ]);
        try { $policy=DocumentApprovalPolicy::normalize($input['defaultMode'],$input['overrides']); }
        catch (\DomainException) { abort(422,'Neveljavna politika dokumentov.'); }
        $data=DB::transaction(function () use ($request,$companyId,$actor,$input,$policy): array {
            abort_unless(DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first(),403);
            $this->actor($request,$companyId);
            $before=$this->read($companyId);
            abort_unless($before['version']===(int)$input['expectedVersion'],409);
            if ($before['defaultMode']===$policy['defaultMode'] && (array)$before['overrides']===$policy['overrides'])
                return $before;
            $values=['default_mode'=>$policy['defaultMode'],
                'overrides'=>json_encode((object)$policy['overrides'],JSON_THROW_ON_ERROR),
                'version'=>$before['version']+1,'updated_at'=>now()];
            if ($before['version']===0) {
                DB::table('company_document_approval_policies')->insert($values+['company_id'=>$companyId,'created_at'=>now()]);
            } else {
                $changed=DB::table('company_document_approval_policies')->where('company_id',$companyId)
                    ->where('version',$before['version'])->update($values);
                abort_unless($changed===1,409);
            }
            $after=$this->read($companyId);
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$actor,'event_type'=>'settings.document_approval_policy_changed',
                'entity_type'=>'company','entity_id'=>(string)$companyId,
                'metadata'=>json_encode(['before'=>$before,'after'=>$after],JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
            return $after;
        },1);
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }
}
