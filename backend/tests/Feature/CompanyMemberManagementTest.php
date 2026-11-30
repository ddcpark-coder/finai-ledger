<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CompanyMemberManagementTest extends TestCase
{
    public function test_owner_can_update_only_nonprivileged_members_and_audit_changes(): void
    {
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $a = Company::create(['name'=>'Synthetic A','active'=>true]);
        $b = Company::create(['name'=>'Synthetic B','active'=>true]);
        $roles = [];
        foreach (['owner','admin','accountant','operator','viewer'] as $role) {
            $roles[$role] = DB::table('roles')->insertGetId(['key'=>$role,'name'=>$role]);
        }
        $permission = DB::table('permissions')->insertGetId(['key'=>'users.manage','name'=>'Manage users']);
        foreach (['owner','admin'] as $role) {
            DB::table('permission_role')->insert(['role_id'=>$roles[$role],'permission_id'=>$permission]);
        }
        $makeUser = function (string $email): User {
            $user = User::create(['name'=>'Synthetic','email'=>$email,'password'=>'synthetic-password','active'=>true]);
            $user->forceFill(['email_verified_at'=>now(),'two_factor_confirmed_at'=>now()])->save();
            return $user;
        };
        $actor = $makeUser('owner@example.test');
        $member = $makeUser('member@example.test');
        $admin = $makeUser('admin@example.test');
        $foreign = $makeUser('foreign@example.test');
        $actor->companies()->attach($a->id,['role_id'=>$roles['owner'],'status'=>'active']);
        $member->companies()->attach($a->id,['role_id'=>$roles['viewer'],'status'=>'active']);
        $admin->companies()->attach($a->id,['role_id'=>$roles['admin'],'status'=>'active']);
        $foreign->companies()->attach($b->id,['role_id'=>$roles['viewer'],'status'=>'active']);
        $base = "/api/companies/{$a->id}/admin/members";
        $payload = ['role'=>'operator','status'=>'suspended','expected_role'=>'viewer','expected_status'=>'active'];
        $this->patchJson("$base/{$member->id}",$payload)->assertUnauthorized();
        $this->actingAs($actor,'web')->withSession(['active_company_id'=>$a->id]);
        $this->patchJson("$base/{$actor->id}",$payload)->assertForbidden();
        $this->patchJson("$base/{$admin->id}",$payload)->assertForbidden();
        $this->patchJson("$base/{$foreign->id}",$payload)->assertNotFound();
        $this->patchJson("$base/{$member->id}",array_replace($payload,['role'=>'owner']))->assertUnprocessable();
        $this->withSession(['active_company_id'=>$b->id])->patchJson("$base/{$member->id}",$payload)->assertForbidden();
        $this->withSession(['active_company_id'=>$a->id])->patchJson("$base/{$member->id}",$payload)->assertOk()
            ->assertJsonPath('data.role','operator')->assertJsonPath('data.membership_status','suspended');
        $this->assertDatabaseHas('company_user',['company_id'=>$a->id,'user_id'=>$member->id,'role_id'=>$roles['operator'],'status'=>'suspended']);
        $this->patchJson("$base/{$member->id}",$payload)->assertConflict();
        $this->assertDatabaseHas('audit_logs',['company_id'=>$a->id,'actor_user_id'=>$actor->id,'event_type'=>'identity.membership_updated']);
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','identity.membership_updated')->count());
        DB::table('company_user')->where('company_id',$a->id)->where('user_id',$actor->id)->update(['role_id'=>$roles['admin']]);
        $this->patchJson("$base/{$member->id}",$payload)->assertForbidden();
    }
}
