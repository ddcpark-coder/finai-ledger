<?php

namespace Tests\Feature;

use App\Domain\Documents\DocumentApprovalPolicy;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CompanyDocumentApprovalPolicyTest extends TestCase
{
    public function test_defaults_overrides_and_unknown_types(): void
    {
        $this->assertFalse(DocumentApprovalPolicy::requiresApproval('issued_invoice','direct',[]));
        $this->assertTrue(DocumentApprovalPolicy::requiresApproval('purchase_order','direct',['purchase_order'=>'approval_required']));
        $this->assertFalse(DocumentApprovalPolicy::requiresApproval('quote','approval_required',['quote'=>'direct']));
        $this->assertTrue(DocumentApprovalPolicy::requiresApproval('unknown_future_type','direct',[]));
        $this->expectException(\DomainException::class);
        DocumentApprovalPolicy::normalize('direct',['unknown_future_type'=>'direct']);
    }

    public function test_admin_settings_are_versioned_and_isolated(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_12_01_000027_create_company_document_approval_policies.php','--force'=>true])->run();
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $a=Company::create(['name'=>'Synthetic A','active'=>true]);
        $b=Company::create(['name'=>'Synthetic B','active'=>true]);
        $owner=DB::table('roles')->insertGetId(['key'=>'owner','name'=>'Owner']);
        $viewer=DB::table('roles')->insertGetId(['key'=>'viewer','name'=>'Viewer']);
        $permission=DB::table('permissions')->insertGetId(['key'=>'settings.manage','name'=>'Manage settings']);
        DB::table('permission_role')->insert(['role_id'=>$owner,'permission_id'=>$permission]);
        $actor=User::create(['name'=>'Synthetic','email'=>'approval-settings@example.test','password'=>'synthetic-password','active'=>true]);
        $actor->forceFill(['email_verified_at'=>now(),'two_factor_confirmed_at'=>now()])->save();
        foreach ([$a,$b] as $company) $actor->companies()->attach($company->id,['role_id'=>$owner,'status'=>'active']);
        $url="/api/companies/{$a->id}/settings/document-approvals";
        $payload=['defaultMode'=>'direct','overrides'=>['purchase_order'=>'approval_required'],'expectedVersion'=>0];
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($actor,'web')->withSession(['active_company_id'=>$b->id]);
        $this->getJson($url)->assertForbidden();
        $this->putJson($url,$payload)->assertForbidden();
        $this->withSession(['active_company_id'=>$a->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.defaultMode','approval_required')->assertJsonPath('data.version',0);
        $this->putJson($url,array_replace($payload,['overrides'=>['unknown'=>'direct']]))->assertUnprocessable();
        $this->putJson($url,$payload)->assertOk()->assertJsonPath('data.version',1)
            ->assertJsonPath('data.overrides.purchase_order','approval_required');
        $this->putJson($url,$payload)->assertConflict();
        $this->putJson($url,array_replace($payload,['expectedVersion'=>1]))->assertOk()->assertJsonPath('data.version',1);
        $this->assertDatabaseCount('company_document_approval_policies',1);
        $this->assertDatabaseCount('audit_logs',1);
        $this->assertDatabaseHas('audit_logs',['company_id'=>$a->id,'actor_user_id'=>$actor->id,'event_type'=>'settings.document_approval_policy_changed']);
        $this->withSession(['active_company_id'=>$b->id])->getJson("/api/companies/{$b->id}/settings/document-approvals")
            ->assertOk()->assertJsonPath('data.defaultMode','approval_required')->assertJsonPath('data.version',0);
        $this->withSession(['active_company_id'=>$a->id]);
        DB::table('company_user')->where('company_id',$a->id)->where('user_id',$actor->id)->update(['role_id'=>$viewer]);
        $this->getJson($url)->assertForbidden();
        $this->putJson($url,array_replace($payload,['expectedVersion'=>1]))->assertForbidden();
        $previous=app()->environment();
        app()->instance('env','production');
        try { $this->getJson($url)->assertNotFound(); }
        finally { app()->instance('env',$previous); }
    }
}
