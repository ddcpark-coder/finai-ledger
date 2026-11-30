<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ActiveCompanyController
{
    private function membership(Request $request, int $companyId): ?object
    {
        return DB::table('company_user as m')
            ->join('companies as c', 'c.id', '=', 'm.company_id')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.user_id', $request->user()->getKey())
            ->where('m.company_id', $companyId)
            ->where('m.status', 'active')->where('c.active', true)
            ->first(['c.id', 'c.name', 'r.key as role', 'm.role_id']);
    }

    private function context(?object $member): JsonResponse
    {
        $data = $member === null ? null : [
            'id' => (int) $member->id,
            'name' => $member->name,
            'role' => $member->role,
            'permissions' => DB::table('permission_role as p')
                ->join('permissions as k', 'k.id', '=', 'p.permission_id')
                ->where('p.role_id', $member->role_id)
                ->orderBy('k.key')->pluck('k.key')->all(),
        ];

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request): JsonResponse
    {
        abort_unless($request->hasSession(), 403);
        $id = $request->session()->get('active_company_id');
        $member = $id ? $this->membership($request, (int) $id) : null;
        if ($member === null) {
            $request->session()->forget('active_company_id');
        }
        return $this->context($member);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($request->hasSession(), 403);
        $validated = $request->validate(['company_id' => ['required', 'integer', 'min:1']]);
        $member = $this->membership($request, (int) $validated['company_id']);
        abort_unless($member, 403);
        $previous = $request->session()->get('active_company_id');
        if ((int) $previous !== (int) $member->id) {
            DB::table('audit_logs')->insert([
                'company_id' => $member->id,
                'actor_user_id' => $request->user()->getKey(),
                'event_type' => 'identity.company_switched',
                'entity_type' => 'company',
                'entity_id' => (string) $member->id,
                'created_at' => now(),
            ]);
            $request->session()->put('active_company_id', (int) $member->id);
        }
        return $this->context($member);
    }
}
