<?php

namespace Tests\Feature;

use App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SyntheticPolicyInvoiceIssueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('partners',function(Blueprint $t):void {
            $t->id(); $t->unsignedBigInteger('company_id');
        });
        foreach ([
            '2026_11_01_000002_create_accounting_core_tables.php',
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
        $partner=DB::table('partners')->insertGetId(['company_id'=>$company->id]);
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
}
