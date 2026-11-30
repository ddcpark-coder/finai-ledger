<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CompanyMemberDirectoryTest extends TestCase
{
    public function test_directory_requires_active_company_privileged_role_and_mfa(): void
    {
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $a = Company::create(['name'=>'Synthetic A','active'=>true]);
        $b = Company::create(['name'=>'Synthetic B','active'=>true]);
        $admin = DB::table('roles')->insertGetId(['key'=>'admin','name'=>'Admin']);
        $viewer = DB::table('roles')->insertGetId(['key'=>'viewer','name'=>'Viewer']);
        $permission = DB::table('permissions')->insertGetId(['key'=>'users.manage','name'=>'Manage users']);
        DB::table('permission_role')->insert(['role_id'=>$admin,'permission_id'=>$permission]);
        $makeUser = function (string $email): User {
            $user = User::create(['name'=>'Synthetic','email'=>$email,'password'=>'synthetic-password','active'=>true]);
            $user->forceFill(['email_verified_at'=>now()])->save();
            return $user;
        };
        $actor = $makeUser('admin@example.test');
        $member = $makeUser('member@example.test');
        $foreign = $makeUser('foreign@example.test');
        $actor->companies()->attach($a->id,['role_id'=>$admin,'status'=>'active']);
        $member->companies()->attach($a->id,['role_id'=>$viewer,'status'=>'active']);
        $foreign->companies()->attach($b->id,['role_id'=>$admin,'status'=>'active']);
        $url = "/api/companies/{$a->id}/admin/members";
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($actor,'web')->withSession(['active_company_id'=>$a->id]);
        $this->getJson($url)->assertForbidden();
        $actor->forceFill(['two_factor_confirmed_at'=>now()])->save();
        $this->withSession(['active_company_id'=>$b->id])->getJson($url)->assertForbidden();
        $this->withSession(['active_company_id'=>$a->id])->getJson($url)->assertOk()
            ->assertJsonPath('total',2)->assertJsonMissing(['email'=>$foreign->email])
            ->assertJsonMissingPath('data.0.password')->assertJsonMissingPath('data.0.two_factor_secret');
        $this->getJson("/api/companies/{$b->id}/admin/members")->assertForbidden();
        DB::table('permission_role')->where('role_id',$admin)->delete();
        $this->getJson($url)->assertForbidden();
        // Keep the authenticated session stable: downgrade this actor's membership
        // and grant the viewer role the permission to isolate the role restriction.
        DB::table('permission_role')->insert(['role_id'=>$viewer,'permission_id'=>$permission]);
        DB::table('company_user')->where('company_id',$a->id)->where('user_id',$actor->id)
            ->update(['role_id'=>$viewer]);
        $this->getJson($url)->assertForbidden();
    }
}
