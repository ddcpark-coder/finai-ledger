<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CompanyMemberManagementController
{
    public function update(Request $request, int $companyId, int $memberId): JsonResponse
    {
        // Pilot only. Real membership management requires a separate release decision.
        abort_unless(app()->environment(['local', 'testing']), 404);
        Gate::authorize('company.access', $companyId);
        $actor = $request->user();
        abort_unless($request->hasSession() && (int) $request->session()->get('active_company_id') === $companyId, 403);
        abort_unless($actor->two_factor_confirmed_at && (int) $actor->id !== $memberId, 403);
        $input = $request->validate([
            'role' => ['required', Rule::in(['accountant','operator','viewer'])],
            'status' => ['required', Rule::in(['active','suspended'])],
            'expected_role' => ['required', Rule::in(['accountant','operator','viewer'])],
            'expected_status' => ['required', Rule::in(['active','suspended'])],
        ]);

        $data = DB::transaction(function () use ($companyId, $memberId, $actor, $input) {
            // Serialize membership updates within this company.
            abort_unless(DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first(),403);
            $owner = DB::table('company_user')->where('company_id',$companyId)
                ->where('user_id',$actor->id)->where('status','active')->lockForUpdate()->first();
            abort_unless($owner && DB::table('roles')->where('id',$owner->role_id)->where('key','owner')->exists(),403);
            abort_unless(DB::table('permission_role as pr')->join('permissions as p','p.id','=','pr.permission_id')
                ->where('pr.role_id',$owner->role_id)->where('p.key','users.manage')->exists(),403);
            $target = DB::table('company_user')->where('company_id',$companyId)
                ->where('user_id',$memberId)->lockForUpdate()->first();
            abort_unless($target,404);
            $oldRole = DB::table('roles')->where('id',$target->role_id)->value('key');
            abort_unless(in_array($oldRole,['accountant','operator','viewer'],true),403);
            abort_unless($oldRole === $input['expected_role'] && $target->status === $input['expected_status'],409);
            $roleId = DB::table('roles')->where('key',$input['role'])->value('id');
            abort_unless($roleId,422);
            $result = ['id'=>$memberId,'role'=>$input['role'],'membership_status'=>$input['status']];
            if ($oldRole === $input['role'] && $target->status === $input['status']) {
                return $result;
            }
            DB::table('company_user')->where('id',$target->id)->update([
                'role_id'=>$roleId,'status'=>$input['status'],'updated_at'=>now(),
            ]);
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$actor->id,
                'event_type'=>'identity.membership_updated','entity_type'=>'company_user',
                'entity_id'=>(string)$target->id,'created_at'=>now(),
                'metadata'=>json_encode(['before'=>['role'=>$oldRole,'status'=>$target->status],
                    'after'=>['role'=>$input['role'],'status'=>$input['status']]], JSON_THROW_ON_ERROR),
            ]);
            return $result;
        });
        return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');
    }
}
