<?php

namespace Tests\Feature;

use App\Application\Documents\SyntheticCommercialDocumentChain;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticCommercialDocumentChainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            '2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php',
            '2026_11_02_000004_create_incoming_invoice_tables.php',
            '2026_11_02_000006_create_issued_invoice_tables.php',
            '2026_11_03_000010_create_document_delivery_tables.php',
            '2026_11_03_000011_create_catalog_tables.php',
            '2026_11_03_000012_create_crm_tables.php',
            '2026_11_03_000013_create_quote_tables.php',
            '2026_11_03_000014_create_sales_order_tables.php',
            '2026_11_03_000015_create_procurement_tables.php',
            '2026_12_01_000027_create_company_document_approval_policies.php',
        ] as $migration) {
            $this->artisan('migrate',['--path'=>'database/migrations/'.$migration,'--force'=>true])->run();
        }
        config(['finai.synthetic_commercial_chain_enabled'=>true]);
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
    private function partner(Company $company): int
    {
        return DB::table('partners')->insertGetId(['company_id'=>$company->id,'name'=>'Synthetic issued invoice partner']);
    }
    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Unsafe commercial action must be denied.');}
        catch (\DomainException) {$this->assertTrue(true);}
    }
    public function test_direct_and_approval_chain_copies_values_without_financial_side_effects(): void
    {
        $company=Company::create(['name'=>'Synthetic chain A','active'=>true]);
        $other=Company::create(['name'=>'Synthetic chain B','active'=>true]);
        $writer=$this->actor($company,'chain-writer',['quotes.write','quotes.read','orders.write','orders.read','invoices.write']);
        $approver=$this->actor($company,'chain-approver',['orders.approve']);
        $outsider=$this->actor($other,'chain-outsider',['quotes.write','quotes.read','orders.write','orders.read','invoices.write']);
        $partner=$this->partner($company);$foreign=$this->partner($other);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['sales_order'=>'approval_required']),'version'=>1]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $items=[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $this->denied(fn()=>$s->createDraft($company->id,$writer->id,'quote',$foreign,'1','2026-11-10','2026-11-30',$items));
        $q=$s->createDraft($company->id,$writer->id,'quote',$partner,'1','2026-11-10','2026-11-30',$items);
        $qid=$q['documentId'];$this->assertFalse($q['requiresApproval']);
        $this->denied(fn()=>$s->deriveDraft($company->id,$writer->id,'sales_order',$qid,'2026-11-11'));
        $this->denied(fn()=>$s->release($company->id,$outsider->id,'quote',$qid,$q['snapshot']));
        $this->assertFalse($s->release($company->id,$writer->id,'quote',$qid,$q['snapshot'])['sent']);
        $this->denied(fn()=>$s->deriveDraft($company->id,$writer->id,'sales_order',$qid,'2026-11-11'));
        $s->simulateCustomerAcceptance($company->id,$writer->id,$qid);
        $this->denied(fn()=>$s->deriveDraft($company->id,$writer->id,'sales_order',$qid,'2026-12-01'));
        $o=$s->deriveDraft($company->id,$writer->id,'sales_order',$qid,'2026-11-11');
        $oid=$o['documentId'];$this->assertTrue($o['requiresApproval']);
        $this->denied(fn()=>$s->deriveDraft($company->id,$writer->id,'sales_order',$qid,'2026-11-11'));
        $this->denied(fn()=>$s->release($company->id,$writer->id,'sales_order',$oid,$o['snapshot']));
        $this->denied(fn()=>$s->approve($company->id,$writer->id,'sales_order',$oid,$o['snapshot']));
        $this->assertSame($o,$s->preview($company->id,$approver->id,'sales_order',$oid,true));
        $s->approve($company->id,$approver->id,'sales_order',$oid,$o['snapshot']);
        $s->approve($company->id,$approver->id,'sales_order',$oid,$o['snapshot']);
        $s->release($company->id,$writer->id,'sales_order',$oid,$o['snapshot']);
        $d=$s->deriveDraft($company->id,$writer->id,'delivery_note',$oid,'2026-11-12');
        $did=$d['documentId'];$this->assertFalse($d['requiresApproval']);
        $this->denied(fn()=>$s->invoiceHandoff($company->id,$writer->id,$did));
        $s->release($company->id,$writer->id,'delivery_note',$did,$d['snapshot']);
        $handoff=$s->invoiceHandoff($company->id,$writer->id,$did);
        $this->assertSame($items,$handoff['items']);
        $this->assertSame(['net_amount'=>'550.00','tax_amount'=>'121.00','gross_amount'=>'671.00'],$handoff['totals']);
        $this->assertFalse($handoff['invoiceCreated']);$this->assertFalse($handoff['receiptSigned']);
        $this->assertDatabaseHas('sales_orders',['id'=>$oid,'quote_id'=>$qid,'gross_amount'=>671,'status'=>'synthetic_released']);
        $this->assertDatabaseHas('delivery_notes',['id'=>$did,'sales_order_id'=>$oid,'completed_at'=>null]);
        foreach (['issued_invoices','invoice_deliveries','delivery_receipts','document_deliveries','journals','sales_order_reservations'] as $table)
            $this->assertDatabaseCount($table,0);
        DB::table('delivery_note_lines')->where('delivery_note_id',$did)->update(['quantity'=>3]);
        $this->denied(fn()=>$s->invoiceHandoff($company->id,$writer->id,$did));
    }
    public function test_purchase_policy_and_revisions_fail_closed(): void
    {
        $company=Company::create(['name'=>'Synthetic procurement','active'=>true]);
        $writer=$this->actor($company,'purchase-writer',['procurement.write']);
        $approver=$this->actor($company,'purchase-approver',['procurement.approve']);
        $partner=$this->partner($company);$s=app(SyntheticCommercialDocumentChain::class);
        $items=[['quantity'=>1,'unitCents'=>100,'taxPermille'=>95]];
        $q=$s->createDraft($company->id,$writer->id,'purchase_order',$partner,'22','2026-11-10','2026-11-30',$items);
        $id=$q['documentId'];$this->assertTrue($q['requiresApproval']);
        $s->approve($company->id,$approver->id,'purchase_order',$id,$q['snapshot']);
        $changed=$s->editDraft($company->id,$writer->id,'purchase_order',$id,$q['snapshot'],'2026-11-10','2026-12-01',$items);
        $revert=$s->editDraft($company->id,$writer->id,'purchase_order',$id,$changed['snapshot'],'2026-11-10','2026-11-30',$items);
        $this->assertNotSame($q['snapshot'],$revert['snapshot']);
        $this->denied(fn()=>$s->release($company->id,$writer->id,'purchase_order',$id,$revert['snapshot']));
        $s->approve($company->id,$approver->id,'purchase_order',$id,$revert['snapshot']);
        DB::table('company_user')->where('company_id',$company->id)->where('user_id',$approver->id)->update(['status'=>'inactive']);
        $this->denied(fn()=>$s->release($company->id,$writer->id,'purchase_order',$id,$revert['snapshot']));
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $new=$s->preview($company->id,$writer->id,'purchase_order',$id);
        $this->denied(fn()=>$s->release($company->id,$writer->id,'purchase_order',$id,$revert['snapshot']));
        $previous=app()->environment();app()->instance('env','production');
        try {$this->denied(fn()=>$s->release($company->id,$writer->id,'purchase_order',$id,$new['snapshot']));}
        finally {app()->instance('env',$previous);}
        config(['finai.synthetic_commercial_chain_enabled'=>false]);
        $this->denied(fn()=>$s->release($company->id,$writer->id,'purchase_order',$id,$new['snapshot']));
        config(['finai.synthetic_commercial_chain_enabled'=>true]);
        $s->release($company->id,$writer->id,'purchase_order',$id,$new['snapshot']);
        $this->assertDatabaseHas('purchase_orders',['id'=>$id,'status'=>'synthetic_released','approved_at'=>null,'gross_amount'=>1.10]);
        $this->assertDatabaseCount('goods_receipts',0);
    }
}
