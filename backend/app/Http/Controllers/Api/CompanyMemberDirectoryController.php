<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CompanyMemberDirectoryController
{
    public function index(Request $request, int $companyId): JsonResponse
    {
        Gate::authorize('company.access', $companyId);
        $actor = $request->user();
        abort_unless($request->hasSession() && (int) $request->session()->get('active_company_id') === $companyId, 403);
        abort_unless($actor->two_factor_confirmed_at, 403);

        $authorized = DB::table('company_user as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->join('permission_role as pr', 'pr.role_id', '=', 'r.id')
            ->join('permissions as p', 'p.id', '=', 'pr.permission_id')
            ->where('m.company_id', $companyId)
            ->where('m.user_id', $actor->id)
            ->where('m.status', 'active')
            ->whereIn('r.key', ['owner', 'admin'])
            ->where('p.key', 'users.manage')
            ->exists();
        abort_unless($authorized, 403);

        $members = DB::table('company_user as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.company_id', $companyId)
            ->orderBy('u.id')
            ->paginate(50, ['u.id', 'u.name', 'u.email', 'u.active as account_active',
                'm.status as membership_status', 'r.key as role']);
        return response()->json([
            'data' => $members->items(),
            'page' => $members->currentPage(),
            'last_page' => $members->lastPage(),
            'total' => $members->total(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
