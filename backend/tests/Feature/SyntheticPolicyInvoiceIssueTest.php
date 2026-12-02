<?php

namespace Tests\Feature;

use App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticPolicyInvoiceIssueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            '2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php',
            '2026_11_02_000006_create_issued_invoice_tables.php',
            '2026_12_01_000027_create_company_document_approval_policies.php',
        ] as $migration) {
            $this->artisan('migrate',['--path'=>'database/migrations/'.$migration,'--force'=>true])->run();
        }
        config(['finai.synthetic_issued_invoice_policy_enabled'=>true]);
    }

    private function actor(Company $company,string $name,array $permissions): User
    {
        $user=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-test-password','active'=>true]);
        $user->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-'.$name,'name'=>'Synthetic']);
        foreach ($permissions as $permission) {
            $id=DB::table('permissions')->where('key',$permission)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$permission,'name'=>$permission]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
        }
        $user->companies()->attach($company->id,['role_id'=>$role,'status'=>'active']);
        return $user;
    }

    private function fixture(Company $company,User $actor): int
    {
        $partner=DB::table('partners')->insertGetId(['company_id'=>$company->id,'name'=>'Synthetic issued invoice partner']);
        DB::table('invoice_sequences')->insert([
            'company_id'=>$company->id,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4,
        ]);
        $id=DB::table('issued_invoices')->insertGetId([
            'company_id'=>$company->id,'partner_id'=>$partner,'created_by'=>$actor->id,'external_ref'=>'SYN-OUT-1',
            'issue_date'=>'2026-11-10','due_date'=>'2026-11-30','currency'=>'EUR','status'=>'draft',
            'net_amount'=>'550.00','tax_amount'=>'121.00','gross_amount'=>'671.00',
        ]);
        DB::table('issued_invoice_lines')->insert([
            'issued_invoice_id'=>$id,'line_no'=>1,'description'=>'Synthetic invoice line','quantity'=>'1.0000',
            'unit_price'=>'550.0000','net_amount'=>'550.00','tax_amount'=>'121.00','gross_amount'=>'671.00',
        ]);
        return $id;
    }

    private function policy(Company $company,string $default,array $overrides=[]): void
    {
        DB::table('company_document_approval_policies')->insert([
            'company_id'=>$company->id,'default_mode'=>$default,'overrides'=>json_encode((object)$overrides),
            'version'=>1,
        ]);
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Unsafe invoice action must be denied.');}
        catch (\DomainException) {$this->assertTrue(true);}
    }

    public function test_direct_mode_writer_issues_without_approver_and_never_sends(): void
    {
        $company=Company::create(['name'=>'Synthetic A','active'=>true]);
        $foreign=Company::create(['name'=>'Synthetic B','active'=>true]);
        $writer=$this->actor($company,'writer',['invoices.write']);
        $outsider=$this->actor($foreign,'foreign',['invoices.write']);
        $id=$this->fixture($company,$writer);
        $this->policy($company,'approval_required',['issued_invoice'=>'direct']);
        $service=app(SyntheticPolicyInvoiceIssue::class);
        $preview=$service->preview($company->id,$id,$writer->id);
        $this->assertFalse($preview['requiresApproval']);
        $this->denied(fn()=>$service->issue($company->id,$id,$outsider->id,$preview['snapshot']));
        $this->denied(fn()=>$service->approve($company->id,$id,$writer->id,$preview['snapshot']));
        $result=$service->issue($company->id,$id,$writer->id,$preview['snapshot']);
        $this->assertSame('SYN-OUT-0001',$result['number']);
        $this->assertFalse($result['sent']);
        $this->assertFalse($result['posted']);
        $this->assertDatabaseHas('issued_invoices',['id'=>$id,'status'=>'issued','issued_by'=>$writer->id,'sent_at'=>null,'journal_id'=>null]);
        $this->assertDatabaseCount('invoice_deliveries',0);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$preview['snapshot']));
        $this->assertDatabaseHas('invoice_sequences',['company_id'=>$company->id,'next_number'=>2]);
        $this->assertDatabaseCount('audit_logs',2);
    }

    public function test_override_requires_current_approval_and_invalidates_changed_draft(): void
    {
        $company=Company::create(['name'=>'Synthetic A','active'=>true]);
        $writer=$this->actor($company,'writer',['invoices.write']);
        $approver=$this->actor($company,'approver',['invoices.approve']);
        $id=$this->fixture($company,$writer);
        $this->policy($company,'direct',['issued_invoice'=>'approval_required']);
        $service=app(SyntheticPolicyInvoiceIssue::class);
        $before=$service->preview($company->id,$id,$writer->id);
        $this->assertTrue($before['requiresApproval']);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$before['snapshot']));
        $service->approve($company->id,$id,$approver->id,$before['snapshot']);
        DB::table('issued_invoices')->where('id',$id)->update(['due_date'=>'2026-12-01']);
        $after=$service->preview($company->id,$id,$writer->id);
        $this->assertNotSame($before['snapshot'],$after['snapshot']);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$before['snapshot']));
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$after['snapshot']));
        $service->approve($company->id,$id,$approver->id,$after['snapshot']);
        $service->approve($company->id,$id,$approver->id,$after['snapshot']);
        $this->assertSame(2,DB::table('audit_logs')->where('event_type','synthetic_issued_invoice.approved')->count());
        DB::table('company_document_approval_policies')->where('company_id',$company->id)->update(['version'=>2]);
        $latest=$service->preview($company->id,$id,$writer->id);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$latest['snapshot']));
        $service->approve($company->id,$id,$approver->id,$latest['snapshot']);
        config(['finai.synthetic_issued_invoice_policy_enabled'=>false]);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$latest['snapshot']));
        config(['finai.synthetic_issued_invoice_policy_enabled'=>true]);
        $previous=app()->environment();
        app()->instance('env','production');
        try {$this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$latest['snapshot']));}
        finally {app()->instance('env',$previous);}
        $this->assertDatabaseHas('issued_invoices',['id'=>$id,'status'=>'draft','number'=>null]);
        $service->issue($company->id,$id,$writer->id,$latest['snapshot']);
        $this->assertDatabaseHas('issued_invoices',['id'=>$id,'status'=>'issued','sent_at'=>null]);
    }

    public function test_invalid_sequence_never_issues_or_changes_audit(): void
    {
        $company=Company::create(['name'=>'Synthetic sequence guard','active'=>true]);
        $writer=$this->actor($company,'sequence-writer',['invoices.write']);
        $id=$this->fixture($company,$writer);
        $this->policy($company,'direct');
        $service=app(SyntheticPolicyInvoiceIssue::class);
        $preview=$service->preview($company->id,$id,$writer->id);
        foreach ([
            ['next_number'=>0,'padding'=>4],
            ['next_number'=>1000000000000,'padding'=>4],
            ['next_number'=>1,'padding'=>0],
            ['next_number'=>1,'padding'=>13],
        ] as $values) {
            DB::table('invoice_sequences')->where('company_id',$company->id)->update($values);
            $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$preview['snapshot']));
            $this->assertDatabaseHas('issued_invoices',['id'=>$id,'status'=>'draft','number'=>null]);
            $this->assertDatabaseHas('invoice_sequences',$values+['company_id'=>$company->id]);
            $this->assertDatabaseCount('audit_logs',0);
        }
        DB::table('invoice_sequences')->where('company_id',$company->id)->update(['next_number'=>1,'padding'=>4]);
        $this->assertSame('SYN-OUT-0001',$service->issue($company->id,$id,$writer->id,$preview['snapshot'])['number']);
    }

    public function test_create_edit_issue_simulate_and_replay_direct_mode(): void
    {
        $company=Company::create(['name'=>'Synthetic lifecycle','active'=>true]);
        $foreign=Company::create(['name'=>'Synthetic foreign','active'=>true]);
        $writer=$this->actor($company,'life-writer',['invoices.write']);
        $outsider=$this->actor($foreign,'life-outsider',['invoices.write']);
        $partner=DB::table('partners')->insertGetId(['company_id'=>$company->id,'name'=>'Synthetic issued invoice partner']);
        $other=DB::table('partners')->insertGetId(['company_id'=>$foreign->id,'name'=>'Synthetic issued invoice partner']);
        $unmarked=DB::table('partners')->insertGetId(['company_id'=>$company->id,'name'=>'Other test partner']);
        DB::table('invoice_sequences')->insert(['company_id'=>$company->id,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $this->policy($company,'direct');
        $service=app(SyntheticPolicyInvoiceIssue::class);
        $items=[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        foreach ([$other,$unmarked] as $badPartner)
            $this->denied(fn()=>$service->createDraft($company->id,$writer->id,$badPartner,'SYN-OUT-12','2026-11-10','2026-11-30',$items));
        $this->denied(fn()=>$service->createDraft($company->id,$writer->id,$partner,'SYN-OUT-12','2026-11-31','2026-12-01',$items));
        $this->denied(fn()=>$service->createDraft($company->id,$writer->id,$partner,'SYN-OUT-12','2026-11-10','2026-11-30',[['quantity'=>0,'unitCents'=>1,'taxPermille'=>220]]));
        $draft=$service->createDraft($company->id,$writer->id,$partner,'SYN-OUT-12','2026-11-10','2026-11-30',$items);
        $id=$draft['invoiceId'];
        $this->assertFalse($draft['requiresApproval']);
        $this->assertDatabaseHas('issued_invoices',['id'=>$id,'net_amount'=>550,'tax_amount'=>121,'gross_amount'=>671,'number'=>null]);
        $this->denied(fn()=>$service->createDraft($company->id,$writer->id,$partner,'SYN-OUT-12','2026-11-10','2026-11-30',$items));
        $this->denied(fn()=>$service->simulateDelivery($company->id,$id,$writer->id));
        $changed=$service->editDraft($company->id,$id,$writer->id,$draft['snapshot'],$partner,'2026-11-10','2026-12-01',$items);
        $reverted=$service->editDraft($company->id,$id,$writer->id,$changed['snapshot'],$partner,'2026-11-10','2026-11-30',$items);
        $this->assertNotSame($draft['snapshot'],$reverted['snapshot']);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$draft['snapshot']));
        $this->denied(fn()=>$service->editDraft($company->id,$id,$outsider->id,$reverted['snapshot'],$partner,'2026-11-10','2026-11-30',$items));
        $this->assertSame('SYN-OUT-0001',$service->issue($company->id,$id,$writer->id,$reverted['snapshot'])['number']);
        $this->denied(fn()=>$service->simulateDelivery($company->id,$id,$outsider->id));
        $this->denied(fn()=>$service->editDraft($company->id,$id,$writer->id,$reverted['snapshot'],$partner,'2026-11-10','2026-11-30',$items));
        $sent=$service->simulateDelivery($company->id,$id,$writer->id);
        $this->assertSame($sent,$service->simulateDelivery($company->id,$id,$writer->id));
        $this->assertFalse($sent['sent']);
        $this->assertFalse($sent['posted']);
        $this->assertDatabaseCount('invoice_deliveries',1);
        $this->assertDatabaseHas('invoice_deliveries',['id'=>$sent['deliveryId'],'channel'=>'synthetic','status'=>'simulated','recipient'=>null]);
        $this->assertDatabaseHas('issued_invoices',['id'=>$id,'status'=>'issued','sent_at'=>null,'journal_id'=>null]);
        $this->assertDatabaseCount('journals',0);
        DB::table('issued_invoices')->where('id',$id)->update(['due_date'=>'2026-12-10']);
        $this->denied(fn()=>$service->simulateDelivery($company->id,$id,$writer->id));
    }

    public function test_approval_only_actor_can_review_and_edit_invalidates_approval(): void
    {
        $company=Company::create(['name'=>'Synthetic approval','active'=>true]);
        $writer=$this->actor($company,'life-editor',['invoices.write']);
        $approver=$this->actor($company,'life-approver',['invoices.approve']);
        $id=$this->fixture($company,$writer);
        $partner=DB::table('issued_invoices')->where('id',$id)->value('partner_id');
        $this->policy($company,'approval_required');
        $service=app(SyntheticPolicyInvoiceIssue::class);
        $before=$service->approvalPreview($company->id,$id,$approver->id);
        $this->assertTrue($before['requiresApproval']);
        $this->denied(fn()=>$service->approvalPreview($company->id,$id,$writer->id));
        $service->approve($company->id,$id,$approver->id,$before['snapshot']);
        $after=$service->editDraft($company->id,$id,$writer->id,$before['snapshot'],(int)$partner,'2026-11-10','2026-11-30',
            [['quantity'=>1,'unitCents'=>55000,'taxPermille'=>220]]);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$after['snapshot']));
        $service->approve($company->id,$id,$approver->id,$after['snapshot']);
        $service->issue($company->id,$id,$writer->id,$after['snapshot']);
        DB::table('company_document_approval_policies')->where('company_id',$company->id)->update(['version'=>2]);
        $this->denied(fn()=>$service->simulateDelivery($company->id,$id,$writer->id));
        $this->assertDatabaseCount('invoice_deliveries',0);
    }

    private function switchPilotActor(User $user,int $companyId): void
    {
        // The feature client reuses one app instance across requests. Remove
        // the prior guard instance and session authentication hash before
        // representing a different browser login; never bypass middleware.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($user,'web')->withSession(['active_company_id'=>$companyId]);
    }

    public function test_session_pilot_routes_lifecycle_and_boundaries(): void
    {
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $company=Company::create(['name'=>'Synthetic web A','active'=>true]);
        $foreign=Company::create(['name'=>'Synthetic web B','active'=>true]);
        $writer=$this->actor($company,'web-writer',['invoices.write']);
        $approver=$this->actor($company,'web-approver',['invoices.approve']);
        $this->policy($company,'approval_required');
        $partner=DB::table('partners')->insertGetId(['company_id'=>$company->id,'name'=>'Synthetic issued invoice partner']);
        $other=DB::table('partners')->insertGetId(['company_id'=>$foreign->id,'name'=>'Synthetic issued invoice partner']);
        DB::table('invoice_sequences')->insert(['company_id'=>$company->id,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $url="/api/companies/{$company->id}/demo/issued-invoices";
        $payload=['partnerId'=>$partner,'reference'=>'SYN-OUT-91','issueDate'=>'2026-11-10','dueDate'=>'2026-11-30',
            'items'=>[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]]];
        $this->getJson($url.'?view=write')->assertUnauthorized();
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$foreign->id]);
        $this->postJson($url,$payload)->assertForbidden();
        $this->withSession(['active_company_id'=>$company->id]);
        $this->getJson($url.'?view=write')->assertOk()->assertJsonPath('data.partnerIds',[$partner]);
        $this->getJson($url.'?view=approve')->assertConflict();
        $this->postJson($url,array_replace($payload,['partnerId'=>$other]))->assertConflict();
        $this->postJson($url,array_replace($payload,['items'=>[['quantity'=>1,'unitCents'=>100,'taxPermille'=>220,'extra'=>'bad']]]))->assertUnprocessable();
        $draft=$this->postJson($url,$payload)->assertOk()->assertJsonPath('data.syntheticOnly',true)->json('data');
        $id=$draft['invoiceId'];$one=$url.'/'.$id;
        $detail=$this->getJson($one.'?view=write')->assertOk()->assertJsonPath('data.gross','671.00')->assertJsonPath('data.approvalRecorded',false)->json('data');
        $action=['action'=>'issue','snapshot'=>$detail['snapshot'],'confirmed'=>true];
        $this->postJson($one.'/action',$action)->assertConflict();
        $this->postJson($one.'/action',array_replace($action,['confirmed'=>false]))->assertUnprocessable();
        $this->switchPilotActor($approver,(int)$company->id);
        $this->getJson($one.'?view=approve')->assertOk()->assertJsonPath('data.snapshot',$detail['snapshot']);
        $this->postJson($url,$payload)->assertConflict();
        $this->postJson($one.'/action',array_replace($action,['action'=>'approve']))->assertOk()->assertJsonPath('data.status','approved');
        $this->switchPilotActor($writer,(int)$company->id);
        $this->getJson($one.'?view=write')->assertOk()->assertJsonPath('data.approvalRecorded',true);
        $edit=$payload;unset($edit['reference']);$edit['snapshot']=$detail['snapshot'];$edit['dueDate']='2026-12-01';
        $after=$this->putJson($one,$edit)->assertOk()->json('data');
        $this->postJson($one.'/action',array_replace($action,['snapshot'=>$after['snapshot']]))->assertConflict();
        $this->switchPilotActor($approver,(int)$company->id);
        $this->postJson($one.'/action',['action'=>'approve','snapshot'=>$after['snapshot'],'confirmed'=>true])->assertOk();
        $this->switchPilotActor($writer,(int)$company->id);
        $this->postJson($one.'/action',array_replace($action,['snapshot'=>$after['snapshot']]))->assertOk()->assertJsonPath('data.number','SYN-OUT-0001');
        $this->postJson($one.'/action',['action'=>'simulate_delivery','confirmed'=>true])->assertOk()->assertJsonPath('data.sent',false);
        $this->postJson($one.'/action',['action'=>'simulate_delivery','confirmed'=>true])->assertOk();
        $this->assertDatabaseCount('invoice_deliveries',1);
        $this->assertDatabaseCount('journals',0);
        config(['finai.synthetic_issued_invoice_policy_enabled'=>false]);
        $this->getJson($url.'?view=write')->assertNotFound();
        config(['finai.synthetic_issued_invoice_policy_enabled'=>true]);
        $previous=app()->environment();app()->instance('env','production');
        try {
            $this->getJson($url.'?view=write')->assertNotFound();
            // The real production environment also enforces CSRF on writes.
            $csrf=\Illuminate\Support\Str::random(40);
            $this->withSession(['_token'=>$csrf,'active_company_id'=>$company->id])
                ->withHeader('X-CSRF-TOKEN',$csrf)->postJson($url,$payload)->assertNotFound();
        } finally {app()->instance('env',$previous);}
    }
}
