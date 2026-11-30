<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ActiveCompanyTest extends TestCase
{
    public function test_session_selection_permissions_audit_and_revocation(): void
    {
        $user = User::create(['name'=>'Synthetic','email'=>'next46@example.test','password'=>'synthetic-test-password','active'=>true]);
        $user->forceFill(['email_verified_at'=>now()])->save();
        $a = Company::create(['name'=>'Synthetic A','active'=>true]);
        $b = Company::create(['name'=>'Synthetic B','active'=>true]);
        $foreign = Company::create(['name'=>'Synthetic Foreign','active'=>true]);
        $role = DB::table('roles')->insertGetId(['key'=>'viewer','name'=>'Viewer']);
        $permission = DB::table('permissions')->insertGetId(['key'=>'ledger.read','name'=>'Read ledger']);
        DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$permission]);
        foreach ([$a,$b] as $company) {
            $user->companies()->attach($company->id,['role_id'=>$role,'status'=>'active']);
        }
        $url = '/api/me/active-company';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($user,'web')->withSession([]);
        config(['sanctum.stateful' => ['localhost']]);
        $this->withHeader('Origin', 'http://localhost');
        $this->getJson($url)->assertOk()->assertJsonPath('data',null);
        $this->putJson($url,['company_id'=>$a->id])->assertOk()->assertJsonPath('data.permissions',['ledger.read'])->assertSessionHas('active_company_id',$a->id);
        $this->putJson($url,['company_id'=>$a->id])->assertOk();
        $this->assertDatabaseCount('audit_logs',1);
        $this->putJson($url,['company_id'=>$foreign->id])->assertForbidden();
        $this->putJson($url,['company_id'=>0])->assertUnprocessable();
        $this->putJson($url,['company_id'=>$b->id])->assertOk()->assertJsonPath('data.id',$b->id);
        $this->assertDatabaseCount('audit_logs',2);
        DB::table('company_user')->where('user_id',$user->id)->where('company_id',$b->id)->update(['status'=>'suspended']);
        $this->getJson($url)->assertOk()->assertJsonPath('data',null)->assertSessionMissing('active_company_id');
        $this->putJson($url,['company_id'=>$b->id])->assertForbidden();
        $a->update(['active'=>false]);
        $this->putJson($url,['company_id'=>$a->id])->assertForbidden();
    }
}
