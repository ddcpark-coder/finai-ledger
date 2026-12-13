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

    private ?string $crmQaFile=null;

    /** Transfer only the test's own synthetic fixture into a private disposable database. */
    private function openCrmQaFile(): void
    {
        $this->assertSame(':memory:',DB::connection()->getDatabaseName());
        $tmp=realpath(sys_get_temp_dir());
        $this->assertIsString($tmp);
        $dir=$tmp.'/finai-crm-qa-'.bin2hex(random_bytes(16));
        $this->assertTrue(mkdir($dir,0700));
        $this->crmQaFile=$dir.'/ledger.sqlite';
        $old=umask(0077);
        try {
            $file=fopen($this->crmQaFile,'x');
            $this->assertIsResource($file);
            fclose($file);
            $this->assertTrue(chmod($this->crmQaFile,0600));
            $statement=DB::connection()->getPdo()->prepare('VACUUM INTO ?');
            $this->assertTrue($statement->execute([$this->crmQaFile]));
            $statement->closeCursor();
            unset($statement);
        } finally {umask($old);}
        config(['database.connections.sqlite.database'=>$this->crmQaFile]);
        DB::purge('sqlite');
        $this->assertFalse(\App\Application\CRM\CrmQaDatabase::allowed());
        config(['finai.synthetic_crm_qa_file'=>$this->crmQaFile]);
        $this->assertTrue(\App\Application\CRM\CrmQaDatabase::allowed());
        chmod($this->crmQaFile,0644);
        $this->assertFalse(\App\Application\CRM\CrmQaDatabase::allowed());
        chmod($this->crmQaFile,0600);
        app()->instance('env','local');
        try {$this->assertFalse(\App\Application\CRM\CrmQaDatabase::allowed());}
        finally {app()->instance('env','testing');}
        $this->assertTrue(\App\Application\CRM\CrmQaDatabase::allowed());
    }

    private function reopenCrmQaFile(): void
    {
        $this->assertNotNull($this->crmQaFile);
        DB::purge('sqlite');
        $this->assertTrue(\App\Application\CRM\CrmQaDatabase::allowed());
        $this->assertSame($this->crmQaFile,DB::connection()->getDatabaseName());
    }

    protected function tearDown(): void
    {
        try {
            if ($this->crmQaFile!==null) {
                DB::purge('sqlite');
                config(['database.connections.sqlite.database'=>':memory:','finai.synthetic_crm_qa_file'=>null]);
                foreach (['','-journal','-wal','-shm'] as $suffix) {
                    $p=$this->crmQaFile.$suffix;
                    if (is_file($p)||is_link($p)) unlink($p);
                }
                rmdir(dirname($this->crmQaFile));
                $this->crmQaFile=null;
            }
        } finally {parent::tearDown();}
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

    public function test_verified_delivery_creates_one_source_bound_invoice_and_requires_its_own_approval(): void
    {
        config(['finai.synthetic_issued_invoice_policy_enabled'=>true]);
        $company=Company::create(['name'=>'Synthetic linked invoice','active'=>true]);
        $other=Company::create(['name'=>'Synthetic foreign company','active'=>true]);
        $writer=$this->actor($company,'link-writer',['quotes.write','quotes.read','orders.write','orders.read','invoices.write']);
        $approver=$this->actor($company,'link-approver',['invoices.approve']);
        $outsider=$this->actor($other,'link-outsider',['orders.read','invoices.write']);
        $partner=$this->partner($company);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['issued_invoice'=>'approval_required']),'version'=>1]);
        DB::table('invoice_sequences')->insert(['company_id'=>$company->id,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $chain=app(SyntheticCommercialDocumentChain::class);
        $service=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $items=[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $q=$chain->createDraft($company->id,$writer->id,'quote',$partner,'31','2026-11-10','2026-11-30',$items);
        $chain->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $chain->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$chain->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $chain->release($company->id,$writer->id,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$chain->deriveDraft($company->id,$writer->id,'delivery_note',$o['documentId'],'2026-11-12');
        $did=$d['documentId'];
        $this->denied(fn()=>$service->createFromDelivery($company->id,$writer->id,$did,'SYN-OUT-31','2026-11-12','2026-11-30'));
        $chain->release($company->id,$writer->id,'delivery_note',$did,$d['snapshot']);
        $this->denied(fn()=>$service->createFromDelivery($company->id,$outsider->id,$did,'SYN-OUT-31','2026-11-12','2026-11-30'));
        $this->denied(fn()=>$service->createFromDelivery($company->id,$writer->id,$did,'SYN-OUT-31','2026-11-11','2026-11-30'));
        $this->assertDatabaseCount('issued_invoices',0);
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $url="/api/companies/{$company->id}/demo/issued-invoices/from-delivery";
        $payload=['deliveryId'=>$did,'reference'=>'SYN-OUT-31','issueDate'=>'2026-11-12','dueDate'=>'2026-11-30','confirmed'=>true];
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$company->id]);
        $this->postJson($url,$payload+['items'=>$items])->assertUnprocessable();
        $draft=$this->postJson($url,$payload)->assertOk()->assertJsonPath('data.sourceLinked',true)->json('data');
        $id=$draft['invoiceId'];
        $this->assertTrue($draft['requiresApproval']);
        $this->postJson($url,array_replace($payload,['reference'=>'SYN-OUT-32']))->assertConflict();
        $this->assertDatabaseCount('issued_invoices',1);
        $this->assertDatabaseHas('issued_invoices',['id'=>$id,'sales_order_id'=>$o['documentId'],'partner_id'=>$partner,
            'service_date'=>'2026-11-12','gross_amount'=>671,'status'=>'draft','number'=>null]);
        $this->assertDatabaseHas('issued_invoice_lines',['issued_invoice_id'=>$id,'quantity'=>2,'net_amount'=>550,'tax_amount'=>121]);
        $detail=$service->draftDetail($company->id,$id,$approver->id,'invoices.approve');
        $this->assertSame($items,$detail['items']);
        $this->assertTrue($detail['sourceLinked']);
        $this->denied(fn()=>$service->editDraft($company->id,$id,$writer->id,$draft['snapshot'],$partner,'2026-11-12','2026-11-30',$items));
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$draft['snapshot']));
        $service->approve($company->id,$id,$approver->id,$draft['snapshot']);
        DB::table('delivery_note_lines')->where('delivery_note_id',$did)->update(['quantity'=>3]);
        $this->denied(fn()=>$service->issue($company->id,$id,$writer->id,$draft['snapshot']));
        DB::table('delivery_note_lines')->where('delivery_note_id',$did)->update(['quantity'=>2]);
        $issued=$service->issue($company->id,$id,$writer->id,$draft['snapshot']);
        $this->assertSame('SYN-OUT-0001',$issued['number']);
        DB::table('delivery_note_lines')->where('delivery_note_id',$did)->update(['quantity'=>3]);
        $this->denied(fn()=>$service->simulateDelivery($company->id,$id,$writer->id));
        $this->assertDatabaseCount('invoice_deliveries',0);
        DB::table('delivery_note_lines')->where('delivery_note_id',$did)->update(['quantity'=>2]);
        $sent=$service->simulateDelivery($company->id,$id,$writer->id);
        $this->assertFalse($sent['sent']);
        $this->assertFalse($sent['posted']);
        $this->assertSame($sent,$service->simulateDelivery($company->id,$id,$writer->id));
        foreach (['journals','delivery_receipts','document_deliveries','sales_order_reservations'] as $table)
            $this->assertDatabaseCount($table,0);
    }

    public function test_proforma_and_commercial_workspace_routes_are_separate_and_policy_bound(): void
    {
        $company=Company::create(['name'=>'Synthetic commercial workspace','active'=>true]);
        $foreign=Company::create(['name'=>'Synthetic foreign workspace','active'=>true]);
        $writer=$this->actor($company,'workspace-writer',['quotes.write','quotes.read','orders.write','orders.read']);
        $approver=$this->actor($company,'workspace-approver',['quotes.approve']);
        $partner=$this->partner($company);$other=$this->partner($foreign);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['proforma_invoice'=>'approval_required']),'version'=>1]);
        $items=[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $s=app(SyntheticCommercialDocumentChain::class);
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $base="/api/companies/{$company->id}/demo/commercial-documents";
        $qurl=$base.'/quote';$purl=$base.'/proforma_invoice';
        $this->getJson($qurl.'?view=write')->assertUnauthorized();
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$foreign->id]);
        $this->getJson($qurl.'?view=write')->assertForbidden();
        $this->withSession(['active_company_id'=>$company->id]);
        $this->postJson($qurl,['partnerId'=>$other,'reference'=>'41','date'=>'2026-11-10','until'=>'2026-11-30','items'=>$items])->assertConflict();
        $q=$this->postJson($qurl,['partnerId'=>$partner,'reference'=>'41','date'=>'2026-11-10','until'=>'2026-11-30','items'=>$items])
            ->assertOk()->json('data');
        $qid=$q['documentId'];$one=$qurl.'/'.$qid;
        $this->getJson($one.'?view=write')->assertOk()->assertJsonPath('data.totals.gross_amount','671.00');
        $this->getJson($qurl.'?view=approve')->assertConflict();
        $this->postJson($one.'/action',['action'=>'release','snapshot'=>$q['snapshot'],'confirmed'=>true])->assertOk();
        $derive=['sourceId'=>$qid,'date'=>'2026-11-11','confirmed'=>true];
        $this->postJson($purl.'/derive',$derive)->assertConflict();
        $this->postJson($one.'/action',['action'=>'simulate_acceptance','confirmed'=>true])->assertOk();
        $this->postJson($purl.'/derive',$derive+['items'=>$items])->assertUnprocessable();
        $p=$this->postJson($purl.'/derive',$derive)->assertOk()->assertJsonPath('data.requiresApproval',true)->json('data');
        $pid=$p['documentId'];$pf=$purl.'/'.$pid;
        $this->postJson($purl.'/derive',$derive)->assertConflict();
        $this->getJson($qurl.'?view=write')->assertOk()->assertJsonCount(1,'data.documents')->assertJsonPath('data.documents.0.documentId',$qid);
        $this->getJson($purl.'?view=write')->assertOk()->assertJsonCount(1,'data.documents')->assertJsonPath('data.documents.0.documentId',$pid);
        $this->getJson($qurl.'/'.$pid.'?view=write')->assertConflict();
        $this->getJson($pf.'?view=write')->assertOk()->assertJsonPath('data.sourceId',$qid)
            ->assertJsonPath('data.editable',false)->assertJsonPath('data.totals.gross_amount','671.00');
        $this->postJson($pf.'/action',['action'=>'release','snapshot'=>$p['snapshot'],'confirmed'=>true])->assertConflict();
        $this->assertSame($p['snapshot'],$s->detail($company->id,$approver->id,'proforma_invoice',$pid,true)['snapshot']);
        $s->approve($company->id,$approver->id,'proforma_invoice',$pid,$p['snapshot']);
        $this->postJson($pf.'/action',['action'=>'release','snapshot'=>$p['snapshot'],'confirmed'=>true])->assertOk()
            ->assertJsonPath('data.sent',false);
        $this->postJson($pf.'/action',['action'=>'simulate_acceptance','confirmed'=>true])->assertUnprocessable();
        $this->postJson($base.'/sales_order/derive',['sourceId'=>$pid,'date'=>'2026-11-12','confirmed'=>true])->assertConflict();
        $order=$this->postJson($base.'/sales_order/derive',$derive)->assertOk()->json('data');
        $this->getJson($base.'/sales_order/'.$order['documentId'].'?view=write')->assertOk()->assertJsonPath('data.sourceId',$qid);
        $this->assertDatabaseCount('issued_invoices',0);
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseCount('document_deliveries',0);
        config(['finai.synthetic_commercial_chain_enabled'=>false]);
        $this->getJson($purl.'?view=write')->assertNotFound();
    }

    public function test_partial_delivery_reserves_quantities_and_each_released_delivery_can_be_invoiced_once(): void
    {
        config(['finai.synthetic_issued_invoice_policy_enabled'=>true]);
        $company=Company::create(['name'=>'Synthetic partial delivery','active'=>true]);
        $other=Company::create(['name'=>'Synthetic foreign delivery','active'=>true]);
        $writer=$this->actor($company,'partial-writer',['quotes.write','quotes.read','orders.write','orders.read','invoices.write']);
        $approver=$this->actor($company,'partial-approver',['orders.approve']);
        $outsider=$this->actor($other,'partial-outsider',['orders.write','orders.read','invoices.write']);
        $partner=$this->partner($company);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['delivery_note'=>'approval_required']),'version'=>1]);
        DB::table('invoice_sequences')->insert(['company_id'=>$company->id,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $invoices=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $items=[['quantity'=>10,'unitCents'=>10000,'taxPermille'=>220],['quantity'=>5,'unitCents'=>2000,'taxPermille'=>95]];
        $q=$s->createDraft($company->id,$writer->id,'quote',$partner,'51','2026-11-10','2026-11-30',$items);
        $s->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $s->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$s->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $oid=$o['documentId'];$s->release($company->id,$writer->id,'sales_order',$oid,$o['snapshot']);
        $this->denied(fn()=>$s->deliveryProgress($company->id,$outsider->id,$oid));
        $this->denied(fn()=>$s->derivePartialDelivery($company->id,$writer->id,$oid,'51','2026-11-12',[11,0]));
        $this->denied(fn()=>$s->derivePartialDelivery($company->id,$writer->id,$oid,'51','2026-11-12',[0,0]));
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$company->id]);
        $base="/api/companies/{$company->id}/demo/commercial-documents";
        $progress=$base.'/sales_order/'.$oid.'/delivery-progress';$partial=$base.'/delivery_note/partial';
        $this->getJson($progress)->assertOk()->assertJsonPath('data.lines.0.remaining',10);
        $payload=['sourceId'=>$oid,'reference'=>'51','date'=>'2026-11-12','allocation'=>[4,0],'confirmed'=>true];
        $this->postJson($partial,$payload+['items'=>$items])->assertUnprocessable();
        $a=$this->postJson($partial,$payload)->assertOk()->assertJsonPath('data.requiresApproval',true)->json('data');
        $this->getJson($progress)->assertOk()->assertJsonPath('data.lines.0.reservedDraft',4)->assertJsonPath('data.lines.0.remaining',6);
        $this->denied(fn()=>$s->deriveDraft($company->id,$writer->id,'delivery_note',$oid,'2026-11-12'));
        $this->denied(fn()=>$s->derivePartialDelivery($company->id,$writer->id,$oid,'52','2026-11-13',[7,5]));
        $this->denied(fn()=>$invoices->createFromDelivery($company->id,$writer->id,$a['documentId'],'SYN-OUT-51','2026-11-12','2026-11-30'));
        $this->denied(fn()=>$s->release($company->id,$writer->id,'delivery_note',$a['documentId'],$a['snapshot']));
        $s->approve($company->id,$approver->id,'delivery_note',$a['documentId'],$a['snapshot']);
        $s->release($company->id,$writer->id,'delivery_note',$a['documentId'],$a['snapshot']);
        $overview=$invoices->orderInvoiceProgress($company->id,$writer->id,$oid);
        $this->assertSame(1,$overview['releasedDeliveries']);
        $this->assertSame(1,$overview['withoutInvoice']);
        $this->assertSame(0,$overview['draftInvoices']);
        $this->denied(fn()=>$invoices->orderInvoiceProgress($company->id,$outsider->id,$oid));
        $first=$invoices->createFromDelivery($company->id,$writer->id,$a['documentId'],'SYN-OUT-51','2026-11-12','2026-11-30');
        $this->denied(fn()=>$invoices->createFromDelivery($company->id,$writer->id,$a['documentId'],'SYN-OUT-53','2026-11-12','2026-11-30'));
        $b=$s->derivePartialDelivery($company->id,$writer->id,$oid,'52','2026-11-13',[6,5]);
        $s->approve($company->id,$approver->id,'delivery_note',$b['documentId'],$b['snapshot']);
        $s->release($company->id,$writer->id,'delivery_note',$b['documentId'],$b['snapshot']);
        $second=$invoices->createFromDelivery($company->id,$writer->id,$b['documentId'],'SYN-OUT-52','2026-11-13','2026-11-30');
        $this->getJson($base.'/sales_order/'.$oid.'/invoice-progress')->assertOk()
            ->assertJsonPath('data.releasedDeliveries',2)->assertJsonPath('data.draftInvoices',2)
            ->assertJsonPath('data.issuedInvoices',0)->assertJsonPath('data.withoutInvoice',0);
        $this->assertSame('SYN-OUT-0001',$invoices->issue($company->id,$first['invoiceId'],$writer->id,$first['snapshot'])['number']);
        $this->assertSame('SYN-OUT-0002',$invoices->issue($company->id,$second['invoiceId'],$writer->id,$second['snapshot'])['number']);
        $this->getJson($base.'/sales_order/'.$oid.'/invoice-progress')->assertOk()
            ->assertJsonPath('data.draftInvoices',0)->assertJsonPath('data.issuedInvoices',2)
            ->assertJsonPath('data.invoices.0.deliveryId',$a['documentId'])
            ->assertJsonPath('data.invoices.1.deliveryId',$b['documentId']);
        $this->assertDatabaseCount('issued_invoices',2);
        $this->assertDatabaseHas('issued_invoices',['id'=>$first['invoiceId'],'gross_amount'=>488]);
        $this->assertDatabaseHas('issued_invoices',['id'=>$second['invoiceId'],'gross_amount'=>841.5]);
        $this->assertEquals(1329.5,DB::table('issued_invoices')->where('sales_order_id',$oid)->sum('gross_amount'));
        $p=$s->deliveryProgress($company->id,$writer->id,$oid);
        $this->assertSame([['lineNo'=>1,'ordered'=>10,'reservedDraft'=>0,'released'=>10,'remaining'=>0,'notYetReleased'=>0],
            ['lineNo'=>2,'ordered'=>5,'reservedDraft'=>0,'released'=>5,'remaining'=>0,'notYetReleased'=>0]],$p['lines']);
        $this->denied(fn()=>$s->derivePartialDelivery($company->id,$writer->id,$oid,'54','2026-11-14',[1,0]));
        $this->assertFalse($invoices->simulateDelivery($company->id,$first['invoiceId'],$writer->id)['sent']);
        $this->assertFalse($invoices->simulateDelivery($company->id,$second['invoiceId'],$writer->id)['sent']);
        $this->assertDatabaseCount('invoice_deliveries',2);
        foreach (['journals','delivery_receipts','document_deliveries','sales_order_reservations'] as $table)
            $this->assertDatabaseCount($table,0);
        DB::table('delivery_note_lines')->where('delivery_note_id',$b['documentId'])->where('line_no',1)->update(['quantity'=>7]);
        $this->denied(fn()=>$s->deliveryProgress($company->id,$writer->id,$oid));
        $this->denied(fn()=>$invoices->simulateDelivery($company->id,$first['invoiceId'],$writer->id));
    }

    public function test_partial_rounding_mismatch_rolls_back_draft(): void
    {
        $company=Company::create(['name'=>'Synthetic rounding','active'=>true]);
        $writer=$this->actor($company,'rounding-writer',['quotes.write','quotes.read','orders.write','orders.read']);
        $partner=$this->partner($company);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $q=$s->createDraft($company->id,$writer->id,'quote',$partner,'61','2026-11-10','2026-11-30',
            [['quantity'=>3,'unitCents'=>1,'taxPermille'=>220]]);
        $s->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $s->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$s->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $s->release($company->id,$writer->id,'sales_order',$o['documentId'],$o['snapshot']);
        $this->denied(fn()=>$s->derivePartialDelivery($company->id,$writer->id,$o['documentId'],'61','2026-11-12',[1]));
        $this->assertDatabaseCount('delivery_notes',0);
        $this->assertSame(3,$s->deliveryProgress($company->id,$writer->id,$o['documentId'])['lines'][0]['remaining']);
    }

    public function test_partial_revision_is_atomic_and_cancelled_drafts_release_quantities(): void
    {
        $company=Company::create(['name'=>'Synthetic revisions','active'=>true]);
        $writer=$this->actor($company,'revision-writer',['quotes.write','quotes.read','orders.write','orders.read']);
        $approver=$this->actor($company,'revision-approver',['orders.approve']);
        $other=Company::create(['name'=>'Synthetic other','active'=>true]);
        $outsider=$this->actor($other,'revision-outsider',['orders.write','orders.read']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['delivery_note'=>'approval_required']),'version'=>1]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $q=$s->createDraft($company->id,$writer->id,'quote',$this->partner($company),'71','2026-11-10','2026-11-30',
            [['quantity'=>10,'unitCents'=>10000,'taxPermille'=>220]]);
        $s->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $s->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$s->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $oid=$o['documentId'];$s->release($company->id,$writer->id,'sales_order',$oid,$o['snapshot']);
        $a=$s->derivePartialDelivery($company->id,$writer->id,$oid,'71','2026-11-12',[4]);
        $id=$a['documentId'];
        $s->approve($company->id,$approver->id,'delivery_note',$id,$a['snapshot']);
        $this->denied(fn()=>$s->cancelPartialDelivery($company->id,$outsider->id,$id,$a['snapshot'],'no_longer_needed'));
        $this->denied(fn()=>$s->revisePartialDelivery($company->id,$writer->id,$id,str_repeat('0',64),'72','2026-11-13',[6]));
        $this->denied(fn()=>$s->revisePartialDelivery($company->id,$writer->id,$id,$a['snapshot'],'72','2026-11-13',[11]));
        $this->assertDatabaseHas('delivery_notes',['id'=>$id,'status'=>'synthetic_draft']);
        $this->assertDatabaseCount('delivery_notes',1);
        $this->assertSame(6,$s->deliveryProgress($company->id,$writer->id,$oid)['lines'][0]['remaining']);
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$company->id]);
        $url="/api/companies/{$company->id}/demo/commercial-documents/delivery_note";
        $b=$this->postJson($url.'/'.$id.'/revise-partial',['snapshot'=>$a['snapshot'],'reference'=>'72',
            'date'=>'2026-11-13','allocation'=>[6],'confirmed'=>true])->assertOk()->assertJsonPath('data.replacesId',$id)->json('data');
        $new=$b['documentId'];
        $this->assertDatabaseHas('delivery_notes',['id'=>$id,'status'=>'synthetic_cancelled']);
        $this->assertDatabaseHas('delivery_note_lines',['delivery_note_id'=>$id,'quantity'=>4]);
        $this->getJson($url.'/'.$id.'?view=write')->assertOk()->assertJsonPath('data.status','synthetic_cancelled');
        $this->getJson($url.'/'.$new.'?view=write')->assertOk()->assertJsonPath('data.replacesId',$id)
            ->assertJsonPath('data.approvalRecorded',false)->assertJsonPath('data.partialAllocation',[6]);
        $this->denied(fn()=>$s->release($company->id,$writer->id,'delivery_note',$id,$a['snapshot']));
        $this->denied(fn()=>$s->release($company->id,$writer->id,'delivery_note',$new,$b['snapshot']));
        $p=$s->deliveryProgress($company->id,$writer->id,$oid);
        $this->assertSame([$id],$p['cancelledDeliveryIds']);
        $this->assertSame(4,$p['lines'][0]['remaining']);
        $this->postJson($url.'/'.$new.'/cancel-partial',['snapshot'=>$b['snapshot'],'reason'=>'no_longer_needed','confirmed'=>true])
            ->assertOk()->assertJsonPath('data.status','synthetic_cancelled');
        $this->assertSame(10,$s->deliveryProgress($company->id,$writer->id,$oid)['lines'][0]['remaining']);
        $this->assertDatabaseCount('delivery_notes',2);
        $c=$s->derivePartialDelivery($company->id,$writer->id,$oid,'73','2026-11-14',[10]);
        $s->approve($company->id,$approver->id,'delivery_note',$c['documentId'],$c['snapshot']);
        $s->release($company->id,$writer->id,'delivery_note',$c['documentId'],$c['snapshot']);
        $this->denied(fn()=>$s->cancelPartialDelivery($company->id,$writer->id,$c['documentId'],$c['snapshot'],'no_longer_needed'));
        $this->assertDatabaseCount('delivery_receipts',0);
        $this->assertDatabaseCount('issued_invoices',0);
        DB::table('delivery_note_lines')->where('delivery_note_id',$id)->update(['quantity'=>5]);
        $this->denied(fn()=>$s->deliveryProgress($company->id,$writer->id,$oid));
    }

    public function test_screen_mark_is_bound_to_released_delivery_and_never_creates_receipt(): void
    {
        $company=Company::create(['name'=>'Synthetic screen proof','active'=>true]);
        $other=Company::create(['name'=>'Synthetic foreign proof','active'=>true]);
        $writer=$this->actor($company,'mark-writer',['quotes.write','quotes.read','orders.write','orders.read']);
        $outsider=$this->actor($other,'mark-outsider',['orders.write','orders.read']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $q=$s->createDraft($company->id,$writer->id,'quote',$this->partner($company),'81','2026-11-10','2026-11-30',
            [['quantity'=>3,'unitCents'=>10000,'taxPermille'=>220]]);
        $s->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $s->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$s->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $s->release($company->id,$writer->id,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$s->derivePartialDelivery($company->id,$writer->id,$o['documentId'],'81','2026-11-12',[2]);
        $id=$d['documentId'];
        $this->denied(fn()=>$s->screenEvidence($company->id,$writer->id,$id));
        $s->release($company->id,$writer->id,'delivery_note',$id,$d['snapshot']);
        $this->denied(fn()=>$s->screenEvidence($company->id,$outsider->id,$id));
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$company->id]);
        $url="/api/companies/{$company->id}/demo/commercial-documents/delivery_note/{$id}/screen-evidence";
        $before=$this->getJson($url)->assertOk()->assertJsonPath('data.evidence',null)
            ->assertJsonPath('data.document.quantities',[2])->json('data');
        $payload=['sourceFingerprint'=>$before['document']['sourceFingerprint'],'strokes'=>[[[100,700],[350,200],[600,700]]],'confirmed'=>true];
        $this->postJson($url,$payload+['signer'=>'Not allowed'])->assertUnprocessable();
        $this->postJson($url,array_replace($payload,['sourceFingerprint'=>str_repeat('0',64)]))->assertConflict();
        $this->postJson($url,array_replace($payload,['strokes'=>[[[1,1],[2,2]]]]))->assertConflict();
        $this->postJson($url,array_replace($payload,['strokes'=>[[[1001,1],[0,0]]]]))->assertUnprocessable();
        $result=$this->postJson($url,$payload)->assertOk()->assertJsonPath('data.receiptSigned',false)
            ->assertJsonPath('data.qualified',false)->json('data');
        $this->assertSame($result,$this->postJson($url,$payload)->assertOk()->json('data'));
        $this->assertSame($result,$this->getJson($url)->assertOk()->json('data'));
        $this->postJson($url,array_replace($payload,['strokes'=>[[[0,0],[900,900]]]]))->assertConflict();
        $this->assertDatabaseCount('delivery_receipts',0);
        $this->assertDatabaseCount('document_records',0);
        $this->assertDatabaseCount('issued_invoices',0);
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseHas('delivery_notes',['id'=>$id,'status'=>'synthetic_released','completed_at'=>null]);
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_commercial.screen_mark_recorded')->count());
        DB::table('delivery_note_lines')->where('delivery_note_id',$id)->update(['quantity'=>3]);
        $this->getJson($url)->assertConflict();
        config(['finai.synthetic_commercial_chain_enabled'=>false]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_synthetic_multiwarehouse_transfer_preview_and_policy_simulation(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true]);
        $company=Company::create(['name'=>'Synthetic warehouses','active'=>true]);
        $other=Company::create(['name'=>'Synthetic other warehouse','active'=>true]);
        $writer=$this->actor($company,'warehouse-writer',['inventory.read','inventory.write']);
        $approver=$this->actor($company,'warehouse-approver',['inventory.approve']);
        $reader=$this->actor($company,'warehouse-reader',['inventory.read']);
        $outsider=$this->actor($other,'warehouse-outsider',['inventory.read','inventory.write']);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $product=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-1','name'=>'Synthetic inventory product','track_inventory'=>true]);
        $a=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $b=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-2','name'=>'Synthetic B']);
        $c=DB::table('warehouses')->insertGetId(['company_id'=>$other->id,'code'=>'SYN-WH-3','name'=>'Synthetic foreign']);
        $al=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$a,'code'=>'SYN-LOC-1']);
        $bl=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$b,'code'=>'SYN-LOC-1']);
        $cl=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$c,'code'=>'SYN-LOC-1']);
        $balance=DB::table('inventory_balances')->insertGetId(['company_id'=>$company->id,'product_id'=>$product,
            'warehouse_id'=>$a,'warehouse_location_id'=>$al,'on_hand'=>12.125,'reserved'=>2.125,'available'=>10]);
        DB::table('inventory_balances')->insert(['company_id'=>$company->id,'product_id'=>$product,
            'warehouse_id'=>$b,'warehouse_location_id'=>$bl,'on_hand'=>3.5,'available'=>3.5]);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $view=$s->availability($company->id,$reader->id,$product);
        $this->assertSame(['onHand'=>156250,'reserved'=>21250,'available'=>135000,'incoming'=>0],$view['totals']);
        $this->assertCount(2,$view['locations']);
        $args=[$company->id,$writer->id,$product,$a,$al,$b,$bl,42500,'SYN-TR-1'];
        $this->denied(fn()=>$s->availability($company->id,$outsider->id,$product));
        $this->denied(fn()=>$s->preview($company->id,$reader->id,$product,$a,$al,$b,$bl,42500,'SYN-TR-1'));
        $this->denied(fn()=>$s->preview($company->id,$writer->id,$product,$a,$al,$c,$cl,42500,'SYN-TR-1'));
        $this->denied(fn()=>$s->preview($company->id,$writer->id,$product,$a,$al,$b,$bl,100001,'SYN-TR-1'));
        $p=$s->preview(...$args);
        $this->assertTrue($p['requiresApproval']);
        $this->assertSame(57500,$p['projectedFromAvailable']);
        $this->assertSame(77500,$p['projectedToAvailable']);
        $this->denied(fn()=>$s->simulate(...[...$args,$p['snapshot']]));
        $approveArgs=$args;$approveArgs[1]=$approver->id;
        $this->assertSame($p,$s->preview(...[...$approveArgs,true]));
        $s->approve(...[...$approveArgs,$p['snapshot']]);
        DB::table('inventory_balances')->where('id',$balance)->update(['on_hand'=>12.625,'available'=>10.5]);
        $this->denied(fn()=>$s->simulate(...[...$args,$p['snapshot']]));
        DB::table('inventory_balances')->where('id',$balance)->update(['on_hand'=>12.125,'available'=>10]);
        $r=$s->simulate(...[...$args,$p['snapshot']]);
        $this->assertFalse($r['stockChanged']);
        $this->assertSame($r,$s->simulate(...[...$args,$p['snapshot']]));
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $changed=$s->preview(...$args);
        $this->denied(fn()=>$s->simulate(...[...$args,$changed['snapshot']]));
        $args[8]='SYN-TR-2';$direct=$s->preview(...$args);
        $this->assertFalse($direct['requiresApproval']);
        $this->assertFalse($s->simulate(...[...$args,$direct['snapshot']])['posted']);
        $this->assertSame($view,$s->availability($company->id,$reader->id,$product));
        $this->assertDatabaseCount('inventory_movements',0);
        $this->assertDatabaseCount('inventory_reservations',0);
        $this->assertDatabaseCount('journals',0);
        $this->assertSame(2,DB::table('audit_logs')->where('event_type','synthetic_inventory.transfer_simulated')->count());

        $this->denied(fn()=>$s->valuationPreview(...$args)); // no known cost basis
        DB::table('inventory_balances')->where('id',$balance)->update(['average_cost'=>10]);
        DB::table('inventory_balances')->where('company_id',$company->id)->where('warehouse_id',$b)->update(['average_cost'=>8]);
        $v=$s->valuationPreview(...$args);
        $this->assertSame(4250000000,$v['transferredValue']);
        $this->assertSame(14925000000,$v['totalValueBefore']);
        $this->assertSame($v['totalValueBefore'],$v['totalValueAfter']);
        $this->assertSame(78750,$v['fromAfter']['quantity']);
        $this->assertSame(77500,$v['toAfter']['quantity']);
        $this->assertSame(90968,$v['toAfter']['averageCost']);
        $receipt=$s->receiptValuationPreview($company->id,$writer->id,$product,$a,$al,50000,160000);
        $this->assertSame(171250,$receipt['after']['quantity']);
        $this->assertSame(20125000000,$receipt['after']['value']);
        $this->assertFalse($receipt['stockChanged']);
        $this->denied(fn()=>$s->receiptValuationPreview($company->id,$writer->id,$product,$c,$cl,50000,160000));
        $this->assertSame($view,$s->availability($company->id,$reader->id,$product));
        $this->assertDatabaseCount('inventory_movements',0);
        $this->assertDatabaseCount('journals',0);

        $previous=app()->environment();app()->instance('env','production');
        try {$this->denied(fn()=>$s->availability($company->id,$reader->id,$product));}
        finally {app()->instance('env',$previous);}
        config(['finai.synthetic_warehouse_transfer_enabled'=>false]);
        $this->denied(fn()=>$s->availability($company->id,$reader->id,$product));
    }

    public function test_persistent_qa_valuation_receipts_issues_transfers_and_approval_replay(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic persistent valuation','active'=>true]);
        $other=Company::create(['name'=>'Synthetic other valuation','active'=>true]);
        $writer=$this->actor($company,'valuation-writer',['inventory.read','inventory.write']);
        $approver=$this->actor($company,'valuation-approver',['inventory.approve']);
        $outsider=$this->actor($other,'valuation-outsider',['inventory.read','inventory.write']);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $product=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-1','name'=>'Synthetic inventory product','track_inventory'=>true]);
        $a=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $b=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-2','name'=>'Synthetic B']);
        $c=DB::table('warehouses')->insertGetId(['company_id'=>$other->id,'code'=>'SYN-WH-3','name'=>'Synthetic foreign']);
        $al=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$a,'code'=>'SYN-LOC-1']);
        $bl=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$b,'code'=>'SYN-LOC-1']);
        $cl=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$c,'code'=>'SYN-LOC-1']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['stock_transfer'=>'approval_required']),'version'=>1]);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $r=[$company->id,$writer->id,$product,'receipt',$a,$al,100000,100000,null,null,'SYN-VAL-1'];
        $p=$s->qaPreview(...$r);
        $this->assertFalse($p['requiresApproval']);
        $this->assertTrue($s->qaApply(...[...$r,$p['snapshot']])['qaLedgerChanged']);
        $this->assertTrue($s->qaApply(...[...$r,$p['snapshot']])['replayed']);
        $r2=[$company->id,$writer->id,$product,'receipt',$a,$al,50000,160000,null,null,'SYN-VAL-2'];
        $p2=$s->qaPreview(...$r2);$s->qaApply(...[...$r2,$p2['snapshot']]);
        $r3=[$company->id,$writer->id,$product,'receipt',$b,$bl,20000,80000,null,null,'SYN-VAL-3'];
        $p3=$s->qaPreview(...$r3);$s->qaApply(...[...$r3,$p3['snapshot']]);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $view=$s->qaReadPosition($company->id,$writer->id,$product,$a,$al);
        $this->assertSame(18000000000,$view['value']);$this->assertSame(120000,$view['averageCost']);
        $this->assertSame(2,$view['version']);
        $this->denied(fn()=>$s->qaReadPosition($company->id,$outsider->id,$product,$a,$al));
        $this->denied(fn()=>$s->qaPreview($company->id,$writer->id,$product,'transfer',$a,$al,40000,null,$c,$cl,'SYN-VAL-4'));
        $tr=[$company->id,$writer->id,$product,'transfer',$a,$al,40000,null,$b,$bl,'SYN-VAL-4'];
        $tp=$s->qaPreview(...$tr);
        $this->denied(fn()=>$s->qaApply(...[...$tr,$tp['snapshot']]));
        $ap=$tr;$ap[1]=$approver->id;
        $s->qaApprove(...[...$ap,$tp['snapshot']]);
        $s->qaApprove(...[...$ap,$tp['snapshot']]);
        $issue=[$company->id,$writer->id,$product,'issue',$a,$al,10000,null,null,null,'SYN-VAL-5'];
        $ip=$s->qaPreview(...$issue);$s->qaApply(...[...$issue,$ip['snapshot']]);
        $this->denied(fn()=>$s->qaApply(...[...$tr,$tp['snapshot']]));
        $tr[10]='SYN-VAL-6';$ap=$tr;$ap[1]=$approver->id;
        $tp=$s->qaPreview(...$tr);$s->qaApprove(...[...$ap,$tp['snapshot']]);
        $applied=$s->qaApply(...[...$tr,$tp['snapshot']]);
        $this->assertSame(4800000000,$applied['movementValue']);
        $this->assertFalse($applied['stockChanged']);
        $this->assertFalse($applied['posted']);
        $from=$s->qaReadPosition($company->id,$writer->id,$product,$a,$al);
        $to=$s->qaReadPosition($company->id,$writer->id,$product,$b,$bl);
        $this->assertSame(12000000000,$from['value']);
        $this->assertSame(6400000000,$to['value']);
        $this->assertSame(106667,$to['averageCost']);
        $this->assertSame(18400000000,$from['value']+$to['value']);
        $this->assertFalse($s->qaApply(...[...$tr,$tp['snapshot']])['qaLedgerChanged']);
        $this->assertSame($to,$s->qaReadPosition($company->id,$writer->id,$product,$b,$bl));
        $tr[6]=10000;$this->denied(fn()=>$s->qaApply(...[...$tr,$tp['snapshot']]));
        $this->assertDatabaseCount('qa_valuation_positions',2);
        $this->assertDatabaseCount('qa_valuation_operations',6);
        foreach (['inventory_balances','inventory_movements','inventory_reservations','journals'] as $table)
            $this->assertDatabaseCount($table,0);
        config(['finai.synthetic_persistent_valuation_enabled'=>false]);
        $this->denied(fn()=>$s->qaReadPosition($company->id,$writer->id,$product,$a,$al));
    }

    public function test_document_bound_lot_receipt_delivery_and_private_file_reopen(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        // Existing stock command expects the optional project column; fixture only.
        if (!\Illuminate\Support\Facades\Schema::hasColumn('inventory_movements','project_id'))
            \Illuminate\Support\Facades\Schema::table('inventory_movements',fn($table)=>$table->unsignedBigInteger('project_id')->nullable());
        $company=Company::create(['name'=>'Synthetic trace commercial','active'=>true]);
        $foreign=Company::create(['name'=>'Synthetic trace foreign','active'=>true]);
        $writer=$this->actor($company,'trace-doc-writer',['procurement.read','procurement.write','quotes.read','quotes.write',
            'orders.read','orders.write','inventory.read','inventory.write']);
        $outsider=$this->actor($foreign,'trace-doc-foreign',['inventory.read','inventory.write','procurement.read','orders.read']);
        $c=$company->id;$a=$writer->id;$partner=$this->partner($company);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$c,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $products=[];
        foreach ([1,2] as $i) $products[]=DB::table('products')->insertGetId(['company_id'=>$c,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-'.$i,'name'=>'Synthetic inventory product','track_inventory'=>true]);
        [$product,$other]=$products;
        $wh=DB::table('warehouses')->insertGetId(['company_id'=>$c,'code'=>'SYN-WH-1','name'=>'Synthetic warehouse']);
        $loc=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$wh,'code'=>'SYN-LOC-1']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $chain=app(SyntheticCommercialDocumentChain::class);
        $trace=app(\App\Application\Inventory\SyntheticTrackedInventory::class);
        $valuation=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $po=$chain->createDraft($c,$a,'purchase_order',$partner,'8601','2026-11-10','2026-11-30',
            [['quantity'=>10,'unitCents'=>1250,'taxPermille'=>220]]);
        $id=$po['documentId'];$args=[$c,$a,$product,'purchase_order',$id,'lot','SYN-LOT-86',$wh,$loc];
        $this->denied(fn()=>$trace->executeDocument(...$args));
        $chain->release($c,$a,'purchase_order',$id,$po['snapshot']);
        $plan=$trace->executeDocument(...$args);
        $this->assertSame(100000,$plan['input']['quantityUnits']);
        // Policy drift invalidates the source release as well as the trace preview.
        // Test the rejection in a savepoint, then restore the original fixture exactly.
        DB::beginTransaction();
        try {
            DB::table('company_document_approval_policies')->where('company_id',$c)->update([
                'overrides'=>'{"receipt_note":"approval_required"}','version'=>2]);
            $this->denied(fn()=>$trace->executeDocument(...[...$args,'apply',$plan['snapshot']]));
            $this->denied(fn()=>$trace->executeDocument(...$args));
            $this->assertDatabaseCount('inventory_movements',0);
        } finally {DB::rollBack();}
        $this->assertSame($plan,$trace->executeDocument(...$args));
        $receipt=$trace->executeDocument(...[...$args,'apply',$plan['snapshot']]);
        $this->assertTrue($receipt['applied']);
        $duplicate=$args;$duplicate[2]=$other;
        $this->denied(fn()=>$trace->executeDocument(...$duplicate));
        $this->denied(fn()=>$valuation->qaDocumentAction($c,$a,'purchase_order',$id,$product,$wh,$loc,'preview'));
        $this->denied(fn()=>$valuation->qaDocumentBatch($c,$a,'purchase_order',$id,'1',
            [['product'=>$product,'warehouse'=>$wh,'location'=>$loc]],[10],'preview'));
        $q=$chain->createDraft($c,$a,'quote',$partner,'8602','2026-11-10','2026-11-30',
            [['quantity'=>4,'unitCents'=>2000,'taxPermille'=>220]]);
        $chain->release($c,$a,'quote',$q['documentId'],$q['snapshot']);
        $chain->simulateCustomerAcceptance($c,$a,$q['documentId']);
        $o=$chain->deriveDraft($c,$a,'sales_order',$q['documentId'],'2026-11-11');
        $chain->release($c,$a,'sales_order',$o['documentId'],$o['snapshot']);
        $delivery=$chain->derivePartialDelivery($c,$a,$o['documentId'],'8602','2026-11-12',[4]);
        $chain->release($c,$a,'delivery_note',$delivery['documentId'],$delivery['snapshot']);
        $out=[$c,$a,$product,'delivery_note',$delivery['documentId'],'lot','SYN-LOT-86',$wh,$loc];
        $preview=$trace->executeDocument(...$out);
        $trace->executeDocument(...[...$out,'apply',$preview['snapshot']]);
        $review=$trace->review($c,$a,$product);
        $this->assertSame(60000,$review['positions']['SYN-LOT-86'][$wh.':'.$loc]);
        $this->assertSame(['purchase_order','delivery_note'],array_map(fn($e)=>$e['document']['kind'],$review['events']));
        $this->assertDatabaseCount('inventory_movements',2);
        $this->assertDatabaseCount('journals',0);
        $this->assertTrue($review['valuationVerified']);
        $this->assertSame(12500000000,$review['valuation']['receivedValue']);
        $this->assertSame(5000000000,$review['valuation']['issuedValue']);
        $this->assertSame(7500000000,$review['valuation']['closingValue']);
        $this->assertFalse($review['valuation']['financialPostingVerified']);
        $fixture=json_decode(file_get_contents(base_path('../tests/fixtures/r87-lot-valuation.json')),true,32,JSON_THROW_ON_ERROR);
        $wh2=DB::table('warehouses')->insertGetId(['company_id'=>$c,'code'=>'SYN-WH-2','name'=>'Synthetic second warehouse']);
        $loc2=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$wh2,'code'=>'SYN-LOC-2']);
        $one=['warehouseId'=>$wh,'locationId'=>$loc];$two=['warehouseId'=>$wh2,'locationId'=>$loc2];
        $input=fn($kind,$n,$from,$to)=>['kind'=>$kind,'tracking'=>'lot','code'=>'SYN-LOT-86','quantityUnits'=>$n,'from'=>$from,'to'=>$to];
        $apply=function($ref,$i) use($trace,$c,$a,$product) {
            $p=$trace->execute($c,$a,$product,$ref,$i);
            return $trace->execute($c,$a,$product,$ref,$i,'apply',$p['snapshot']);
        };
        $apply('TRANSFER-87',$input('transfer',$fixture['transferPieces']*10000,$one,$two));
        $this->denied(fn()=>$trace->execute($c,$a,$product,'UNPRICED-87',$input('receipt',10000,null,$one)));
        $this->denied(fn()=>$trace->execute($c,$a,$product,'COUNT-UP-87',$input('count',50000,$one,null)));
        $apply('COUNT-87',$input('count',30000,$one,null));
        $review=$trace->review($c,$a,$product);$v=$review['valuation'];
        $this->assertSame($fixture['expectedClosingCents']*1000000,$v['closingValue']);
        $this->assertSame($fixture['expectedAdjustmentCents']*1000000,$v['negativeAdjustmentValue']);
        $this->assertSame($fixture['expectedReceivedCents']*1000000,$v['receivedValue']);
        $this->assertSame($fixture['expectedIssuedCents']*1000000,$v['issuedValue']);
        $this->assertSame($fixture['expectedLocationPieces'],array_map(fn($x)=>intdiv($x['quantity'],10000),array_values($v['positions']['SYN-LOT-86'])));
        $this->assertSame(0,$v['flows'][2]['valueDelta']);
        $this->assertDatabaseCount('inventory_movements',5);
        $this->assertDatabaseCount('journals',0);
        $this->denied(fn()=>$trace->review($c,$outsider->id,$product));
        $this->openCrmQaFile();$this->reopenCrmQaFile();
        $this->assertSame($review,$trace->review($c,$a,$product));
        DB::table('delivery_note_lines')->where('delivery_note_id',$delivery['documentId'])->update(['quantity'=>3]);
        $this->denied(fn()=>$trace->review($c,$a,$product));
    }

    public function test_document_linked_qa_valuation_uses_source_quantities_net_cost_and_unique_references(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic linked valuation','active'=>true]);
        $other=Company::create(['name'=>'Synthetic foreign valuation','active'=>true]);
        $writer=$this->actor($company,'linked-stock-writer',['procurement.read','procurement.write','quotes.write','quotes.read',
            'orders.read','orders.write','inventory.read','inventory.write']);
        $approver=$this->actor($company,'linked-stock-approver',['procurement.read','inventory.approve']);
        $outsider=$this->actor($other,'linked-stock-outsider',['procurement.read','inventory.write']);
        $partner=$this->partner($company);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $product=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-1','name'=>'Synthetic inventory product','track_inventory'=>true]);
        $otherProduct=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-2','name'=>'Synthetic inventory product','track_inventory'=>true]);
        $warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $location=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$warehouse,'code'=>'SYN-LOC-1']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['receipt_note'=>'approval_required']),'version'=>1]);
        $chain=app(SyntheticCommercialDocumentChain::class);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $po=$chain->createDraft($company->id,$writer->id,'purchase_order',$partner,'91','2026-11-10','2026-11-30',
            [['quantity'=>10,'unitCents'=>1250,'taxPermille'=>220]]);
        $id=$po['documentId'];$args=[$company->id,$writer->id,'purchase_order',$id,$product,$warehouse,$location];
        $this->denied(fn()=>$s->qaDocumentAction(...[...$args,'preview']));
        $chain->release($company->id,$writer->id,'purchase_order',$id,$po['snapshot']);
        $p=$s->qaDocumentAction(...[...$args,'preview']);
        $this->assertSame(100000,$p['input']['quantity']);
        $this->assertSame(125000,$p['input']['cost']);
        $this->assertSame(12500000000,$p['movementValue']);
        $this->assertTrue($p['requiresApproval']);
        $this->denied(fn()=>$s->qaDocumentAction(...[...$args,'apply',$p['snapshot']]));
        $ap=$args;$ap[1]=$approver->id;
        $this->assertSame($p,$s->qaDocumentAction(...[...$ap,'review']));
        $s->qaDocumentAction(...[...$ap,'approve',$p['snapshot']]);
        $bad=$args;$bad[4]=$otherProduct;
        $this->denied(fn()=>$s->qaDocumentAction(...[...$bad,'apply',$p['snapshot']]));
        $foreign=$args;$foreign[1]=$outsider->id;
        $this->denied(fn()=>$s->qaDocumentAction(...[...$foreign,'apply',$p['snapshot']]));
        $this->assertTrue($s->qaDocumentAction(...[...$args,'apply',$p['snapshot']])['qaLedgerChanged']);
        $this->assertTrue($s->qaDocumentAction(...[...$args,'apply',$p['snapshot']])['replayed']);
        $this->denied(fn()=>$s->qaDocumentAction(...[...$bad,'preview']));
        $this->denied(fn()=>$s->qaPreview($company->id,$writer->id,$product,'receipt',$warehouse,$location,
            100000,125000,null,null,$p['input']['reference']));
        $q=$chain->createDraft($company->id,$writer->id,'quote',$partner,'91','2026-11-10','2026-11-30',
            [['quantity'=>4,'unitCents'=>2000,'taxPermille'=>220]]);
        $chain->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $chain->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$chain->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $chain->release($company->id,$writer->id,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$chain->derivePartialDelivery($company->id,$writer->id,$o['documentId'],'91','2026-11-12',[4]);
        $chain->release($company->id,$writer->id,'delivery_note',$d['documentId'],$d['snapshot']);
        $out=[$company->id,$writer->id,'delivery_note',$d['documentId'],$product,$warehouse,$location];
        $dp=$s->qaDocumentAction(...[...$out,'preview']);
        $this->assertSame(5000000000,$dp['movementValue']); // stock cost, not selling price
        $this->assertFalse($dp['requiresApproval']);
        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->update(['quantity'=>3]);
        $this->denied(fn()=>$s->qaDocumentAction(...[...$out,'apply',$dp['snapshot']]));
        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->update(['quantity'=>4]);
        $this->assertTrue($s->qaDocumentAction(...[...$out,'apply',$dp['snapshot']])['qaLedgerChanged']);
        $state=$s->qaReadPosition($company->id,$writer->id,$product,$warehouse,$location);
        $this->assertSame(60000,$state['quantity']);
        $this->assertSame(7500000000,$state['value']);
        $this->assertDatabaseCount('qa_valuation_operations',2);
        foreach (['goods_receipts','inventory_balances','inventory_movements','inventory_reservations','journals','issued_invoices'] as $table)
            $this->assertDatabaseCount($table,0);
        $multi=$chain->createDraft($company->id,$writer->id,'purchase_order',$partner,'92','2026-11-10','2026-11-30',
            [['quantity'=>1,'unitCents'=>100,'taxPermille'=>220],['quantity'=>1,'unitCents'=>200,'taxPermille'=>220]]);
        $chain->release($company->id,$writer->id,'purchase_order',$multi['documentId'],$multi['snapshot']);
        $this->denied(fn()=>$s->qaDocumentAction($company->id,$writer->id,'purchase_order',$multi['documentId'],$product,$warehouse,$location,'preview'));
    }

    public function test_multi_line_document_batches_are_atomic_and_purchase_quantities_are_bounded(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic batch valuation','active'=>true]);
        $writer=$this->actor($company,'batch-writer',['procurement.read','procurement.write','quotes.write','quotes.read',
            'orders.read','orders.write','inventory.read','inventory.write','invoices.read']);
        $approver=$this->actor($company,'batch-approver',['procurement.read','inventory.approve']);
        $partner=$this->partner($company);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $products=[];
        foreach ([1,2] as $i) $products[]=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-'.$i,'name'=>'Synthetic inventory product','track_inventory'=>true]);
        $warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $location=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$warehouse,'code'=>'SYN-LOC-1']);
        $map=array_map(fn($id)=>['product'=>$id,'warehouse'=>$warehouse,'location'=>$location],$products);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['receipt_note'=>'approval_required']),'version'=>1]);
        $chain=app(SyntheticCommercialDocumentChain::class);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $po=$chain->createDraft($company->id,$writer->id,'purchase_order',$partner,'101','2026-11-10','2026-11-30',
            [['quantity'=>10,'unitCents'=>1250,'taxPermille'=>220],['quantity'=>5,'unitCents'=>800,'taxPermille'=>95]]);
        $id=$po['documentId'];$chain->release($company->id,$writer->id,'purchase_order',$id,$po['snapshot']);
        $a=[$company->id,$writer->id,'purchase_order',$id,'1',$map,[4,2]];
        $p=$s->qaDocumentBatch(...[...$a,'preview']);
        $this->assertSame([6,3],$p['remaining']);
        $this->assertTrue($p['requiresApproval']);
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$a,'apply',$p['snapshot']]));
        $ap=$a;$ap[1]=$approver->id;
        $s->qaDocumentBatch(...[...$ap,'approve',$p['snapshot']]);
        $pending=$a;$pending[4]='2';
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$pending,'preview']));
        $this->assertTrue($s->qaDocumentBatch(...[...$a,'apply',$p['snapshot']])['qaLedgerChanged']);
        $this->assertTrue($s->qaDocumentBatch(...[...$a,'apply',$p['snapshot']])['replayed']);
        $c=$company->id;$actor=$writer->id;
        $doc=DB::table('documents')->insertGetId(['company_id'=>$c,'uploaded_by'=>$actor,'kind'=>'synthetic_purchase_invoice',
            'original_name'=>'synthetic-only.pdf','mime_type'=>'application/pdf','size_bytes'=>1,'sha256'=>hash('sha256','synthetic purchase fixture'),
            'storage_disk'=>'synthetic','storage_path'=>'synthetic-only/no-real-file']);
        $invoice=DB::table('incoming_invoices')->insertGetId(['company_id'=>$c,'document_id'=>$doc,'partner_id'=>$partner,
            'invoice_number'=>'SYN-PUR-INV-101','issue_date'=>'2026-11-20','due_date'=>'2026-11-30',
            'source_type'=>'synthetic_purchase_qa','status'=>'synthetic_purchase_review','net_amount'=>165,'tax_amount'=>31.30,'gross_amount'=>196.30]);
        DB::table('incoming_invoice_lines')->insert([
            ['incoming_invoice_id'=>$invoice,'line_no'=>1,'description'=>'Synthetic purchase invoice line','quantity'=>10,
                'unit_price'=>12.50,'net_amount'=>125,'tax_rate'=>22,'tax_amount'=>27.50,'gross_amount'=>152.50],
            ['incoming_invoice_id'=>$invoice,'line_no'=>2,'description'=>'Synthetic purchase invoice line','quantity'=>5,
                'unit_price'=>8,'net_amount'=>40,'tax_rate'=>9.5,'tax_amount'=>3.80,'gross_amount'=>43.80],
        ]);
        $shared=json_decode(file_get_contents(base_path('../tests/fixtures/r60-purchase-case.json')),true,32,JSON_THROW_ON_ERROR);
        $this->assertSame('finai.purchase.qa.v1',$shared['schema']);
        $this->assertTrue($shared['syntheticOnly']);
        $this->assertSame('EUR',$shared['currency']);
        $cases=array_column($shared['stages'],null,'id');
        $this->assertSame($shared['lines'],app(SyntheticCommercialDocumentChain::class)
            ->inventoryBatchSourceProof($c,$actor,'purchase_order',$id)['items']);
        $match=app(\App\Application\Procurement\SyntheticPurchaseInvoiceMatch::class);
        $partial=$match->match($c,$actor,$id,$invoice);
        $this->assertSame($cases['partial_receipt']['expectedStatus'],$partial['status']);
        $this->assertSame($cases['partial_receipt']['received'],array_column($partial['lines'],'receivedQuantity'));
        $this->denied(fn()=>$match->match($c,$actor,$id,$invoice,'apply',$partial['snapshot']));
        $over=$a;$over[4]='2';$over[6]=[7,3];
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$over,'preview']));
        $b=$a;$b[4]='2';$b[6]=[6,3];
        $changed=$b;$changed[5]=array_reverse($map);
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$changed,'preview']));
        $p2=$s->qaDocumentBatch(...[...$b,'preview']);
        $this->assertSame([4,2],$p2['previouslyReceived']);$this->assertSame([0,0],$p2['remaining']);
        $ap=$b;$ap[1]=$approver->id;$s->qaDocumentBatch(...[...$ap,'approve',$p2['snapshot']]);
        $s->qaDocumentBatch(...[...$b,'apply',$p2['snapshot']]);
        $this->denied(fn()=>$match->match($c,$actor,$id,$invoice,'apply',$partial['snapshot']));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoice)->where('line_no',1)->update(['quantity'=>5,'unit_price'=>25]);
        $variance=$match->match($c,$actor,$id,$invoice);
        $this->assertSame($cases['same_total_variance']['expectedStatus'],$variance['status']);
        $this->assertSame(0,$variance['grossVarianceCents']);
        $this->denied(fn()=>$match->match($c,$actor,$id,$invoice,'apply',$variance['snapshot']));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoice)->where('line_no',1)->update(['quantity'=>10,'unit_price'=>12.50]);
        $ready=$match->match($c,$actor,$id,$invoice);
        $this->assertSame($cases['matched']['expectedStatus'],$ready['status']);$this->assertSame($shared['expectedGrossCents'],$ready['grossCents']);
        $reader=$this->actor($company,'purchase-match-reader',['procurement.read','inventory.read','invoices.read']);
        $other=Company::create(['name'=>'Synthetic purchase foreign','active'=>true]);
        $outsider=$this->actor($other,'purchase-match-outsider',['procurement.read','procurement.write','inventory.read','invoices.read']);
        $this->denied(fn()=>$match->match($c,$reader->id,$id,$invoice,'apply',$ready['snapshot']));
        $this->denied(fn()=>$match->match($c,$outsider->id,$id,$invoice));
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $url='/api/companies/'.$c.'/demo/purchase-orders/'.$id.'/invoices/'.$invoice;
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$c]);
        $matched=$this->postJson($url.'/match',['snapshot'=>$ready['snapshot'],'confirmed'=>true])
            ->assertOk()->json('data');
        $this->assertFalse($matched['replayed']);$this->assertFalse($matched['postingAllowed']);
        $this->assertTrue($match->match($c,$actor,$id,$invoice,'apply',$ready['snapshot'])['replayed']);
        $this->assertDatabaseCount('purchase_invoice_matches',1);
        $this->assertSame($matched['matchId'],$match->match($c,$reader->id,$id,$invoice)['matchId']);
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoice)->where('line_no',1)->update(['quantity'=>5,'unit_price'=>25]);
        $this->denied(fn()=>$match->match($c,$actor,$id,$invoice));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoice)->where('line_no',1)->update(['quantity'=>10,'unit_price'=>12.50]);
        $this->assertDatabaseHas('incoming_invoices',['id'=>$invoice,'status'=>'synthetic_purchase_review','journal_id'=>null]);

        $this->assertTrue($s->qaDocumentBatch(...[...$a,'apply',$p['snapshot']])['replayed']);
        $extra=$a;$extra[4]='3';$this->denied(fn()=>$s->qaDocumentBatch(...[...$extra,'preview']));
        $q=$chain->createDraft($company->id,$writer->id,'quote',$partner,'101','2026-11-10','2026-11-30',
            [['quantity'=>4,'unitCents'=>2000,'taxPermille'=>220],['quantity'=>3,'unitCents'=>1500,'taxPermille'=>95]]);
        $chain->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $chain->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$chain->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $chain->release($company->id,$writer->id,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$chain->deriveDraft($company->id,$writer->id,'delivery_note',$o['documentId'],'2026-11-12');
        $chain->release($company->id,$writer->id,'delivery_note',$d['documentId'],$d['snapshot']);
        $out=[$company->id,$writer->id,'delivery_note',$d['documentId'],'1',$map,[4,3]];
        $dp=$s->qaDocumentBatch(...[...$out,'preview']);
        $this->assertSame(5000000000,$dp['lines'][0]['movementValue']);
        $this->assertSame(2400000000,$dp['lines'][1]['movementValue']);
        // Change just the second position. The stale batch must not change the first.
        $issue=[$company->id,$writer->id,$products[1],'issue',$warehouse,$location,30000,null,null,null,'SYN-VAL-101'];
        $ip=$s->qaPreview(...$issue);$s->qaApply(...[...$issue,$ip['snapshot']]);
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$out,'apply',$dp['snapshot']]));
        $this->assertSame(100000,$s->qaReadPosition($company->id,$writer->id,$products[0],$warehouse,$location)['quantity']);
        $this->assertSame(20000,$s->qaReadPosition($company->id,$writer->id,$products[1],$warehouse,$location)['quantity']);
        // Return enough test stock, obtain a fresh snapshot, then issue both lines.
        $r=[$company->id,$writer->id,$products[1],'receipt',$warehouse,$location,30000,80000,null,null,'SYN-VAL-102'];
        $rp=$s->qaPreview(...$r);$ra=$r;$ra[1]=$approver->id;
        $s->qaApprove(...[...$ra,$rp['snapshot']]);$s->qaApply(...[...$r,$rp['snapshot']]);
        $dp=$s->qaDocumentBatch(...[...$out,'preview']);$s->qaDocumentBatch(...[...$out,'apply',$dp['snapshot']]);
        $this->assertSame(7500000000,$s->qaReadPosition($company->id,$writer->id,$products[0],$warehouse,$location)['value']);
        $this->assertSame(1600000000,$s->qaReadPosition($company->id,$writer->id,$products[1],$warehouse,$location)['value']);
        $out[4]='2';$this->denied(fn()=>$s->qaDocumentBatch(...[...$out,'preview']));
        foreach (['goods_receipts','inventory_balances','inventory_movements','inventory_reservations','journals'] as $table)
            $this->assertDatabaseCount($table,0);
        config(['finai.synthetic_open_item_settlement_enabled'=>true]);
        foreach (['2026_12_04_000001_create_qa_open_item_allocations.php',
            '2026_12_04_000002_create_qa_open_item_reversals.php'] as $migration)
            $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/'.$migration,'--force'=>true])->assertExitCode(0);
        $reviewer=$this->actor($company,'purchase-payable-reviewer',['procurement.read','inventory.read','invoices.read','ledger.post']);
        $poster=$this->actor($company,'purchase-payable-poster',['ledger.post','procurement.read','inventory.read','invoices.read']);
        $unscopedPoster=$this->actor($company,'purchase-payable-unscoped',['ledger.post']);
        $fy=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$fy,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $accounts=[];
        foreach (['synthetic_inventory','synthetic_vat_input','synthetic_payable','synthetic_bank'] as $k=>$type) {
            $code=(string)(5700+$k);
            $accounts[]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,'name'=>'Synthetic account '.$code,
                'type'=>$type,'requires_open_item'=>$type==='synthetic_payable']);
        }
        [$inventory,$vat,$payable,$bank]=$accounts;
        $settlement=app(\App\Application\Accounting\SyntheticOpenItemSettlement::class);
        $who=$reviewer->id;$asOf='2026-11-30';
        $this->denied(fn()=>$settlement->purchasePayable($c,$reader->id,$id,$invoice,$asOf));
        $this->denied(fn()=>$settlement->purchasePayable($c,$outsider->id,$id,$invoice,$asOf));
        $preview=$settlement->purchasePayable($c,$who,$id,$invoice,$asOf);
        $this->assertSame('awaiting_journal',$preview['status']);
        $this->assertSame(19630,$preview['grossCents']);
        $this->assertSame([16500,3130,0],array_column($preview['plan']['lines'],'debitCents'));
        $this->assertSame([0,0,19630],array_column($preview['plan']['lines'],'creditCents'));
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,$asOf,'prepare',str_repeat('0',64)));
        // Simulate a fresh browser session when changing identity. Sanctum's
        // AuthenticateSession checks the previous user's password hash.
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($reviewer,'web')->withSession(['active_company_id'=>$c]);
        $prepared=$this->postJson($url.'/payable',['asOf'=>$asOf,'action'=>'prepare','snapshot'=>$preview['snapshot'],'confirmed'=>true])
            ->assertOk()->json('data');
        $this->assertSame('draft_prepared',$prepared['status']);
        $jid=$prepared['journalId'];
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,$asOf,'prepare',$preview['snapshot']));
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,$asOf,'register',$prepared['snapshot']));
        $posting=app(\App\Application\Accounting\PostJournal::class);
        $this->denied(fn()=>$posting->execute($jid,$who));
        $this->denied(fn()=>$posting->execute($jid,$unscopedPoster->id));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoice)->where('line_no',1)->update(['quantity'=>5,'unit_price'=>25]);
        $this->denied(fn()=>$posting->execute($jid,$poster->id));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoice)->where('line_no',1)->update(['quantity'=>10,'unit_price'=>12.50]);
        $this->assertDatabaseHas('journals',['id'=>$jid,'status'=>'draft','posted_by'=>null]);
        $this->assertSame(0,DB::table('audit_logs')->where('entity_type','journal')->where('entity_id',(string)$jid)->where('event_type','journal.posted')->count());
        $posting->execute($jid,$poster->id);
        $posted=$settlement->purchasePayable($c,$who,$id,$invoice,$asOf);
        $this->assertSame('awaiting_open_item',$posted['status']);
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,$asOf,'register',$prepared['snapshot']));
        $opened=$this->postJson($url.'/payable',['asOf'=>$asOf,'action'=>'register','snapshot'=>$posted['snapshot'],'confirmed'=>true])
            ->assertOk()->json('data');
        $this->assertSame('open',$opened['status']);$item=$opened['openItemId'];
        $this->assertSame(19630,$opened['remainingCents']);
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,$asOf,'register',$posted['snapshot']));
        foreach ([10000,9630] as $idx=>$amount) {
            $pj=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
                'number'=>'SYN-PAY-'.(570+$idx),'posting_date'=>'2026-11-25','description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$poster->id]);
            $pl=DB::table('journal_entries')->insertGetId(['journal_id'=>$pj,'line_no'=>1,'account_id'=>$payable,
                'debit'=>$amount/100,'credit'=>0,'counterparty_ref'=>'SYN-PART-'.$partner]);
            DB::table('journal_entries')->insert(['journal_id'=>$pj,'line_no'=>2,'account_id'=>$bank,'debit'=>0,'credit'=>$amount/100]);
            app(\App\Application\Accounting\PostJournal::class)->execute($pj,$poster->id);
            $ref='SYN-SET-'.(570+$idx);
            $allocation=$settlement->allocate($c,$who,$item,$pl,$amount,$ref,'preview');
            $settlement->allocate($c,$who,$item,$pl,$amount,$ref,'apply',$allocation['snapshot']);
            $state=$settlement->purchasePayable($c,$who,$id,$invoice,$asOf);
            $this->assertSame($idx===0?'partial':'settled',$state['status']);
            $this->assertSame($cases[$idx===0?'partial_payment':'settled']['expectedRemainingCents'],$state['remainingCents']);
            $this->assertFalse($state['bankConfirmed']);$this->assertFalse($state['paymentAllowed']);
        }
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,'2026-11-24'));
        DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',3)->update(['counterparty_ref'=>'SYN-PART-999']);
        $this->denied(fn()=>$settlement->purchasePayable($c,$who,$id,$invoice,$asOf));
        DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',3)->update(['counterparty_ref'=>'SYN-PART-'.$partner]);
        $this->assertSame($state,$settlement->purchasePayable($c,$who,$id,$invoice,$asOf));
        // Exercise the new guarded HTTP contract against the existing completed scenario.
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $url='/api/companies/'.$c.'/demo/purchase-orders/'.$id.'/invoices/'.$invoice;
        $this->actingAs($reviewer,'web')->withSession(['active_company_id'=>$other->id])
            ->getJson($url.'/match')->assertForbidden();
        $this->withSession(['active_company_id'=>$c]);
        $this->getJson($url.'/match')->assertOk()->assertJsonPath('data.matchId',$matched['matchId'])
            ->assertJsonPath('data.postingAllowed',false);
        $this->getJson($url.'/payable?asOf='.$asOf)->assertOk()->assertJsonPath('data.status','settled')
            ->assertJsonPath('data.remainingCents',0)->assertJsonPath('data.paymentAllowed',false);
        $this->postJson($url.'/payable',['asOf'=>$asOf,'action'=>'post','snapshot'=>$state['snapshot'],'confirmed'=>true])->assertUnprocessable();
        $this->postJson($url.'/payable',['asOf'=>$asOf,'action'=>'register','snapshot'=>$state['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
        $this->postJson($url.'/payable',['asOf'=>$asOf,'action'=>'register','snapshot'=>$posted['snapshot'],'confirmed'=>true])->assertStatus(409);
        config(['finai.synthetic_open_item_settlement_enabled'=>false]);
        $this->getJson($url.'/payable?asOf='.$asOf)->assertNotFound();
        config(['finai.synthetic_open_item_settlement_enabled'=>true]);
        $this->assertDatabaseCount('open_items',1);
        $this->assertDatabaseCount('journals',3);
        $this->assertDatabaseHas('incoming_invoices',['id'=>$invoice,'status'=>'synthetic_purchase_review','journal_id'=>null]);

    }

    public function test_order_reservation_protects_material_and_cancelled_batch_approval_can_be_replaced(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic reservations','active'=>true]);
        $other=Company::create(['name'=>'Synthetic foreign reservations','active'=>true]);
        $writer=$this->actor($company,'reserve-writer',['procurement.read','procurement.write','quotes.write','quotes.read',
            'orders.read','orders.write','inventory.read','inventory.write']);
        $approver=$this->actor($company,'reserve-approver',['procurement.read','inventory.approve']);
        $outsider=$this->actor($other,'reserve-outsider',['orders.read','inventory.write','inventory.read','inventory.approve','procurement.read']);
        $partner=$this->partner($company);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $product=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-1','name'=>'Synthetic inventory product','track_inventory'=>true]);
        $warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $location=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$warehouse,'code'=>'SYN-LOC-1']);
        $map=[['product'=>$product,'warehouse'=>$warehouse,'location'=>$location]];
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['receipt_note'=>'approval_required']),'version'=>1]);
        $chain=app(SyntheticCommercialDocumentChain::class);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $po=$chain->createDraft($company->id,$writer->id,'purchase_order',$partner,'111','2026-11-10','2026-11-30',
            [['quantity'=>20,'unitCents'=>1250,'taxPermille'=>220]]);
        $chain->release($company->id,$writer->id,'purchase_order',$po['documentId'],$po['snapshot']);
        $a=[$company->id,$writer->id,'purchase_order',$po['documentId'],'1',$map,[10]];
        $p=$s->qaDocumentBatch(...[...$a,'preview']);
        $ap=$a;$ap[1]=$approver->id;
        $s->qaDocumentBatch(...[...$ap,'approve',$p['snapshot']]);
        $s->qaDocumentBatch(...[...$a,'apply',$p['snapshot']]);
        $q=$chain->createDraft($company->id,$writer->id,'quote',$partner,'111','2026-11-10','2026-11-30',
            [['quantity'=>6,'unitCents'=>2000,'taxPermille'=>220]]);
        $chain->release($company->id,$writer->id,'quote',$q['documentId'],$q['snapshot']);
        $chain->simulateCustomerAcceptance($company->id,$writer->id,$q['documentId']);
        $o=$chain->deriveDraft($company->id,$writer->id,'sales_order',$q['documentId'],'2026-11-11');
        $oid=$o['documentId'];
        $this->denied(fn()=>$s->qaOrderReservation($company->id,$writer->id,$oid,$map,'preview'));
        $chain->release($company->id,$writer->id,'sales_order',$oid,$o['snapshot']);
        $issue=[$company->id,$writer->id,$product,'issue',$warehouse,$location,50000,null,null,null,'SYN-VAL-111'];
        $oldIssue=$s->qaPreview(...$issue);
        $b=$a;$b[4]='2';$b[6]=[10];
        $pending=$s->qaDocumentBatch(...[...$b,'preview']);
        $bp=$b;$bp[1]=$approver->id;
        $s->qaDocumentBatch(...[...$bp,'approve',$pending['snapshot']]);
        $plan=$s->qaOrderReservation($company->id,$writer->id,$oid,$map,'preview');
        $this->assertSame(40000,$plan['lines'][0]['availableAfter']);
        $this->denied(fn()=>$s->qaOrderReservation($company->id,$outsider->id,$oid,$map,'reserve',$plan['snapshot']));
        $this->assertFalse($s->qaOrderReservation($company->id,$writer->id,$oid,$map,'reserve',$plan['snapshot'])['replayed']);
        $this->assertTrue($s->qaOrderReservation($company->id,$writer->id,$oid,$map,'reserve',$plan['snapshot'])['replayed']);
        $v=$s->qaAvailability($company->id,$writer->id,$product,$warehouse,$location);
        $this->assertSame(100000,$v['quantity']);$this->assertSame(60000,$v['reserved']);
        $this->assertSame(40000,$v['available']);$this->assertSame(12500000000,$v['value']);
        $this->denied(fn()=>$s->qaApply(...[...$issue,$oldIssue['snapshot']]));
        $this->denied(fn()=>$s->qaPreview(...$issue));
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$b,'apply',$pending['snapshot']]));
        $ref=$pending['input']['reference'];
        $this->denied(fn()=>$s->qaCancelBatchApproval($company->id,$writer->id,$ref,$pending['snapshot']));
        $this->denied(fn()=>$s->qaCancelBatchApproval($company->id,$outsider->id,$ref,$pending['snapshot']));
        $this->assertSame('cancelled',$s->qaCancelBatchApproval($company->id,$approver->id,$ref,$pending['snapshot'])['status']);
        $this->denied(fn()=>$s->qaDocumentBatch(...[...$b,'apply',$pending['snapshot']]));
        $b[4]='3';$bp=$b;$bp[1]=$approver->id;
        $fresh=$s->qaDocumentBatch(...[...$b,'preview']);
        $s->qaDocumentBatch(...[...$bp,'approve',$fresh['snapshot']]);
        $s->qaDocumentBatch(...[...$b,'apply',$fresh['snapshot']]);
        $v=$s->qaAvailability($company->id,$writer->id,$product,$warehouse,$location);
        $this->assertSame(140000,$v['available']);
        $this->assertSame('released',$s->qaReleaseReservation($company->id,$writer->id,$oid,$plan['snapshot'])['status']);
        $this->denied(fn()=>$s->qaReleaseReservation($company->id,$writer->id,$oid,$plan['snapshot']));
        $this->denied(fn()=>$s->qaOrderReservation($company->id,$writer->id,$oid,$map,'reserve',$plan['snapshot']));
        $v=$s->qaAvailability($company->id,$writer->id,$product,$warehouse,$location);
        $this->assertSame(200000,$v['available']);$this->assertSame(0,$v['reserved']);
        $this->assertSame(25000000000,$v['value']);
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_inventory.reservation_released')->count());
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_inventory.batch_approval_cancelled')->count());
        foreach (['goods_receipts','inventory_balances','inventory_movements','inventory_reservations','journals'] as $table)
            $this->assertDatabaseCount($table,0);
    }

    public function test_production_bom_planning_checks_shortages_costs_versions_and_approval(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic production','active'=>true]);
        $other=Company::create(['name'=>'Synthetic foreign production','active'=>true]);
        $writer=$this->actor($company,'production-writer',['projects.write','projects.read','inventory.read','inventory.write','procurement.read','procurement.write']);
        $approver=$this->actor($company,'production-approver',['projects.approve','inventory.read']);
        $outsider=$this->actor($other,'production-outsider',['projects.write','projects.approve','inventory.read']);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $products=[];
        foreach ([1,2,3] as $i) $products[]=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-'.$i,'name'=>'Synthetic inventory product','track_inventory'=>true]);
        [$a,$b,$output]=$products;
        $warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $location=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$warehouse,'code'=>'SYN-LOC-1']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['production_order'=>'approval_required']),'version'=>1]);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $components=[['product'=>$a,'perUnit'=>20000],['product'=>$b,'perUnit'=>5000]];
        $this->denied(fn()=>$s->qaDefineBom($company->id,$writer->id,$output,1,[['product'=>$output,'perUnit'=>10000]]));
        $this->denied(fn()=>$s->qaDefineBom($company->id,$writer->id,$output,2,$components));
        $bom=$s->qaDefineBom($company->id,$writer->id,$output,1,$components);
        $this->assertFalse($bom['replayed']);
        $this->assertTrue($s->qaDefineBom($company->id,$writer->id,$output,1,$components)['replayed']);
        $this->denied(fn()=>$s->qaDefineBom($company->id,$writer->id,$output,1,[['product'=>$a,'perUnit'=>10000]]));
        $r=[$company->id,$writer->id,$a,'receipt',$warehouse,$location,100000,125000,null,null,'SYN-VAL-201'];
        $rp=$s->qaPreview(...$r);$s->qaApply(...[...$r,$rp['snapshot']]);
        $map=array_fill(0,2,['warehouse'=>$warehouse,'location'=>$location]);
        $args=[$company->id,$writer->id,$output,1,4,$warehouse,$location,$map,2000,1000,'SYN-VAL-WO-1'];
        $short=$s->qaProductionOrder(...[...$args,'preview']);
        $this->assertFalse($short['ready']);$this->assertSame(20000,$short['lines'][1]['shortage']);
        $this->assertNull($short['plannedTotalValue']);
        $this->denied(fn()=>$s->qaProductionOrder(...[...$args,'plan',$short['snapshot']]));
        $r=[$company->id,$writer->id,$b,'receipt',$warehouse,$location,50000,80000,null,null,'SYN-VAL-202'];
        $rp=$s->qaPreview(...$r);$s->qaApply(...[...$r,$rp['snapshot']]);
        $p=$s->qaProductionOrder(...[...$args,'preview']);
        $this->assertTrue($p['ready']);$this->assertTrue($p['requiresApproval']);
        $this->assertSame(80000,$p['lines'][0]['required']);
        $this->assertSame(20000,$p['lines'][1]['required']);
        $this->assertSame(11600000000,$p['materialValue']);
        $this->assertSame(14600000000,$p['plannedTotalValue']);
        $supplier=$this->partner($company);
        DB::table('product_suppliers')->insert(['product_id'=>$a,'partner_id'=>$supplier,'preferred'=>true,'lead_time_days'=>5,'purchase_price'=>12.50]);
        $demand=fn($ref,$date,$qty)=>['reference'=>$ref,'dueDate'=>$date,'output'=>$output,'version'=>1,
            'units'=>$qty,'warehouse'=>$warehouse,'location'=>$location,'mapping'=>$map];
        $demands=[$demand('SYN-VAL-WO-91','2026-12-20',4),$demand('SYN-VAL-WO-90','2026-12-15',4)];
        $mrp=$s->qaMaterialRequirements($company->id,$writer->id,$demands);
        $this->assertSame('SYN-VAL-WO-90',$mrp['demands'][0]['reference']);
        $material=array_column($mrp['materials'],null,'productId');
        $this->assertSame(160000,$material[$a]['requiredUnits']);
        $this->assertSame(100000,$material[$a]['allocatedUnits']);
        $this->assertSame(60000,$material[$a]['shortageUnits']);
        $this->assertSame(['partnerId'=>$supplier,'leadTimeDays'=>5,'suggestedOrderDate'=>'2026-12-15'],$material[$a]['supplier']);
        $this->assertSame(0,$material[$b]['shortageUnits']);
        $this->assertSame(10000,$material[$b]['remainingUnits']);
        $this->assertSame($mrp,$s->qaMaterialRequirements($company->id,$writer->id,array_reverse($demands)));
        $this->assertFalse($mrp['purchaseOrderCreated']);
        // Integrated MRP -> draft -> release -> source-bound receipt, isolated savepoint.
        DB::beginTransaction();
        try {
            $chain=app(SyntheticCommercialDocumentChain::class);
            $pa=[$company->id,$writer->id,$demands,$a,$warehouse,$location,'970000000001','2026-12-15',220];
            $proposal=$s->qaMrpPurchaseProposal(...$pa);
            $this->assertSame(['quantity'=>6,'unitCents'=>1250,'taxPermille'=>220],$proposal['item']);
            $this->denied(fn()=>$chain->createMrpPurchaseDraft(...[...$pa,str_repeat('0',64)]));
            $po=$chain->createMrpPurchaseDraft(...[...$pa,$proposal['snapshot']]);
            $id=$po['documentId'];
            $this->denied(fn()=>$chain->editDraft($company->id,$writer->id,'purchase_order',$id,$po['snapshot'],
                '2026-12-15','2026-12-20',[$proposal['item']]));
            $again=$pa;$again[6]='970000000002';
            $againProof=$s->qaMrpPurchaseProposal(...$again);
            $this->denied(fn()=>$chain->createMrpPurchaseDraft(...[...$again,$againProof['snapshot']]));
            $chain->release($company->id,$writer->id,'purchase_order',$id,$po['snapshot']);
            $mapping=[['product'=>$a,'warehouse'=>$warehouse,'location'=>$location]];
            $this->assertSame($mapping,$chain->inventoryBatchSourceProof($company->id,$writer->id,'purchase_order',$id)['mrpMapping']);
            $bad=[['product'=>$b,'warehouse'=>$warehouse,'location'=>$location]];
            $this->denied(fn()=>$s->qaDocumentBatch($company->id,$writer->id,'purchase_order',$id,'1',$bad,[6],'preview'));
            $ra=[$company->id,$writer->id,'purchase_order',$id,'1',$mapping,[6]];
            $receipt=$s->qaDocumentBatch(...[...$ra,'preview']);
            $s->qaDocumentBatch(...[...$ra,'apply',$receipt['snapshot']]);
            $this->assertSame(160000,$s->qaReadPosition($company->id,$writer->id,$a,$warehouse,$location)['quantity']);
            $this->assertSame(0,array_column($s->qaMaterialRequirements($company->id,$writer->id,$demands)['materials'],null,'productId')[$a]['shortageUnits']);
        } finally {DB::rollBack();}
        $this->denied(fn()=>$s->qaMaterialRequirements($company->id,$writer->id,[$demands[0],$demands[0]]));
        $this->denied(fn()=>$s->qaMaterialRequirements($company->id,$outsider->id,$demands));
        $this->denied(fn()=>$s->qaProductionOrder(...[...$args,'plan',$p['snapshot']]));
        $ap=$args;$ap[1]=$approver->id;
        $this->assertSame($p,$s->qaProductionOrder(...[...$ap,'review']));
        $s->qaProductionOrder(...[...$ap,'approve',$p['snapshot']]);
        $foreign=$args;$foreign[1]=$outsider->id;
        $this->denied(fn()=>$s->qaProductionOrder(...[...$foreign,'plan',$p['snapshot']]));
        $planned=$s->qaProductionOrder(...[...$args,'plan',$p['snapshot']]);
        $this->assertSame('production_planned',$planned['status']);
        $this->assertTrue($s->qaProductionOrder(...[...$args,'plan',$p['snapshot']])['replayed']);
        $this->assertSame(100000,$s->qaReadPosition($company->id,$writer->id,$a,$warehouse,$location)['quantity']);
        $this->assertSame(0,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['quantity']);
        $args[10]='SYN-VAL-WO-2';$stale=$s->qaProductionOrder(...[...$args,'preview']);
        $ap=$args;$ap[1]=$approver->id;$s->qaProductionOrder(...[...$ap,'approve',$stale['snapshot']]);
        $s->qaDefineBom($company->id,$writer->id,$output,2,$components);
        $this->denied(fn()=>$s->qaProductionOrder(...[...$args,'plan',$stale['snapshot']]));
        foreach (['inventory_balances','inventory_movements','inventory_reservations','journals'] as $table)
            $this->assertDatabaseCount($table,0);
    }

    public function test_production_reservation_and_atomic_completion_with_scrap_and_actual_cost(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-02 09:00:00'));
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic ledger report 301','active'=>true]);
        $other=Company::create(['name'=>'Synthetic other execution','active'=>true]);
        $writer=$this->actor($company,'execution-writer',['projects.write','projects.read','inventory.read','inventory.write',\App\Domain\Identity\Permission::LedgerPost->value]);
        $approver=$this->actor($company,'execution-approver',['projects.approve','inventory.read']);
        $outsider=$this->actor($other,'execution-outsider',['projects.write','inventory.read','inventory.write']);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $products=[];
        foreach ([1,2,3] as $i) $products[]=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-'.$i,'name'=>'Synthetic inventory product','track_inventory'=>true]);
        [$a,$b,$output]=$products;
        $warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $location=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$warehouse,'code'=>'SYN-LOC-1']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['production_order'=>'approval_required']),'version'=>1]);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $s->qaDefineBom($company->id,$writer->id,$output,1,[['product'=>$a,'perUnit'=>20000],['product'=>$b,'perUnit'=>5000]]);
        foreach ([[$a,100000,125000,'301'],[$b,50000,80000,'302']] as [$product,$qty,$cost,$ref]) {
            $r=[$company->id,$writer->id,$product,'receipt',$warehouse,$location,$qty,$cost,null,null,'SYN-VAL-'.$ref];
            $p=$s->qaPreview(...$r);$s->qaApply(...[...$r,$p['snapshot']]);
        }
        $map=array_fill(0,2,['warehouse'=>$warehouse,'location'=>$location]);
        $args=[$company->id,$writer->id,$output,1,4,$warehouse,$location,$map,2000,1000,'SYN-VAL-WO-301'];
        $p=$s->qaProductionOrder(...[...$args,'preview']);$ap=$args;$ap[1]=$approver->id;
        $s->qaProductionOrder(...[...$ap,'approve',$p['snapshot']]);
        $s->qaProductionOrder(...[...$args,'plan',$p['snapshot']]);
        $ref=$args[10];$reserve=[$company->id,$writer->id,$ref,$p['snapshot']];
        $this->denied(fn()=>$s->qaProductionReservation($company->id,$outsider->id,$ref,$p['snapshot'],'reserve'));
        $this->assertSame('production_reserved',$s->qaProductionReservation(...[...$reserve,'reserve'])['status']);
        $v=$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location);
        $this->assertSame(80000,$v['reserved']);$this->assertSame(20000,$v['available']);
        $this->assertSame(12500000000,$v['value']);
        $this->denied(fn()=>$s->qaPreview($company->id,$writer->id,$a,'issue',$warehouse,$location,30000,null,null,null,'SYN-VAL-303'));
        $complete=[$company->id,$writer->id,$ref,3,1,2500,1000];
        $c=$s->qaProductionComplete(...[...$complete,'preview']);
        $this->assertSame(15100000000,$c['actualValue']);
        $this->assertSame(500000000,$c['variance']);
        $this->assertSame(30000,$c['outputAfter']['quantity']);
        $this->denied(fn()=>$s->qaProductionComplete(...[...$complete,'apply',$c['snapshot']]));
        $ca=$complete;$ca[1]=$approver->id;
        $this->assertSame($c,$s->qaProductionComplete(...[...$ca,'review']));
        $s->qaProductionComplete(...[...$ca,'approve',$c['snapshot']]);
        $changed=$complete;$changed[5]=1100;
        $this->denied(fn()=>$s->qaProductionComplete(...[...$changed,'apply',$c['snapshot']]));
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-03 10:15:00'));
        try {$done=$s->qaProductionComplete(...[...$complete,'apply',$c['snapshot']]);}
        finally {$this->travelBack();}
        $this->assertSame('production_completed',$done['status']);
        $this->assertTrue($s->qaProductionComplete(...[...$complete,'apply',$c['snapshot']])['replayed']);
        $v=$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location);
        $this->assertSame(20000,$v['quantity']);$this->assertSame(0,$v['reserved']);
        $this->assertSame(2500000000,$v['value']);
        $this->assertSame(2400000000,$s->qaReadPosition($company->id,$writer->id,$b,$warehouse,$location)['value']);
        $this->assertSame(15100000000,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['value']);
        $journal=$s->qaProductionJournalProjection($company->id,$writer->id,$ref);
        $this->assertSame(15100,$journal['projection']['receivedCents']);
        $this->assertSame(0,$journal['projection']['wipCents']);
        $this->assertSame(30200,$journal['projection']['totalDebitCents']);
        $this->assertSame(30200,$journal['projection']['totalCreditCents']);
        $this->assertSame([$c['snapshot']],$journal['sourceSnapshots']);
        $events=$s->qaProductionJournalEvents($company->id,$writer->id,$ref);
        $this->assertSame($journal['projection'],$events['projection']);
        $this->assertCount(1,$events['events']);
        $this->assertSame('completion',$events['events'][0]['kind']);
        $this->assertSame(30200,$events['events'][0]['debitCents']);
        $this->assertNull($events['events'][0]['previousEvent']);
        $this->assertSame($events['events'][0]['eventId'],$events['lastEvent']);
        $mapping=[];
        foreach (['material_stock'=>'synthetic_inventory','work_in_progress'=>'synthetic_wip','finished_goods'=>'synthetic_inventory',
            'labor_absorption'=>'synthetic_expense','overhead_absorption'=>'synthetic_expense'] as $role=>$type) {
            $code=(string)(6000+count($mapping));
            $mapping[$role]=DB::table('accounts')->insertGetId(['company_id'=>$company->id,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>$type]);
        }
        $year=DB::table('fiscal_years')->insertGetId(['company_id'=>$company->id,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        DB::table('accounting_periods')->insert(['fiscal_year_id'=>$year,'period_no'=>1,'starts_on'=>'2026-01-01','ends_on'=>'2026-11-30','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$year,'period_no'=>12,'starts_on'=>'2026-12-01','ends_on'=>'2026-12-31','status'=>'open']);
        $mappedArgs=[$company->id,$writer->id,$ref,$mapping,$year,$period,'2026-12-03'];
        $mapped=$s->qaProductionMappedJournalPreview(...$mappedArgs);
        $this->assertTrue($mapped['accountMappingVerified']);
        $this->assertFalse($mapped['sourceDatesVerified']);
        $this->assertFalse($mapped['postingAllowed']);
        $this->assertSame(0,$mapped['wipCents']);
        $this->assertSame(30200,$mapped['events'][0]['debitCents']);
        $this->assertSame(30200,$mapped['events'][0]['creditCents']);
        $this->assertSame($events['events'][0]['eventId'],$mapped['events'][0]['sourceEventId']);
        $this->assertSame(['debitCents'=>15100,'creditCents'=>15100],$mapped['totalsByRole']['work_in_progress']);
        $this->assertSame(['debitCents'=>15100,'creditCents'=>0],$mapped['totalsByRole']['finished_goods']);
        $this->assertSame($mapped,$s->qaProductionMappedJournalPreview(...$mappedArgs));
        $datedArgs=$mappedArgs;$datedArgs[6]='2026-12-10';$datedArgs[]=true;
        $dated=$s->qaProductionMappedJournalPreview(...$datedArgs);
        $this->assertTrue($dated['recordedExecutionDatesVerified']);
        $this->assertFalse($dated['sourceDatesVerified']);
        $this->assertFalse($dated['postingAllowed']);
        $this->assertSame('2026-12-03',$dated['events'][0]['calendar']['proposedDate']);
        $this->assertSame('2026-12-03 10:15:00',$dated['events'][0]['recordedExecution']['auditRecordedAt']);
        $this->assertSame($c['snapshot'],$dated['events'][0]['recordedExecution']['sourceSnapshot']);
        $this->assertSame($mapped['totalsByRole'],$dated['totalsByRole']);
        $this->assertSame($dated,$s->qaProductionMappedJournalPreview(...$datedArgs));
        $audit=DB::table('audit_logs')->where('company_id',$company->id)->where('entity_id',$ref)
            ->where('event_type','synthetic_inventory.production_completed')->first();
        DB::table('audit_logs')->where('id',$audit->id)->update(['created_at'=>'2026-11-30 10:15:00']);
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$datedArgs));
        DB::table('audit_logs')->where('id',$audit->id)->update(['created_at'=>$audit->created_at,'metadata'=>json_encode(['snapshot'=>str_repeat('0',64)])]);
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$datedArgs));
        DB::table('audit_logs')->where('id',$audit->id)->update(['metadata'=>$audit->metadata]);
        $this->assertSame($dated,$s->qaProductionMappedJournalPreview(...$datedArgs));
        $bad=$mappedArgs;$bad[3]['finished_goods']=$mapping['material_stock'];
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$bad));
        $bad=$mappedArgs;$bad[3]['finished_goods']=$mapping['labor_absorption'];
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$bad));
        $bad=$mappedArgs;$bad[1]=$approver->id;
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$bad));
        $bad=$mappedArgs;$bad[6]='2026-11-30';
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$bad));
        $bad=$mappedArgs;$bad[6]='2026-12-32';
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$bad));
        DB::table('accounts')->where('id',$mapping['finished_goods'])->update(['active'=>false]);
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$mappedArgs));
        DB::table('accounts')->where('id',$mapping['finished_goods'])->update(['active'=>true]);
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'locked']);
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...$mappedArgs));
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'open']);
        $this->assertDatabaseCount('journals',0);
        $this->denied(fn()=>$s->qaProductionJournalEvents($company->id,$approver->id,$ref));
        $this->denied(fn()=>$s->qaProductionJournalEvents($other->id,$outsider->id,$ref));
        $this->assertFalse($journal['projection']['postingAllowed']);
        $this->denied(fn()=>$s->qaProductionJournalProjection($company->id,$approver->id,$ref));
        $this->denied(fn()=>$s->qaProductionJournalProjection($other->id,$outsider->id,$ref));
        $this->denied(fn()=>$s->qaProductionReservation(...[...$reserve,'release']));
        foreach (['inventory_balances','inventory_movements','inventory_reservations','journals'] as $table)
            $this->assertDatabaseCount($table,0);
        $poster=$this->actor($company,'execution-ledger-poster',['projects.approve','projects.read','inventory.read','ledger.post']);
        $postArgs=[$company->id,$poster->id,$ref,$mapping,$year,$period,'2026-12-10',$dated['snapshot']];
        $bad=$postArgs;$bad[1]=$writer->id;
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$bad));
        $bad=$postArgs;$bad[7]=str_repeat('0',64);
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$bad));
        $this->assertDatabaseCount('journals',0);
        $posted=$s->qaPostCompletedProduction(...$postArgs);
        $this->assertTrue($posted['qaPosted']);$this->assertFalse($posted['realPostingAllowed']);
        $this->assertFalse($posted['replayed']);$this->assertSame(0,$posted['wipCents']);
        $this->assertSame($mapped['totalsByRole'],$posted['totalsByRole']);
        $jid=$posted['events'][0]['journalId'];
        $this->assertDatabaseHas('journals',['id'=>$jid,'number'=>'SYN-PROD-301-1','status'=>'posted',
            'posting_date'=>'2026-12-03','posted_by'=>$poster->id]);
        $this->assertDatabaseCount('journals',1);
        $this->assertTrue($s->qaPostCompletedProduction(...$postArgs)['replayed']);
        $this->assertDatabaseCount('journals',1);
        config(['finai.synthetic_ledger_reports_enabled'=>true]);
        $reader=$this->actor($company,'execution-ledger-reader',['ledger.read','projects.read','inventory.read']);
        $readArgs=[$company->id,$reader->id,$ref];
        $proof=$s->qaReadPostedProduction(...$readArgs);
        $this->assertTrue($proof['readOnly']);$this->assertFalse($proof['postingAllowed']);
        $this->assertSame($posted['events'],$proof['events']);
        $overview=$s->qaProductionLedgerEvidence(...$readArgs);
        $this->assertSame('posted',$overview['status']);
        $fixture=json_decode(file_get_contents(base_path('../tests/fixtures/r82-production-review.json')),true,32,JSON_THROW_ON_ERROR);
        $this->assertSame($fixture['expectedJournalCents'],$overview['originalDebitCents']);
        $this->assertSame($fixture['expectedMaterialCents']*1000000,$c['materialValue']);
        $this->assertSame($fixture['expectedOutputCents']*1000000,$c['actualValue']);
        $this->assertSame($fixture['goodPieces']*10000,$c['outputAfter']['quantity']);
        $this->assertSame(30200,$overview['originalDebitCents']);
        $this->assertSame(0,$overview['compensationDebitCents']);
        $this->assertNull($overview['compensation']);
        config(['finai.synthetic_commercial_chain_enabled'=>true]);
        $url='/api/companies/'.$company->id.'/demo/production-ledger/'.$ref;
        // Match the stateful origin used by the other isolated HTTP fixtures.
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($reader,'web')->withSession(['active_company_id'=>$company->id]);
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control','no-store, private')->assertJsonPath('data',$overview);
        $this->getJson($url.'?confirmed=1')->assertUnprocessable();
        $this->postJson($url,['confirmed'=>true])->assertStatus(405);
        $this->withSession(['active_company_id'=>$other->id])->getJson($url)->assertForbidden();
        $this->withSession(['active_company_id'=>$company->id]);
        $this->denied(fn()=>$s->qaReadPostedProduction($company->id,$reader->id,'SYN-VAL-WO-302'));
        $this->denied(fn()=>$s->qaReadPostedProduction($other->id,$reader->id,$ref));
        $reports=app(\App\Application\Accounting\SyntheticLedgerReports::class);
        $reportArgs=[$company->id,$reader->id,$year,'2026-12-01','2026-12-31'];
        $report=$reports->preview(...$reportArgs);
        $this->assertSame(30200,$report['totals']['periodDebitCents']);
        $this->assertSame(30200,$report['totals']['periodCreditCents']);
        $this->assertSame(0,$report['balanceSheetControl']['differenceCents']);
        $this->assertSame($posted['events'][0]['sourceEventId'],$report['journalHistory'][0]['productionEvidence']['sourceEventId']);
        $card=$reports->accountCard(...[...$reportArgs,$mapping['work_in_progress'],$report['snapshot']]);
        $this->assertSame(15100,$card['account']['periodDebitCents']);
        $this->assertSame(15100,$card['account']['periodCreditCents']);
        $this->assertSame(0,$card['account']['closingDebitCents']);
        $this->assertSame($report,$reports->preview(...$reportArgs));
        $this->assertDatabaseCount('journals',1);
        $reversalReviewer=$this->actor($company,'execution-reversal-reviewer',
            ['ledger.read','ledger.post','projects.read','projects.approve','inventory.read']);
        $inverseArgs=[$company->id,$reversalReviewer->id,$ref,'2026-12-10'];
        $inverse=$s->qaProductionReversalPreview(...$inverseArgs);
        $this->assertSame(30200,$inverse['totalDebitCents']);
        $this->assertSame(30200,$inverse['totalCreditCents']);
        $this->assertSame($jid,$inverse['events'][0]['originalJournalId']);
        $this->assertFalse($inverse['stockInverseVerified']);$this->assertFalse($inverse['postingAllowed']);
        foreach ($dated['events'][0]['lines'] as $i=>$l) {
            $this->assertSame($l['accountId'],$inverse['events'][0]['lines'][$i]['accountId']);
            $this->assertSame($l['debitCents'],$inverse['events'][0]['lines'][$i]['creditCents']);
            $this->assertSame($l['creditCents'],$inverse['events'][0]['lines'][$i]['debitCents']);
        }
        $this->assertSame($inverse,$s->qaProductionReversalPreview(...$inverseArgs));
        $stockReviewer=$this->actor($company,'execution-stock-inverse-reviewer',
            ['ledger.read','ledger.post','projects.read','projects.approve','inventory.read','inventory.write']);
        $stockArgs=[$company->id,$stockReviewer->id,$ref,'2026-12-10'];
        $combined=$s->qaCompletedProductionStockInversePreview(...$stockArgs);
        $this->assertTrue($combined['stockInverseFeasibilityVerified']);
        $this->assertFalse($combined['postingAllowed']);
        $this->assertFalse($combined['stockChanged']);
        $this->assertSame($inverse,$combined['financialInverse']);
        $this->assertSame([80000,20000,-30000],array_column($combined['positions'],'quantityDelta'));
        $this->assertSame(11600000000,$combined['materialRestoredValue']);
        $this->assertSame(15100000000,$combined['finishedGoodsRemovedValue']);
        $this->assertSame(-3500000000,$combined['netStockValueDelta']);
        $this->assertSame($combined,$s->qaCompletedProductionStockInversePreview(...$stockArgs));
        $this->denied(fn()=>$s->qaCompletedProductionStockInversePreview(...$inverseArgs));
        $this->assertSame(15100000000,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['value']);
        $this->assertDatabaseCount('journals',1);
        $applyArgs=[...$stockArgs,$combined['snapshot']];
        $bad=$applyArgs;$bad[4]=str_repeat('0',64);
        $this->denied(fn()=>$s->qaApplyCompletedProductionCompensation(...$bad));
        $this->assertDatabaseCount('journals',1);
        // Force a late failure after journal and stock writes, then prove rollback.
        DB::unprepared("CREATE TRIGGER qa_compensation_abort BEFORE INSERT ON audit_logs
            WHEN NEW.event_type='synthetic_production.compensation_posted'
            BEGIN SELECT RAISE(ABORT,'synthetic rollback fixture'); END");
        try {
            try {$s->qaApplyCompletedProductionCompensation(...$applyArgs);$this->fail('Expected late failure');}
            catch (\Illuminate\Database\QueryException $e) {$this->assertStringContainsString('synthetic rollback fixture',$e->getMessage());}
        } finally {DB::unprepared('DROP TRIGGER qa_compensation_abort');}
        $this->assertDatabaseCount('journals',1);
        $this->assertSame($combined,$s->qaCompletedProductionStockInversePreview(...$stockArgs));
        // Isolated savepoint preserves the original fixture for later R80 checks.
        DB::beginTransaction();
        try {
            $comp=$s->qaApplyCompletedProductionCompensation(...$applyArgs);
            $this->assertTrue($comp['qaPosted']);$this->assertTrue($comp['stockChanged']);
            $this->assertFalse($comp['realPostingAllowed']);
            $this->assertDatabaseCount('journals',2);
            $this->assertDatabaseHas('journals',['id'=>$jid,'status'=>'posted']);
            $this->assertDatabaseHas('journals',['id'=>$comp['journalId'],'number'=>'SYN-PROD-COMP-301','status'=>'posted']);
            $this->assertSame(100000,$s->qaReadPosition($company->id,$writer->id,$a,$warehouse,$location)['quantity']);
            $this->assertSame(50000,$s->qaReadPosition($company->id,$writer->id,$b,$warehouse,$location)['quantity']);
            $this->assertSame(0,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['value']);
            $this->assertSame($proof,$s->qaReadPostedProduction(...$readArgs));
            $this->assertSame($comp['journalId'],$s->qaReadProductionCompensation(...$readArgs)['journalId']);
            $this->assertSame('SYN-WH-1',$combined['positions'][0]['current']['warehouseCode']);
            $this->assertSame('SYN-LOC-1',$combined['positions'][0]['current']['locationCode']);
            DB::table('warehouse_locations')->where('id',$location)->update(['code'=>'SYN-LOC-99']);
            $this->denied(fn()=>$s->qaReadProductionCompensation(...$readArgs));
            DB::table('warehouse_locations')->where('id',$location)->update(['code'=>'SYN-LOC-1']);
            $this->assertSame($comp['journalId'],$s->qaReadProductionCompensation(...$readArgs)['journalId']);
            $view=$s->qaProductionLedgerEvidence(...$readArgs);
            $this->assertSame('compensated',$view['status']);
            $this->assertSame($comp['journalId'],$view['compensation']['journalId']);
            $this->assertSame(30200,$view['compensationDebitCents']);
            $this->assertSame([0,0,0,0,0],array_column($view['rows'],'netCents'));
            $this->getJson($url)->assertOk()->assertJsonPath('data',$view);
            $after=$reports->preview(...$reportArgs);
            $this->assertSame(60400,$after['totals']['periodDebitCents']);
            $this->assertSame(60400,$after['totals']['periodCreditCents']);
            $this->assertSame(0,$after['totals']['closingDebitCents']);
            $this->assertSame(0,$after['totals']['closingCreditCents']);
            $this->denied(fn()=>$s->qaApplyCompletedProductionCompensation(...$applyArgs));
            $this->denied(fn()=>$s->qaPostCompletedProduction(...$postArgs));
            $this->assertDatabaseCount('journals',2);
            $this->denied(fn()=>app(\App\Application\Accounting\ReverseJournal::class)->execute($comp['journalId'],$poster->id,'SYN-GL-REV-302','2026-12-10'));
            DB::table('audit_logs')->where('company_id',$company->id)->where('entity_type','synthetic_production_compensation')
                ->where('entity_id',$ref)->update(['event_type'=>'synthetic_production.invalid']);
            $this->denied(fn()=>$reports->preview(...$reportArgs));
        } finally {DB::rollBack();}
        $this->assertDatabaseCount('journals',1);
        $this->assertSame($combined,$s->qaCompletedProductionStockInversePreview(...$stockArgs));
        $args[4]=1;$args[10]='SYN-VAL-WO-302';
        $p2=$s->qaProductionOrder(...[...$args,'preview']);$ap=$args;$ap[1]=$approver->id;
        $s->qaProductionOrder(...[...$ap,'approve',$p2['snapshot']]);$s->qaProductionOrder(...[...$args,'plan',$p2['snapshot']]);
        $res=[$company->id,$writer->id,$args[10],$p2['snapshot']];
        $s->qaProductionReservation(...[...$res,'reserve']);
        $this->assertSame('production_released',$s->qaProductionReservation(...[...$res,'release'])['status']);
        $this->assertSame(20000,$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location)['available']);
        // Reservation/release increments position versions even when values match.
        $this->denied(fn()=>$s->qaCompletedProductionStockInversePreview(...$stockArgs));
        $this->denied(fn()=>$s->qaApplyCompletedProductionCompensation(...$applyArgs));
        $this->assertSame($inverse,$s->qaProductionReversalPreview(...$inverseArgs));
        $this->denied(fn()=>$s->qaProductionReversalPreview($company->id,$reader->id,$ref,'2026-12-10'));
        $this->denied(fn()=>$s->qaProductionReversalPreview($company->id,$reversalReviewer->id,$ref,'2026-12-02'));
        $this->assertDatabaseCount('journals',1);
        // Retired accounts remain valid historical identities, not posting targets.
        DB::table('accounts')->where('id',$mapping['finished_goods'])->update(['active'=>false,'postable'=>false]);
        $this->assertSame($proof,$s->qaReadPostedProduction(...$readArgs));
        $this->assertSame($report,$reports->preview(...$reportArgs));
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$postArgs));
        $this->denied(fn()=>$s->qaProductionReversalPreview(...$inverseArgs));
        DB::table('accounts')->where('id',$mapping['finished_goods'])->update(['type'=>'synthetic_wip']);
        $this->denied(fn()=>$s->qaReadPostedProduction(...$readArgs));
        $this->denied(fn()=>$reports->preview(...$reportArgs));
        DB::table('accounts')->where('id',$mapping['finished_goods'])->update(['active'=>true,'postable'=>true,'type'=>'synthetic_inventory']);
        // Current poster privileges are not a condition of historical evidence.
        DB::table('company_user')->where('company_id',$company->id)->where('user_id',$poster->id)->update(['status'=>'inactive']);
        $this->assertSame($proof,$s->qaReadPostedProduction(...$readArgs));
        $this->assertSame($report,$reports->preview(...$reportArgs));
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$postArgs));
        $this->denied(fn()=>$s->qaProductionMappedJournalPreview(...[...array_slice($postArgs,0,7),true]));
        DB::table('company_user')->where('company_id',$company->id)->where('user_id',$poster->id)->update(['status'=>'active']);
        // Real lock action creates its audit; reports must not reopen the period.
        app(\App\Application\Accounting\LockAccountingPeriod::class)->execute($period,$poster->id);
        $this->assertSame($proof,$s->qaReadPostedProduction(...$readArgs));
        $this->assertSame($report,$reports->preview(...$reportArgs));
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$postArgs));
        $this->assertDatabaseHas('accounting_periods',['id'=>$period,'status'=>'locked']);
        $this->denied(fn()=>$s->qaProductionReversalPreview(...$inverseArgs));
        $lockAudit=DB::table('audit_logs')->where('company_id',$company->id)->where('entity_type','accounting_period')
            ->where('entity_id',(string)$period)->where('event_type','accounting_period.locked')->first();
        DB::table('audit_logs')->where('id',$lockAudit->id)->update(['event_type'=>'accounting_period.invalid']);
        $this->denied(fn()=>$s->qaReadPostedProduction(...$readArgs));
        $this->denied(fn()=>$reports->preview(...$reportArgs));
        DB::table('audit_logs')->where('id',$lockAudit->id)->update(['event_type'=>$lockAudit->event_type]);
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'closed']);
        DB::table('fiscal_years')->where('id',$year)->update(['status'=>'closed']);
        $this->assertSame($report,$reports->preview(...$reportArgs));
        $this->assertSame($proof,$s->qaReadPostedProduction(...$readArgs));
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$postArgs));
        $this->assertDatabaseCount('journals',1);
        // Restore test fixture for subsequent independent tamper checks.
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'open','locked_at'=>null,'locked_by'=>null]);
        DB::table('fiscal_years')->where('id',$year)->update(['status'=>'open']);
        $audit=DB::table('audit_logs')->where('company_id',$company->id)->where('entity_type','synthetic_production_ledger')->first();
        DB::table('audit_logs')->where('id',$audit->id)->update(['event_type'=>'synthetic_production.invalid']);
        $this->denied(fn()=>$s->qaReadPostedProduction(...$readArgs));
        $this->denied(fn()=>$reports->preview(...$reportArgs));
        DB::table('audit_logs')->where('id',$audit->id)->update(['event_type'=>$audit->event_type]);
        $this->assertDatabaseCount('journals',1);
        $this->denied(fn()=>app(\App\Application\Accounting\ReverseJournal::class)->execute($jid,$poster->id,'SYN-GL-REV-301','2026-12-10'));
        DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->update(['debit'=>0]);
        $this->denied(fn()=>$s->qaPostCompletedProduction(...$postArgs));
        $this->denied(fn()=>$s->qaReadPostedProduction(...$readArgs));
        $this->denied(fn()=>$reports->preview(...$reportArgs));
        $this->assertDatabaseCount('journals',1);
        $this->assertDatabaseCount('inventory_movements',0);
    }

    public function test_staged_production_carries_exact_wip_and_protects_remaining_reservations(): void
    {
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic staged production','active'=>true]);
        $other=Company::create(['name'=>'Synthetic other staged production','active'=>true]);
        $writer=$this->actor($company,'stage-writer',['projects.write','projects.read','inventory.read','inventory.write',\App\Domain\Identity\Permission::LedgerPost->value]);
        $approver=$this->actor($company,'stage-approver',['projects.approve','inventory.read']);
        $outsider=$this->actor($other,'stage-outsider',['projects.write','projects.read','inventory.read','inventory.write']);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $products=[];
        foreach ([1,2,3] as $i) $products[]=DB::table('products')->insertGetId(['company_id'=>$company->id,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-'.$i,'name'=>'Synthetic inventory product','track_inventory'=>true]);
        [$a,$b,$output]=$products;
        $warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$company->id,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $location=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$warehouse,'code'=>'SYN-LOC-1']);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$company->id,'default_mode'=>'direct',
            'overrides'=>json_encode(['production_order'=>'approval_required']),'version'=>1]);
        $s=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $s->qaDefineBom($company->id,$writer->id,$output,1,[['product'=>$a,'perUnit'=>20000],['product'=>$b,'perUnit'=>5000]]);
        foreach ([[$a,100000,125000,'401'],[$b,50000,80000,'402']] as [$product,$qty,$cost,$ref]) {
            $r=[$company->id,$writer->id,$product,'receipt',$warehouse,$location,$qty,$cost,null,null,'SYN-VAL-'.$ref];
            $p=$s->qaPreview(...$r);$s->qaApply(...[...$r,$p['snapshot']]);
        }
        $map=array_fill(0,2,['warehouse'=>$warehouse,'location'=>$location]);
        $args=[$company->id,$writer->id,$output,1,4,$warehouse,$location,$map,2000,1000,'SYN-VAL-WO-401'];
        $p=$s->qaProductionOrder(...[...$args,'preview']);$ap=$args;$ap[1]=$approver->id;
        $s->qaProductionOrder(...[...$ap,'approve',$p['snapshot']]);$s->qaProductionOrder(...[...$args,'plan',$p['snapshot']]);
        $ref=$args[10];$s->qaProductionReservation($company->id,$writer->id,$ref,$p['snapshot'],'reserve');
        $resource=fn($code)=>['code'=>$code,'shifts'=>[['start'=>480,'end'=>960]]];
        $day=['date'=>'2026-12-03','machines'=>[$resource('SYN-M-1')],'centers'=>[$resource('SYN-WC-1')],
            'operations'=>[['reference'=>'SYN-OP-401','order'=>$ref,'machine'=>'SYN-M-1','center'=>'SYN-WC-1','start'=>480,'end'=>600]]];
        $this->assertNull($s->qaReadCapacityCalendar($company->id,$writer->id));
        $this->denied(fn()=>$s->qaCapacityCalendar($other->id,$outsider->id,[$day],'preview'));
        $this->denied(fn()=>$s->qaCapacityCalendar($company->id,$approver->id,[$day],'preview'));
        $cal=$s->qaCapacityCalendar($company->id,$writer->id,[$day],'preview');
        $this->assertSame('production_reserved',$cal['orders'][$ref]['status']);
        $this->assertFalse($cal['booked']);
        $s->qaCapacityCalendar($company->id,$writer->id,[$day],'save',null,$cal['snapshot']);
        $this->assertTrue($s->qaCapacityCalendar($company->id,$writer->id,[$day],'save',null,$cal['snapshot'])['replayed']);
        $this->assertNull($s->qaReadCapacityCalendar($other->id,$outsider->id));
        $this->assertSame($cal['snapshot'],$s->qaReadCapacityCalendar($company->id,$writer->id)['snapshot']);
        $day['operations'][0]['start']=600;$day['operations'][0]['end']=720;
        $next=$s->qaCapacityCalendar($company->id,$writer->id,[$day],'preview',$cal['snapshot']);
        $this->denied(fn()=>$s->qaCapacityCalendar($company->id,$writer->id,[$day],'save',$cal['snapshot'],$cal['snapshot']));
        $s->qaCapacityCalendar($company->id,$writer->id,[$day],'save',$cal['snapshot'],$next['snapshot']);
        $this->assertSame('capacity_archived',$s->qaReadCapacityCalendar($company->id,$writer->id,1)['status']);
        $this->assertSame($next['snapshot'],$s->qaReadCapacityCalendar($company->id,$writer->id)['snapshot']);
        $this->denied(fn()=>$s->qaCapacityCalendar($company->id,$writer->id,[$day],'preview',$cal['snapshot']));
        $centers=[['code'=>'SYN-WC-1','active'=>true],['code'=>'SYN-WC-2','active'=>true]];
        $machines=[['code'=>'SYN-M-1','center'=>'SYN-WC-1','active'=>true,'rateCentsPerMinute'=>80]];
        $this->assertNull($s->qaReadResourceCatalog($company->id,$writer->id));
        $this->denied(fn()=>$s->qaResourceCatalog($company->id,$approver->id,$centers,$machines,'preview'));
        $bad=$machines;$bad[0]['center']='SYN-WC-9';
        $this->denied(fn()=>$s->qaResourceCatalog($company->id,$writer->id,$centers,$bad,'preview'));
        foreach ([-1,80.5,100001,null] as $invalidRate) {
            $bad=$machines;$bad[0]['rateCentsPerMinute']=$invalidRate;
            $this->denied(fn()=>$s->qaResourceCatalog($company->id,$writer->id,$centers,$bad,'preview'));
        }
        $rc=$s->qaResourceCatalog($company->id,$writer->id,$centers,$machines,'preview');
        $s->qaResourceCatalog($company->id,$writer->id,$centers,$machines,'save',null,$rc['snapshot']);
        $this->assertTrue($s->qaResourceCatalog($company->id,$writer->id,$centers,$machines,'save',null,$rc['snapshot'])['replayed']);
        $this->assertNull($s->qaReadResourceCatalog($other->id,$outsider->id));
        $dash=$s->qaProductionDashboard($company->id,$writer->id);
        $this->assertTrue($dash['resourceRevisionChanged']);
        $this->assertNull($s->qaProductionDashboard($other->id,$outsider->id));
        $badDay=$day;$badDay['centers']=[$resource('SYN-WC-2')];$badDay['operations'][0]['center']='SYN-WC-2';
        $this->denied(fn()=>$s->qaCapacityCalendar($company->id,$writer->id,[$badDay],'preview',$next['snapshot']));
        $bound=$s->qaCapacityCalendar($company->id,$writer->id,[$day],'preview',$next['snapshot']);
        $this->assertSame($rc['snapshot'],$bound['resourceSnapshot']);
        $s->qaCapacityCalendar($company->id,$writer->id,[$day],'save',$next['snapshot'],$bound['snapshot']);
        $dash=$s->qaProductionDashboard($company->id,$writer->id);
        $this->assertFalse($dash['resourceRevisionChanged']);$this->assertFalse($dash['actualTelemetry']);
        $this->assertSame(2500,$dash['projection']['totals']['machine']['utilizationBasisPoints']);
        $this->assertSame(1,$dash['projection']['operationCount']);
        $this->assertSame($ref,$dash['projection']['ganttRows'][0]['operations'][0]['order']);
        $this->assertFalse($dash['orders'][0]['sourceChanged']);
        // Maintenance windows must not overlap a saved production operation.
        $mt=[['reference'=>'SYN-MT-1','machine'=>'SYN-M-1','date'=>'2026-12-03','start'=>780,'end'=>840,'kind'=>'preventive']];
        $this->assertNull($s->qaReadMaintenancePlan($company->id,$writer->id));
        $bad=$mt;$bad[0]['start']=660;
        $this->denied(fn()=>$s->qaMaintenancePlan($company->id,$writer->id,$bad,'preview'));
        $bad=$mt;$bad[0]['date']='2026-02-30';
        $this->denied(fn()=>$s->qaMaintenancePlan($company->id,$writer->id,$bad,'preview'));
        $this->denied(fn()=>$s->qaMaintenancePlan($company->id,$approver->id,$mt,'preview'));
        $mp=$s->qaMaintenancePlan($company->id,$writer->id,$mt,'preview');
        $s->qaMaintenancePlan($company->id,$writer->id,$mt,'save',null,$mp['snapshot']);
        $this->assertTrue($s->qaMaintenancePlan($company->id,$writer->id,$mt,'save',null,$mp['snapshot'])['replayed']);
        $this->assertNull($s->qaReadMaintenancePlan($other->id,$outsider->id));
        $adjusted=$s->qaCapacityCalendar($company->id,$writer->id,[$day],'preview',$bound['snapshot']);
        $this->assertSame($mp['snapshot'],$adjusted['maintenanceSnapshot']);
        foreach ($adjusted['netCapacity']['resources'] as $net) {
            $this->assertSame(480,$net['grossMinutes']);$this->assertSame(60,$net['maintenanceMinutes']);
            $this->assertSame(420,$net['netMinutes']);$this->assertSame(300,$net['freeMinutes']);
            $this->assertSame(2857,$net['utilizationBasisPoints']);
        }
        $this->assertSame(480,$adjusted['calendar']['resources'][0]['capacityMinutes']);

        $conflict=$day;$conflict['operations'][0]['start']=780;$conflict['operations'][0]['end']=900;
        $this->denied(fn()=>$s->qaCapacityCalendar($company->id,$writer->id,[$conflict],'preview',$bound['snapshot']));
        $empty=$s->qaProductionPerformance($company->id,$writer->id,'2026-12-03');
        $this->assertSame(0,$empty['recorded']);$this->assertSame(1,$empty['unrecorded']);
        $this->assertNull($empty['runningShareBasisPoints']);$this->assertTrue($empty['maintenanceRevisionChanged']);
        $operation='SYN-OP-401';
        $this->assertNull($s->qaReadProductionExecution($company->id,$writer->id,3,$operation));
        $this->assertNull($s->qaReadProductionExecution($other->id,$outsider->id,3,$operation));
        $this->denied(fn()=>$s->qaProductionExecution($other->id,$outsider->id,$operation,100,30,'maintenance','preview'));
        $this->denied(fn()=>$s->qaProductionExecution($company->id,$approver->id,$operation,100,30,'maintenance','preview'));
        $this->denied(fn()=>$s->qaProductionExecution($company->id,$writer->id,$operation,100,30,'','preview'));
        $ex=$s->qaProductionExecution($company->id,$writer->id,$operation,100,30,'maintenance','preview');
        $this->assertSame(120,$ex['plannedMinutes']);$this->assertSame(10,$ex['timeVarianceMinutes']);
        $this->assertSame(800,$ex['costVarianceCents']);
        $this->assertSame(9600,$ex['plannedCostCents']);$this->assertSame(10400,$ex['executionCostCents']);
        $this->assertSame('synthetic_catalog',$ex['rateSource']);$this->assertSame($rc['snapshot'],$ex['resourceSnapshot']);
        $this->denied(fn()=>$s->qaProductionExecution($company->id,$writer->id,$operation,100,30,'maintenance','save',null,str_repeat('0',64)));
        $s->qaProductionExecution($company->id,$writer->id,$operation,100,30,'maintenance','save',null,$ex['snapshot']);
        $this->assertTrue($s->qaProductionExecution($company->id,$writer->id,$operation,100,30,'maintenance','save',null,$ex['snapshot'])['replayed']);
        $this->denied(fn()=>$s->qaProductionExecution($company->id,$writer->id,$operation,110,0,'','preview'));
        $ex2=$s->qaProductionExecution($company->id,$writer->id,$operation,110,0,'','preview',$ex['snapshot']);
        $s->qaProductionExecution($company->id,$writer->id,$operation,110,0,'','save',$ex['snapshot'],$ex2['snapshot']);
        $this->assertSame(-800,$s->qaReadProductionExecution($company->id,$writer->id,3,$operation)['costVarianceCents']);
        $perf=$s->qaProductionPerformance($company->id,$writer->id,'2026-12-03');
        $this->assertSame(1,$perf['recorded']);$this->assertSame(0,$perf['unrecorded']);
        $this->assertSame(10000,$perf['coverageBasisPoints']);$this->assertSame(10000,$perf['runningShareBasisPoints']);
        $this->assertSame(110,$perf['totals']['runningMinutes']);$this->assertSame(-800,$perf['totals']['costVarianceCents']);
        $this->assertSame(0,$perf['downtimeByReason']['maintenance']);
        $this->assertNull($s->qaProductionPerformance($other->id,$outsider->id,'2026-12-03'));
        $clear=$s->qaMaintenancePlan($company->id,$writer->id,[],'preview',$mp['snapshot']);
        $s->qaMaintenancePlan($company->id,$writer->id,[],'save',$mp['snapshot'],$clear['snapshot']);
        $this->assertSame('maintenance_archived',$s->qaReadMaintenancePlan($company->id,$writer->id,1)['status']);
        $this->assertSame([],$s->qaReadMaintenancePlan($company->id,$writer->id)['input']['entries']);
        $this->assertSame($ex['snapshot'],$s->qaReadProductionExecution($company->id,$writer->id,3,$operation,1)['snapshot']);
        $machines[0]['rateCentsPerMinute']=120;
        $machines[0]['active']=false;
        $rc2=$s->qaResourceCatalog($company->id,$writer->id,$centers,$machines,'preview',$rc['snapshot']);
        $s->qaResourceCatalog($company->id,$writer->id,$centers,$machines,'save',$rc['snapshot'],$rc2['snapshot']);
        $this->assertSame('resource_archived',$s->qaReadResourceCatalog($company->id,$writer->id,1)['status']);
        $this->assertTrue($s->qaProductionDashboard($company->id,$writer->id)['resourceRevisionChanged']);
        $this->denied(fn()=>$s->qaProductionExecution($company->id,$writer->id,$operation,100,0,'','preview',$ex2['snapshot']));
        $this->assertSame($ex2['snapshot'],$s->qaReadProductionExecution($company->id,$writer->id,3,$operation)['snapshot']);
        $this->assertSame(80,$s->qaReadProductionExecution($company->id,$writer->id,3,$operation)['rateCentsPerMinute']);
        $this->denied(fn()=>$s->qaCapacityCalendar($company->id,$writer->id,[$day],'preview',$bound['snapshot']));
        $first=[$company->id,$writer->id,$ref,1,2,0,[40000,10000],1000,500];
        $future=$first;$future[3]=2;
        $this->denied(fn()=>$s->qaProductionStage(...[...$future,'preview']));
        $preview=$s->qaProductionStage(...[...$first,'preview']);
        $this->assertSame(7300000000,$preview['wipAfter']);
        $this->assertFalse($preview['final']);$this->assertNull($preview['outputAfter']);
        $this->denied(fn()=>$s->qaProductionStage(...[...$first,'apply',$preview['snapshot']]));
        $ap=$first;$ap[1]=$approver->id;
        $s->qaProductionStage(...[...$ap,'approve',$preview['snapshot']]);
        // Change the position version while returning quantity and value to the original state.
        foreach ([['receipt',125000,'404'],['issue',null,'405']] as [$kind,$cost,$changeRef]) {
            $r=[$company->id,$writer->id,$a,$kind,$warehouse,$location,10000,$cost,null,null,'SYN-VAL-'.$changeRef];
            $change=$s->qaPreview(...$r);$s->qaApply(...[...$r,$change['snapshot']]);
        }
        $oldSnapshot=$preview['snapshot'];
        $this->denied(fn()=>$s->qaProductionStage(...[...$first,'apply',$oldSnapshot]));
        $this->denied(fn()=>$s->qaCancelProductionStageApproval($company->id,$writer->id,$ref,1,$oldSnapshot));
        $this->denied(fn()=>$s->qaCancelProductionStageApproval($company->id,$outsider->id,$ref,1,$oldSnapshot));
        $this->denied(fn()=>$s->qaCancelProductionStageApproval($company->id,$approver->id,$ref,1,str_repeat('0',64)));
        $cancel=$s->qaCancelProductionStageApproval($company->id,$approver->id,$ref,1,$oldSnapshot);
        $this->assertSame(2,$cancel['nextAttempt']);$this->assertTrue($cancel['retryAvailable']);
        $this->assertDatabaseHas('qa_valuation_operations',['company_id'=>$company->id,'reference'=>'SYN-VAL-PS-401-1',
            'snapshot'=>$oldSnapshot,'status'=>'cancelled']);
        $this->denied(fn()=>$s->qaCancelProductionStageApproval($company->id,$approver->id,$ref,1,$oldSnapshot));
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame(0,$progress['wipValue']);$this->assertSame(2,$progress['nextAttempt']);
        $this->assertFalse($progress['pendingApproval']);
        $preview=$s->qaProductionStage(...[...$first,'preview']);
        $this->assertNotSame($oldSnapshot,$preview['snapshot']);
        $this->assertSame(2,$preview['input']['attempt']);
        $this->denied(fn()=>$s->qaProductionStage(...[...$ap,'approve',$oldSnapshot]));
        $s->qaProductionStage(...[...$ap,'approve',$preview['snapshot']]);
        $this->denied(fn()=>$s->qaProductionStage(...[...$first,'apply',$oldSnapshot]));
        $this->denied(fn()=>$s->qaProductionReservation($company->id,$writer->id,$ref,$p['snapshot'],'release'));
        $this->denied(fn()=>$s->qaProductionComplete($company->id,$writer->id,$ref,4,0,2000,1000,'preview'));
        $s->qaProductionStage(...[...$first,'apply',$preview['snapshot']]);
        $this->assertTrue($s->qaProductionStage(...[...$first,'apply',$preview['snapshot']])['replayed']);
        $v=$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location);
        $this->assertSame(60000,$v['quantity']);$this->assertSame(40000,$v['reserved']);$this->assertSame(20000,$v['available']);
        $this->assertSame(0,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['quantity']);
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame(7300000000,$progress['wipValue']);$this->assertSame(2,$progress['remainingUnits']);
        $this->assertSame([40000,10000],$progress['consumed']);
        $this->denied(fn()=>$s->qaProductionProgress($company->id,$outsider->id,$ref));
        $this->denied(fn()=>$s->qaPreview($company->id,$writer->id,$a,'issue',$warehouse,$location,30000,null,null,null,'SYN-VAL-403'));
        $second=[$company->id,$writer->id,$ref,2,1,1,[30000,10000],1500,500];
        $tooMuch=$second;$tooMuch[6]=[40001,10000];
        $this->denied(fn()=>$s->qaProductionStage(...[...$tooMuch,'preview']));
        $end=$s->qaProductionStage(...[...$second,'preview']);
        $this->assertTrue($end['final']);$this->assertSame(0,$end['wipAfter']);
        $this->assertSame(13850000000,$end['cumulativeValue']);
        $this->assertSame([-10000,0],$end['materialQuantityVariance']);
        $this->assertSame(-750000000,$end['costVariance']);
        $this->assertSame(30000,$end['outputAfter']['quantity']);
        $ap=$second;$ap[1]=$approver->id;$s->qaProductionStage(...[...$ap,'approve',$end['snapshot']]);
        $s->qaProductionStage(...[...$second,'apply',$end['snapshot']]);
        $this->assertTrue($s->qaProductionStage(...[...$second,'apply',$end['snapshot']])['replayed']);
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame('production_completed',$progress['status']);$this->assertSame(0,$progress['wipValue']);
        $this->assertSame(3,$progress['good']);$this->assertSame(1,$progress['scrap']);
        $this->assertSame(0,$progress['remainingUnits']);
        $v=$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location);
        $this->assertSame(30000,$v['available']);$this->assertSame(0,$v['reserved']);
        $this->assertSame(13850000000,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['value']);
        $dash=$s->qaProductionDashboard($company->id,$writer->id);
        $this->assertTrue($dash['orders'][0]['sourceChanged']);
        $this->assertSame(3,$dash['orders'][0]['stagedGoodUnits']);
        $this->assertSame(1,$dash['orders'][0]['stagedScrapUnits']);

        // A direct-policy order still needs a distinct approver for above-norm material.
        DB::table('company_document_approval_policies')->where('company_id',$company->id)->update([
            'overrides'=>json_encode(['production_order'=>'direct']),'version'=>2]);
        $dual=$this->actor($company,'excess-dual',['projects.write','projects.approve','projects.read','inventory.read','inventory.write']);
        $r=[$company->id,$writer->id,$a,'receipt',$warehouse,$location,40000,125000,null,null,'SYN-VAL-406'];
        $receipt=$s->qaPreview(...$r);$s->qaApply(...[...$r,$receipt['snapshot']]);
        foreach ([[2,'402'],[1,'403']] as [$units,$suffix]) {
            $order=[$company->id,$writer->id,$output,1,$units,$warehouse,$location,$map,0,0,'SYN-VAL-WO-'.$suffix];
            $planned=$s->qaProductionOrder(...[...$order,'preview']);
            $this->assertFalse($planned['requiresApproval']);
            $s->qaProductionOrder(...[...$order,'plan',$planned['snapshot']]);
            $s->qaProductionReservation($company->id,$writer->id,$order[10],$planned['snapshot'],'reserve');
        }
        $ref='SYN-VAL-WO-402';
        $supplier=$this->partner($company);
        $qualityArgs=[$company->id,$approver->id,$ref,$supplier,350];
        $q=$s->qaConfigureProductionQuality(...[...$qualityArgs,'preview']);
        $this->denied(fn()=>$s->qaConfigureProductionQuality(...[...$qualityArgs,'save',str_repeat('0',64)]));
        $s->qaConfigureProductionQuality(...[...$qualityArgs,'save',$q['snapshot']]);
        $this->denied(fn()=>$s->qaProductionComplete($company->id,$writer->id,$ref,2,0,0,0,'preview'));
        $first=[$company->id,$writer->id,$ref,1,1,0,[50000,5000],0,0];
        $this->denied(fn()=>$s->qaProductionStage(...[...$first,'preview']));
        $tooMuch=$first;$tooMuch[6]=[50001,5000];
        $this->denied(fn()=>$s->qaProductionStage(...[...$tooMuch,'preview',null,true]));
        $p=$s->qaProductionStage(...[...$first,'preview',null,true]);
        $this->assertSame([10000,0],$p['excessQuantity']);
        $this->assertTrue($p['requiresIndependentExcessApproval']);
        $this->denied(fn()=>$s->qaProductionStage(...[...$first,'apply',$p['snapshot'],true]));
        $approve=$first;$approve[1]=$dual->id;
        $s->qaProductionStage(...[...$approve,'approve',$p['snapshot'],true]);
        $this->denied(fn()=>$s->qaProductionStage(...[...$approve,'apply',$p['snapshot'],true]));
        $s->qaProductionStage(...[...$first,'apply',$p['snapshot'],true]);
        $this->assertTrue($s->qaProductionStage(...[...$first,'apply',$p['snapshot'],true])['replayed']);
        $this->denied(fn()=>$s->qaProductionStage(...[...$first,'apply',$p['snapshot']]));
        $v=$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location);
        $this->assertSame(20000,$v['quantity']);$this->assertSame(20000,$v['reserved']);$this->assertSame(0,$v['available']);
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame(6650000000,$progress['wipValue']);
        $second=[$company->id,$writer->id,$ref,2,1,0,[0,5000],0,0];
        $this->denied(fn()=>$s->qaProductionStage(...[...$second,'preview']));
        $p=$s->qaProductionStage(...[...$second,'preview',null,false,true]);
        $this->assertSame([10000,0],$p['materialQuantityVariance']);
        $this->assertSame(7050000000,$p['cumulativeValue']);
        $this->assertSame(7050000000,$p['wipAfter']);
        $this->assertNull($p['outputAfter']);
        $this->denied(fn()=>$s->qaProductionStage(...[...$second,'apply',$p['snapshot']]));
        $s->qaProductionStage(...[...$second,'apply',$p['snapshot'],false,true]);
        $this->assertTrue($s->qaProductionStage(...[...$second,'apply',$p['snapshot'],false,true])['replayed']);
        $this->assertSame(13850000000,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['value']);
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame('production_receiving',$progress['status']);
        $this->assertSame(7050000000,$progress['pendingOutputValue']);
        $this->assertSame(2,$progress['remainingOutputUnits']);
        $receipt=[$company->id,$writer->id,$ref,1,1];
        $this->denied(fn()=>$s->qaProductionOutputReceipt(...[...$receipt,'preview']));
        $event=function($who,$kind,$accepted) use($company,$s,$ref) {
            $args=[$company->id,$who,$ref,$kind,$accepted];
            $p=$s->qaProductionQualityEvent(...[...$args,'preview']);
            return $s->qaProductionQualityEvent(...[...$args,'save',$p['snapshot']]);
        };
        $this->denied(fn()=>$event($approver->id,'inspection',2));
        $dispatch=$event($writer->id,'dispatch',0);
        $this->assertSame(700,$dispatch['quotedExternalCostCents']);
        $this->assertFalse($dispatch['stockChanged']);
        $this->denied(fn()=>$event($writer->id,'dispatch',0));
        $event($writer->id,'return',0);
        $failed=$event($approver->id,'inspection',1);
        $this->assertFalse($failed['releaseAllowed']);
        $this->denied(fn()=>$s->qaProductionOutputReceipt(...[...$receipt,'preview']));
        $passed=$event($approver->id,'inspection',2);
        $this->assertTrue($passed['releaseAllowed']);
        $this->denied(fn()=>$event($approver->id,'inspection',2));
        $this->denied(fn()=>$s->qaProductionOutputReceipt($company->id,$writer->id,$ref,2,1,'preview'));
        $this->denied(fn()=>$s->qaProductionOutputReceipt($company->id,$writer->id,$ref,1,3,'preview'));
        $this->denied(fn()=>$s->qaProductionOutputReceipt($other->id,$outsider->id,$ref,1,1,'preview'));
        $this->denied(fn()=>$s->qaProductionOutputReceipt($company->id,$approver->id,$ref,1,1,'preview'));
        $preview=$s->qaProductionOutputReceipt(...[...$receipt,'preview']);
        $this->assertSame(3525000000,$preview['allocation']['receiptValue']);
        $this->assertSame($passed['snapshot'],$preview['input']['qualitySnapshot']);
        $this->denied(fn()=>$s->qaProductionOutputReceipt(...[...$receipt,'apply',str_repeat('0',64)]));
        $s->qaProductionOutputReceipt(...[...$receipt,'apply',$preview['snapshot']]);
        $this->assertTrue($s->qaProductionOutputReceipt(...[...$receipt,'apply',$preview['snapshot']])['replayed']);
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame(3525000000,$progress['pendingOutputValue']);
        $journal=$s->qaProductionJournalProjection($company->id,$writer->id,$ref);
        $this->assertSame(7050,$journal['projection']['totalCents']);
        $this->assertSame(3525,$journal['projection']['receivedCents']);
        $this->assertSame(3525,$journal['projection']['wipCents']);
        $this->assertCount(3,$journal['sourceSnapshots']);
        $this->assertSame($journal,$s->qaProductionJournalProjection($company->id,$writer->id,$ref));
        $partialEvents=$s->qaProductionJournalEvents($company->id,$writer->id,$ref);
        $this->assertCount(3,$partialEvents['events']);
        $this->assertSame(3525,$partialEvents['events'][2]['debitCents']);
        $this->assertSame('receipt',$partialEvents['events'][2]['kind']);
        $this->assertSame(3525,$partialEvents['events'][2]['wipCentsAfter']);
        $this->assertSame($partialEvents,$s->qaProductionJournalEvents($company->id,$writer->id,$ref));
        $this->assertSame(1,$progress['remainingOutputUnits']);
        $receipt[3]=2;
        $preview=$s->qaProductionOutputReceipt(...[...$receipt,'preview']);
        $s->qaProductionOutputReceipt(...[...$receipt,'apply',$preview['snapshot']]);
        $progress=$s->qaProductionProgress($company->id,$writer->id,$ref);
        $this->assertSame('production_completed',$progress['status']);
        $this->assertSame(0,$progress['wipValue']);
        $this->assertSame(2,$progress['receivedUnits']);
        $this->denied(fn()=>$s->qaProductionOutputReceipt($company->id,$writer->id,$ref,3,1,'preview'));
        $this->assertSame(20900000000,$s->qaReadPosition($company->id,$writer->id,$output,$warehouse,$location)['value']);
        $settled=$s->qaProductionJournalProjection($company->id,$writer->id,$ref);
        $this->assertSame(7050,$settled['projection']['receivedCents']);
        $this->assertSame(0,$settled['projection']['wipCents']);
        $this->assertCount(4,$settled['sourceSnapshots']);
        $this->assertNotSame($journal['snapshot'],$settled['snapshot']);
        $finalEvents=$s->qaProductionJournalEvents($company->id,$writer->id,$ref);
        $this->assertCount(4,$finalEvents['events']);
        $this->assertSame($partialEvents['events'],array_slice($finalEvents['events'],0,3));
        $this->assertSame($partialEvents['lastEvent'],$finalEvents['events'][3]['previousEvent']);
        $this->assertSame(3525,$finalEvents['events'][3]['debitCents']);
        $this->assertSame(0,$finalEvents['events'][3]['wipCentsAfter']);
        $this->assertSame($settled['projection']['totalDebitCents'],array_sum(array_column($finalEvents['events'],'debitCents')));
        $this->assertSame($settled['projection']['totalCreditCents'],array_sum(array_column($finalEvents['events'],'creditCents')));
        $this->assertCount(4,array_unique(array_column($finalEvents['events'],'eventId')));
        DB::beginTransaction();
        try {
            DB::table('audit_logs')->where('company_id',$company->id)->where('entity_type','synthetic_production_quality')
                ->where('entity_id',$ref)->where('event_type','synthetic_production.return')->update(['event_type'=>'synthetic_production.invalid']);
            $this->denied(fn()=>$s->qaProductionProgress($company->id,$writer->id,$ref));
        } finally {DB::rollBack();}
        $fraction=\App\Domain\Production\ProductionJournalProjection::project(1500000,1,0,2500000,1200000);
        $this->assertSame(3,$fraction['totalCents']);$this->assertSame(1,$fraction['receivedCents']);
        $this->assertSame(2,$fraction['wipCents']);$this->assertSame(-700000,$fraction['wipRoundingResidualValue']);
        $this->assertSame($fraction['totalDebitCents'],$fraction['totalCreditCents']);
        // Two sub-cent stage values round cumulatively, not independently.
        $sources=[
            ['reference'=>'SYN-VAL-PS-900-1','snapshot'=>str_repeat('a',64),'kind'=>'stage',
                'materialValue'=>400000,'laborCents'=>0,'overheadCents'=>0,'totalValue'=>400000,'receivedValue'=>0],
            ['reference'=>'SYN-VAL-PS-900-2','snapshot'=>str_repeat('b',64),'kind'=>'stage',
                'materialValue'=>400000,'laborCents'=>0,'overheadCents'=>0,'totalValue'=>400000,'receivedValue'=>0],
            ['reference'=>'SYN-VAL-PR-900-1','snapshot'=>str_repeat('c',64),'kind'=>'receipt',
                'materialValue'=>0,'laborCents'=>0,'overheadCents'=>0,'totalValue'=>0,'receivedValue'=>800000],
        ];
        $rounded=\App\Domain\Production\ProductionJournalEvents::project($company->id,'SYN-VAL-WO-900',str_repeat('d',64),$sources);
        $this->assertSame([0,1,1],array_column($rounded['events'],'debitCents'));
        $this->assertTrue($rounded['events'][0]['zeroCentEvent']);
        $this->assertSame(0,$rounded['projection']['wipCents']);
        $this->denied(fn()=>\App\Domain\Production\ProductionJournalEvents::project(
            $company->id,'SYN-VAL-WO-900',str_repeat('d',64),[...$sources,$sources[2]]));

        $v=$s->qaAvailability($company->id,$writer->id,$a,$warehouse,$location);
        $this->assertSame(20000,$v['reserved']);$this->assertSame(0,$v['available']);
        foreach (['inventory_balances','inventory_movements','inventory_reservations','journals'] as $table)
            $this->assertDatabaseCount($table,0);
    }

    public function test_crm_source_bound_quote_and_existing_order_chain(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('warehouses')) {
            \Illuminate\Support\Facades\Schema::create('warehouses',function(\Illuminate\Database\Schema\Blueprint $t) {
                $t->id();$t->unsignedBigInteger('company_id');$t->boolean('active')->default(true);
            });
        }
        foreach (['2026_11_14_000023_create_business_units_and_commerce_inbox.php',
            '2026_11_15_000024_create_synthetic_crm_opportunities.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_crm_persistence_enabled'=>true,'finai.synthetic_issued_invoice_policy_enabled'=>true,
            'finai.synthetic_open_item_settlement_enabled'=>true]);
        foreach (['2026_12_04_000001_create_qa_open_item_allocations.php',
            '2026_12_04_000002_create_qa_open_item_reversals.php'] as $m)
            $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/'.$m,'--force'=>true])->assertExitCode(0);
        $c=Company::create(['name'=>'Synthetic CRM chain','active'=>true]);
        $other=Company::create(['name'=>'Synthetic CRM foreign','active'=>true]);
        $actor=$this->actor($c,'crm-chain-writer',['crm.read','crm.write','quotes.write','quotes.read','orders.write','orders.read','invoices.write','ledger.post']);
        $outsider=$this->actor($other,'crm-chain-outsider',['crm.read','crm.write','quotes.write']);
        $partner=$this->partner($c);$foreign=$this->partner($other);
        DB::table('business_units')->insert(['company_id'=>$c->id,'code'=>'PE-01','name'=>'Synthetic business unit','active'=>true]);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c->id,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $crm=app(\App\Application\CRM\SyntheticCrmPipeline::class);
        $chain=app(SyntheticCommercialDocumentChain::class);
        $deal='SYN-CRM-HANDOFF-1';
        $crm->register($c->id,$actor->id,['demoOnly'=>true,'dealId'=>$deal,'unitCode'=>'PE-01','initialStage'=>'qualification','valueCents'=>55000]);
        $this->denied(fn()=>$chain->createFromCrm($c->id,$actor->id,$deal,1,$partner,'2026-11-10','2026-11-30',220));
        $crm->advance($c->id,$actor->id,$deal,1,'discovery');
        $crm->advance($c->id,$actor->id,$deal,2,'proposal');
        $this->denied(fn()=>$chain->createFromCrm($c->id,$actor->id,$deal,2,$partner,'2026-11-10','2026-11-30',220));
        $this->denied(fn()=>$chain->createFromCrm($c->id,$outsider->id,$deal,3,$partner,'2026-11-10','2026-11-30',220));
        $this->denied(fn()=>$chain->createFromCrm($c->id,$actor->id,$deal,3,$foreign,'2026-11-10','2026-11-30',220));
        $this->denied(fn()=>$chain->createDraft($c->id,$actor->id,'quote',$partner,'980000000001','2026-11-10','2026-11-30',
            [['quantity'=>1,'unitCents'=>55000,'taxPermille'=>220]]));
        $this->openCrmQaFile();
        $cases=app(\App\Application\CRM\SyntheticCrmCase::class);
        $this->denied(fn()=>$cases->register($c->id,$actor->id,$deal,$foreign));
        $this->denied(fn()=>$cases->register($c->id,$outsider->id,$deal,$partner));
        $case=$cases->register($c->id,$actor->id,$deal,$partner);
        $this->assertSame(1,$case['revision']);
        $this->assertNull($case['contact']['email']);
        $this->denied(fn()=>$cases->register($c->id,$actor->id,$deal,$partner));
        $activity=$cases->change($c->id,$actor->id,$deal,$case['snapshot'],'activity.add','synthetic_task','2026-11-15');
        $aid=(int)$activity['activities'][0]['id'];
        $this->denied(fn()=>$cases->change($c->id,$actor->id,$deal,$case['snapshot'],'activity.add','synthetic_call','2026-11-16'));
        $this->denied(fn()=>$cases->change($c->id,$actor->id,$deal,$activity['snapshot'],'activity.reschedule','','2026-02-30',$aid));
        $rescheduled=$cases->change($c->id,$actor->id,$deal,$activity['snapshot'],'activity.reschedule','','2026-11-16',$aid);
        $completed=$cases->change($c->id,$actor->id,$deal,$rescheduled['snapshot'],'activity.complete','','2026-11-16',$aid);
        $this->assertSame('completed',$completed['activities'][0]['status']);
        $this->denied(fn()=>$cases->change($c->id,$actor->id,$deal,$completed['snapshot'],'activity.complete','','2026-11-17',$aid));
        $case=$cases->change($c->id,$actor->id,$deal,$completed['snapshot'],'communication.add','synthetic_email','2026-11-17');
        $this->assertSame(5,$case['revision']);
        $this->assertFalse($case['sent']);
        $this->reopenCrmQaFile();
        $this->assertSame($case,$cases->read($c->id,$actor->id,$deal));
        $this->denied(fn()=>$cases->read($c->id,$outsider->id,$deal));
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $url="/api/companies/{$c->id}/demo/crm/quote-from-opportunity";
        $payload=['dealId'=>$deal,'version'=>3,'partnerId'=>$partner,'date'=>'2026-11-10','until'=>'2026-11-30','taxPermille'=>220,'confirmed'=>true];
        $this->actingAs($actor,'web')->withSession(['active_company_id'=>$other->id])->postJson($url,$payload)->assertForbidden();
        $this->withSession(['active_company_id'=>$c->id])->postJson($url,$payload+['valueCents'=>1])->assertUnprocessable();
        $this->postJson($url,array_replace($payload,['version'=>2]))->assertStatus(409);
        config(['finai.synthetic_crm_persistence_enabled'=>false]);
        $this->postJson($url,$payload)->assertNotFound();
        config(['finai.synthetic_crm_persistence_enabled'=>true]);
        $q=$this->postJson($url,$payload)->assertOk()->assertJsonPath('data.syntheticOnly',true)->json('data');
        $qid=$q['documentId'];
        $this->reopenCrmQaFile();
        $this->denied(fn()=>$chain->createFromCrm($c->id,$actor->id,$deal,3,$partner,'2026-11-10','2026-11-30',220));
        $detail=$chain->detail($c->id,$actor->id,'quote',$qid);
        $this->assertSame(['net_amount'=>'550.00','tax_amount'=>'121.00','gross_amount'=>'671.00'],$detail['totals']);
        $this->assertFalse($detail['editable']);
        $this->denied(fn()=>$chain->editDraft($c->id,$actor->id,'quote',$qid,$q['snapshot'],'2026-11-10','2026-11-30',
            [['quantity'=>1,'unitCents'=>1,'taxPermille'=>220]]));
        $crm->advance($c->id,$actor->id,$deal,3,'negotiation');
        $chain->release($c->id,$actor->id,'quote',$qid,$q['snapshot']);
        $chain->simulateCustomerAcceptance($c->id,$actor->id,$qid);
        $order=$chain->deriveDraft($c->id,$actor->id,'sales_order',$qid,'2026-11-11');
        $chain->release($c->id,$actor->id,'sales_order',$order['documentId'],$order['snapshot']);
        $delivery=$chain->deriveDraft($c->id,$actor->id,'delivery_note',$order['documentId'],'2026-11-12');
        $chain->release($c->id,$actor->id,'delivery_note',$delivery['documentId'],$delivery['snapshot']);
        $handoff=$chain->invoiceHandoff($c->id,$actor->id,$delivery['documentId']);
        $this->assertSame('671.00',$handoff['totals']['gross_amount']);
        $this->assertFalse($handoff['invoiceCreated']);
        $this->assertDatabaseCount('quotes',1);
        $this->assertDatabaseCount('issued_invoices',0);
        $this->assertDatabaseCount('journals',0);
        $invoiceService=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $settlement=app(\App\Application\Accounting\SyntheticOpenItemSettlement::class);
        DB::table('invoice_sequences')->insert(['company_id'=>$c->id,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $inv=$invoiceService->createFromDelivery($c->id,$actor->id,$delivery['documentId'],'SYN-OUT-441','2026-11-12','2026-11-30');
        $iid=$inv['invoiceId'];
        $this->denied(fn()=>$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30'));
        $invoiceService->issue($c->id,$iid,$actor->id,$inv['snapshot']);
        $this->reopenCrmQaFile();
        $pending=$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30');
        $this->assertSame('awaiting_journal',$pending['status']);
        $this->assertSame($deal,$pending['dealId']);
        $this->assertSame(67100,$pending['remainingCents']);
        $this->denied(fn()=>$settlement->crmInvoiceSettlement($c->id,$outsider->id,$iid,'2026-11-30'));
        $fy=DB::table('fiscal_years')->insertGetId(['company_id'=>$c->id,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$fy,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $accounts=[];
        foreach (['synthetic_receivable','synthetic_revenue','synthetic_vat_output','synthetic_bank'] as $index=>$type) {
            $code=(string)(4400+$index);
            $accounts[]=DB::table('accounts')->insertGetId(['company_id'=>$c->id,'code'=>$code,'name'=>'Synthetic account '.$code,'type'=>$type,'requires_open_item'=>$index===0]);
        }
        [$ar,$rev,$vat,$bank]=$accounts;
        $poster=$this->actor($c,'crm-chain-ledger',['ledger.post']);
        $party='SYN-PART-'.$partner;$ref='SYN-OI-'.$iid;
        $j=DB::table('journals')->insertGetId(['company_id'=>$c->id,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
            'number'=>'SYN-INV-441','document_ref'=>'SYN-CRM-INVOICE-'.$iid,'posting_date'=>'2026-11-12','description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$poster->id]);
        $line=DB::table('journal_entries')->insertGetId(['journal_id'=>$j,'line_no'=>1,'account_id'=>$ar,'debit'=>671,'credit'=>0,'counterparty_ref'=>$party,'open_item_ref'=>$ref]);
        DB::table('journal_entries')->insert([
            ['journal_id'=>$j,'line_no'=>2,'account_id'=>$rev,'debit'=>0,'credit'=>550],
            ['journal_id'=>$j,'line_no'=>3,'account_id'=>$vat,'debit'=>0,'credit'=>121],
        ]);
        app(\App\Application\Accounting\PostJournal::class)->execute($j,$poster->id);
        $item=DB::table('open_items')->insertGetId(['company_id'=>$c->id,'account_id'=>$ar,'source_journal_entry_id'=>$line,
            'counterparty_ref'=>$party,'reference'=>$ref,'due_date'=>'2026-11-30','original_amount'=>671,'open_amount'=>671,'currency'=>'EUR','status'=>'open']);
        $open=$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30');
        $this->assertSame('open',$open['status']);
        $this->assertSame($j,$open['journalId']);
        foreach ([300,371] as $idx=>$amount) {
            $pj=DB::table('journals')->insertGetId(['company_id'=>$c->id,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
                'number'=>'SYN-PAY-'.(441+$idx),'posting_date'=>'2026-11-25','description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$poster->id]);
            $pl=DB::table('journal_entries')->insertGetId(['journal_id'=>$pj,'line_no'=>1,'account_id'=>$ar,'debit'=>0,'credit'=>$amount,'counterparty_ref'=>$party]);
            DB::table('journal_entries')->insert(['journal_id'=>$pj,'line_no'=>2,'account_id'=>$bank,'debit'=>$amount,'credit'=>0]);
            app(\App\Application\Accounting\PostJournal::class)->execute($pj,$poster->id);
            $allocRef='SYN-SET-'.(441+$idx);
            $preview=$settlement->allocate($c->id,$actor->id,$item,$pl,$amount*100,$allocRef,'preview');
            $settlement->allocate($c->id,$actor->id,$item,$pl,$amount*100,$allocRef,'apply',$preview['snapshot']);
            $matched=$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30');
            $this->assertSame($idx===0?'partial':'settled',$matched['status']);
            $this->assertSame($idx===0?37100:0,$matched['remainingCents']);
            $this->assertFalse($matched['bankConfirmed']);
            $this->assertFalse($matched['paymentAllowed']);
        }
        $beforeReopen=$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30');
        $this->reopenCrmQaFile();
        $this->assertSame($beforeReopen,$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30'));
        $history=$cases->invoiceHistory($c->id,$actor->id,$deal,$iid,'2026-11-30');
        $this->assertSame($case['snapshot'],$history['caseSnapshot']);
        $this->assertSame(1,$history['activityCount']);
        $this->assertSame(1,$history['communicationCount']);
        $this->assertSame('settled',$history['settlement']['status']);
        $this->assertSame(0,$history['settlement']['remainingCents']);
        $this->assertFalse($history['paymentAllowed']);
        // New PHP process with a clean Laravel boot and read-only database session.
        DB::purge('sqlite');
        $process=new \Symfony\Component\Process\Process([
            PHP_BINARY,base_path('tests/fixtures/crm-readback.php'),$this->crmQaFile,
            (string)$c->id,(string)$actor->id,(string)$outsider->id,$deal,(string)$iid,
        ],base_path(),['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:',
            'CACHE_STORE'=>'array','SESSION_DRIVER'=>'array','QUEUE_CONNECTION'=>'sync','MAIL_MAILER'=>'array']);
        $process->setTimeout(45);
        $process->mustRun();
        $proof=json_decode($process->getOutput(),true,16,JSON_THROW_ON_ERROR);
        $this->assertSame([
            'recordHash'=>hash('sha256',json_encode($case,JSON_THROW_ON_ERROR)),
            'historyHash'=>hash('sha256',json_encode($history,JSON_THROW_ON_ERROR)),
            'foreignDenied'=>true,'readOnly'=>true,
        ],$proof);
        $this->reopenCrmQaFile();
        DB::table('crm_activities')->where('id',$aid)->update(['due_at'=>'2026-11-18 00:00:00']);
        $this->denied(fn()=>$cases->invoiceHistory($c->id,$actor->id,$deal,$iid,'2026-11-30'));
        DB::table('crm_activities')->where('id',$aid)->update(['due_at'=>'2026-11-16 00:00:00']);
        $this->assertSame($history,$cases->invoiceHistory($c->id,$actor->id,$deal,$iid,'2026-11-30'));
        $settlementUrl="/api/companies/{$c->id}/demo/crm/invoices/{$iid}/settlement?asOf=2026-11-30";
        $this->getJson($settlementUrl)->assertOk()->assertJsonPath('data.status','settled')
            ->assertJsonPath('data.remainingCents',0)->assertJsonPath('data.bankConfirmed',false);
        $this->withSession(['active_company_id'=>$other->id])->getJson($settlementUrl)->assertForbidden();
        $this->withSession(['active_company_id'=>$c->id]);
        $this->assertDatabaseCount('journals',3);
        $this->assertDatabaseCount('qa_open_item_allocations',2);
        $this->assertDatabaseHas('issued_invoices',['id'=>$iid,'status'=>'issued','paid_at'=>null,'journal_id'=>null]);
        $this->denied(fn()=>$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-24'));
        DB::table('synthetic_crm_opportunities')->where('company_id',$c->id)->where('deal_id',$deal)->update(['value_cents'=>55001]);
        $this->denied(fn()=>$settlement->crmInvoiceSettlement($c->id,$actor->id,$iid,'2026-11-30'));
        $this->denied(fn()=>$chain->invoiceHandoff($c->id,$actor->id,$delivery['documentId']));
    }

    public function test_source_bound_encrypted_commercial_archive(): void
    {
        config(['finai.synthetic_document_vault_enabled'=>true]);
        $company=Company::create(['name'=>'Synthetic DMS chain','active'=>true]);
        $other=Company::create(['name'=>'Synthetic DMS foreign','active'=>true]);
        $writer=$this->actor($company,'dms-writer',['quotes.write','quotes.read','orders.write','orders.read','procurement.write','procurement.read']);
        $reader=$this->actor($company,'dms-reader',['orders.read','procurement.read']);
        $member=$this->actor($company,'dms-member',[]);
        $outsider=$this->actor($other,'dms-outsider',['orders.read','procurement.read']);
        $partner=$this->partner($company);$c=$company->id;$a=$writer->id;
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $vault=app(\App\Application\Documents\SyntheticDocumentVault::class);
        $items=[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $p=$s->createDraft($c,$a,'purchase_order',$partner,'501','2026-11-10','2026-11-30',$items);
        $this->denied(fn()=>$vault->previewCommercialArchive($c,$a,'purchase_order',$p['documentId']));
        $s->release($c,$a,'purchase_order',$p['documentId'],$p['snapshot']);
        $q=$s->createDraft($c,$a,'quote',$partner,'502','2026-11-10','2026-11-30',$items);
        $s->release($c,$a,'quote',$q['documentId'],$q['snapshot']);
        $s->simulateCustomerAcceptance($c,$a,$q['documentId']);
        $o=$s->deriveDraft($c,$a,'sales_order',$q['documentId'],'2026-11-11');
        $s->release($c,$a,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$s->deriveDraft($c,$a,'delivery_note',$o['documentId'],'2026-11-12');
        $s->release($c,$a,'delivery_note',$d['documentId'],$d['snapshot']);
        $archives=[];
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$c]);
        foreach (['purchase_order'=>$p,'sales_order'=>$o,'delivery_note'=>$d] as $kind=>$source) {
            $id=$source['documentId'];
            $preview=$vault->previewCommercialArchive($c,$reader->id,$kind,$id);
            $this->assertNull($preview['archiveId']);
            $this->denied(fn()=>$vault->archiveCommercial($c,$reader->id,$kind,$id,$preview['snapshot']));
            $this->denied(fn()=>$vault->archiveCommercial($c,$a,$kind,$id,str_repeat('0',64)));
            $url='/api/companies/'.$c.'/demo/archive-evidence/'.$kind.'/'.$id;
            $this->getJson($url)->assertOk()->assertJsonPath('data.snapshot',$preview['snapshot']);
            $this->getJson($url.'/pdf')->assertStatus(409);
            $this->postJson($url,['snapshot'=>$preview['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
            $result=$this->postJson($url,['snapshot'=>$preview['snapshot'],'confirmed'=>true])->assertOk()->json('data');
            $this->assertFalse($result['replayed']);
            $this->assertTrue($vault->archiveCommercial($c,$a,$kind,$id,$preview['snapshot'])['replayed']);
            $this->assertSame($result['archiveId'],$vault->previewCommercialArchive($c,$reader->id,$kind,$id)['archiveId']);
            $pdf=$this->get($url.'/pdf')->assertOk()->assertHeader('Content-Type','application/pdf')
                ->assertHeader('X-Content-Type-Options','nosniff')->getContent();
            $this->assertStringStartsWith('%PDF-1.4',$pdf);
            $this->assertStringContainsString('Gross cents: 67100',$pdf);
            $this->assertSame($result['sha256'],hash('sha256',$pdf));
            $this->assertStringNotContainsString('%PDF-',DB::table('synthetic_documents')->where('id',$result['archiveId'])->value('encrypted_payload'));
            $this->denied(fn()=>$vault->readCommercialArchive($c,$member->id,$kind,$id));
            try {
                $vault->readCommercialArchive($c,$outsider->id,$kind,$id);
                $this->fail('Foreign archive read allowed.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
            try {
                $vault->read($reader->id,$c,$result['archiveId']);
                $this->fail('Generic vault bypass.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(404,$e->getStatusCode());}
            try {
                $vault->store($a,$c,$result['name'],'application/pdf',$pdf);
                $this->fail('Reserved archive name allowed.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(422,$e->getStatusCode());}
            $archives[$kind]=$result;
        }
        $this->withSession(['active_company_id'=>$other->id])->getJson($url)->assertForbidden();
        $this->withSession(['active_company_id'=>$c]);
        config(['finai.synthetic_document_vault_enabled'=>false]);
        $this->getJson($url)->assertNotFound();
        config(['finai.synthetic_document_vault_enabled'=>true]);
        $this->assertSame([],$vault->listMetadata($reader->id,$c));
        $this->assertDatabaseCount('synthetic_documents',3);
        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->update(['quantity'=>3]);
        $this->denied(fn()=>$vault->readCommercialArchive($c,$reader->id,'delivery_note',$d['documentId']));
        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->update(['quantity'=>2]);
        DB::table('synthetic_documents')->where('id',$archives['delivery_note']['archiveId'])->update(['size_bytes'=>1]);
        $this->denied(fn()=>$vault->readCommercialArchive($c,$reader->id,'delivery_note',$d['documentId']));
        foreach (['issued_invoices','invoice_deliveries','delivery_receipts','document_deliveries','journals','goods_receipts'] as $table)
            $this->assertDatabaseCount($table,0);
    }

    public function test_quote_lifecycle_archive_versions_and_linked_invoice_archive(): void
    {
        config(['finai.synthetic_document_vault_enabled'=>true,'finai.synthetic_issued_invoice_policy_enabled'=>true]);
        $company=Company::create(['name'=>'Synthetic DMS versions','active'=>true]);
        $other=Company::create(['name'=>'Synthetic DMS other','active'=>true]);
        $writer=$this->actor($company,'dms-version-writer',['quotes.read','quotes.write','orders.read','orders.write','invoices.read','invoices.write']);
        $reader=$this->actor($company,'dms-version-reader',['quotes.read','invoices.read']);
        $limited=$this->actor($company,'dms-version-limited',['quotes.read']);
        $outsider=$this->actor($other,'dms-version-outsider',['quotes.read','invoices.read']);
        $c=$company->id;$a=$writer->id;$partner=$this->partner($company);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        DB::table('invoice_sequences')->insert(['company_id'=>$c,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $vault=app(\App\Application\Documents\SyntheticDocumentVault::class);
        $invoices=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $items=[['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $q=$s->createDraft($c,$a,'quote',$partner,'511','2026-11-10','2026-11-30',$items);
        $qid=$q['documentId'];
        $this->denied(fn()=>$vault->previewCommercialArchive($c,$a,'quote_released',$qid));
        $s->release($c,$a,'quote',$qid,$q['snapshot']);
        $preview=$vault->previewCommercialArchive($c,$reader->id,'quote_released',$qid);
        $this->denied(fn()=>$vault->archiveCommercial($c,$reader->id,'quote_released',$qid,$preview['snapshot']));
        $released=$vault->archiveCommercial($c,$a,'quote_released',$qid,$preview['snapshot']);
        $original=$vault->readCommercialArchive($c,$reader->id,'quote_released',$qid);
        $this->denied(fn()=>$vault->previewCommercialArchive($c,$reader->id,'quote_accepted',$qid));
        $s->simulateCustomerAcceptance($c,$a,$qid);
        $this->assertSame($original,$vault->readCommercialArchive($c,$reader->id,'quote_released',$qid));
        $this->assertSame($released['archiveId'],$vault->previewCommercialArchive($c,$reader->id,'quote_released',$qid)['archiveId']);
        $this->denied(fn()=>$vault->archiveCommercial($c,$a,'quote_released',$qid,$released['snapshot']));
        $preview=$vault->previewCommercialArchive($c,$reader->id,'quote_accepted',$qid);
        $accepted=$vault->archiveCommercial($c,$a,'quote_accepted',$qid,$preview['snapshot']);
        $this->assertNotSame($released['archiveId'],$accepted['archiveId']);
        $this->assertNotSame($released['sourceFingerprint'],$accepted['sourceFingerprint']);
        $this->assertNotSame($original,$vault->readCommercialArchive($c,$reader->id,'quote_accepted',$qid));
        $second=$s->createDraft($c,$a,'quote',$partner,'512','2026-11-10','2026-11-30',$items);
        $s->release($c,$a,'quote',$second['documentId'],$second['snapshot']);
        $s->simulateCustomerAcceptance($c,$a,$second['documentId']);
        $this->denied(fn()=>$vault->previewCommercialArchive($c,$a,'quote_released',$second['documentId']));
        $pf=$s->deriveDraft($c,$a,'proforma_invoice',$qid,'2026-11-11');
        $s->release($c,$a,'proforma_invoice',$pf['documentId'],$pf['snapshot']);
        $preview=$vault->previewCommercialArchive($c,$reader->id,'proforma_invoice',$pf['documentId']);
        $proforma=$vault->archiveCommercial($c,$a,'proforma_invoice',$pf['documentId'],$preview['snapshot']);
        $this->assertSame($proforma['sha256'],hash('sha256',$vault->readCommercialArchive($c,$reader->id,'proforma_invoice',$pf['documentId'])));
        $o=$s->deriveDraft($c,$a,'sales_order',$qid,'2026-11-11');
        $s->release($c,$a,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$s->deriveDraft($c,$a,'delivery_note',$o['documentId'],'2026-11-12');
        $s->release($c,$a,'delivery_note',$d['documentId'],$d['snapshot']);
        $draft=$invoices->createFromDelivery($c,$a,$d['documentId'],'SYN-OUT-511','2026-11-12','2026-11-30');
        $iid=$draft['invoiceId'];
        $this->denied(fn()=>$vault->previewCommercialArchive($c,$reader->id,'issued_invoice',$iid));
        $invoices->issue($c,$iid,$a,$draft['snapshot']);
        $preview=$vault->previewCommercialArchive($c,$reader->id,'issued_invoice',$iid);
        $this->denied(fn()=>$vault->archiveCommercial($c,$reader->id,'issued_invoice',$iid,$preview['snapshot']));
        $archived=$vault->archiveCommercial($c,$a,'issued_invoice',$iid,$preview['snapshot']);
        $this->assertTrue($vault->archiveCommercial($c,$a,'issued_invoice',$iid,$preview['snapshot'])['replayed']);
        $this->assertStringContainsString('Gross cents: 67100',$vault->readCommercialArchive($c,$reader->id,'issued_invoice',$iid));
        $this->denied(fn()=>$vault->readCommercialArchive($c,$limited->id,'issued_invoice',$iid));
        try {
            $vault->readCommercialArchive($c,$outsider->id,'issued_invoice',$iid);
            $this->fail('Foreign invoice archive access.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->update(['quantity'=>3]);
        $this->denied(fn()=>$vault->readCommercialArchive($c,$reader->id,'issued_invoice',$iid));
        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->update(['quantity'=>2]);
        $this->assertSame($archived['sha256'],hash('sha256',$vault->readCommercialArchive($c,$reader->id,'issued_invoice',$iid)));
        $this->assertDatabaseCount('synthetic_documents',4);
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseCount('invoice_deliveries',0);
        $this->assertDatabaseHas('issued_invoices',['id'=>$iid,'status'=>'issued','journal_id'=>null,'sent_at'=>null,'paid_at'=>null]);
    }

    public function test_source_bound_adjustment_and_recurring_plans(): void
    {
        config(['finai.synthetic_commercial_adjustment_plans_enabled'=>true,'finai.synthetic_issued_invoice_policy_enabled'=>true]);
        // The inventory migration adds delivery line columns; finish schema setup before any source fingerprint.
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_03_000016_create_inventory_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_warehouse_transfer_enabled'=>true,'finai.synthetic_persistent_valuation_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/valuation-migrations/2026_12_02_000001_create_qa_valuation_tables.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic adjustment plans','active'=>true]);
        $other=Company::create(['name'=>'Synthetic adjustment foreign','active'=>true]);
        $writer=$this->actor($company,'plan-writer',['quotes.read','quotes.write','orders.read','orders.write','invoices.read','invoices.write']);
        $reader=$this->actor($company,'plan-reader',['quotes.read','invoices.read']);
        $outsider=$this->actor($other,'plan-outsider',['quotes.read','quotes.write','invoices.read','invoices.write']);
        $c=$company->id;$a=$writer->id;$partner=$this->partner($company);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c,'default_mode'=>'direct','overrides'=>'{"credit_note":"approval_required","receipt_note":"approval_required"}','version'=>1]);
        DB::table('invoice_sequences')->insert(['company_id'=>$c,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $s=app(SyntheticCommercialDocumentChain::class);
        $invoices=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $plans=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class);
        // 3 x 0.03 EUR: total VAT 0.02 EUR, not three independently rounded cents.
        $items=[['quantity'=>3,'unitCents'=>3,'taxPermille'=>220],['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $q=$s->createDraft($c,$a,'quote',$partner,'521','2026-11-10','2026-11-30',$items);
        $s->release($c,$a,'quote',$q['documentId'],$q['snapshot']);
        $s->simulateCustomerAcceptance($c,$a,$q['documentId']);
        $pf=$s->deriveDraft($c,$a,'proforma_invoice',$q['documentId'],'2026-11-11');
        $s->release($c,$a,'proforma_invoice',$pf['documentId'],$pf['snapshot']);
        $pid=$pf['documentId'];
        $advance=['kind'=>'advance','date'=>'2026-11-12','grossCents'=>30000];
        $preview=$plans->plan($c,$reader->id,'proforma_invoice',$pid,'SYN-PLAN-1',$advance);
        $this->assertSame(37111,$preview['capacity']['remainingAdvanceCents']);
        $this->assertFalse($preview['result']['paymentConfirmed']);
        $this->denied(fn()=>$plans->plan($c,$reader->id,'proforma_invoice',$pid,'SYN-PLAN-1',$advance,'apply',$preview['snapshot']));
        $this->denied(fn()=>$plans->plan($c,$outsider->id,'proforma_invoice',$pid,'SYN-PLAN-1',$advance));
        $saved=$plans->plan($c,$a,'proforma_invoice',$pid,'SYN-PLAN-1',$advance,'apply',$preview['snapshot']);
        $this->assertFalse($saved['invoiceCreated']);
        $this->assertTrue($plans->plan($c,$a,'proforma_invoice',$pid,'SYN-PLAN-1',$advance,'apply',$preview['snapshot'])['replayed']);
        $this->denied(fn()=>$plans->plan($c,$a,'proforma_invoice',$pid,'SYN-PLAN-2',array_replace($advance,['grossCents'=>37112])));
        $this->denied(fn()=>$plans->plan($c,$a,'proforma_invoice',$pid,'SYN-PLAN-2',array_replace($advance,['date'=>'2026-12-01'])));
        $o=$s->deriveDraft($c,$a,'sales_order',$q['documentId'],'2026-11-11');
        $s->release($c,$a,'sales_order',$o['documentId'],$o['snapshot']);
        $d=$s->deriveDraft($c,$a,'delivery_note',$o['documentId'],'2026-11-12');
        $s->release($c,$a,'delivery_note',$d['documentId'],$d['snapshot']);
        $draft=$invoices->createFromDelivery($c,$a,$d['documentId'],'SYN-OUT-521','2026-11-12','2026-11-30');
        $iid=$draft['invoiceId'];
        $credit=['kind'=>'credit','date'=>'2026-11-15','quantities'=>[1,1]];
        $this->denied(fn()=>$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-3',$credit));
        $invoices->issue($c,$iid,$a,$draft['snapshot']);
        $first=$plans->plan($c,$reader->id,'issued_invoice',$iid,'SYN-PLAN-3',$credit);
        $this->assertSame(-33554,$first['result']['grossCents']);
        $return=['kind'=>'return','date'=>'2026-11-16','quantities'=>[2,1]];
        $stale=$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-4',$return);
        $first=$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-3',$credit,'apply',$first['snapshot']);
        $this->denied(fn()=>$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-4',$return,'apply',$stale['snapshot']));
        $second=$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-4',$return);
        $second=$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-4',$return,'apply',$second['snapshot']);
        $this->assertSame(-67111,$first['result']['grossCents']+$second['result']['grossCents']);
        $this->assertSame(-12102,$first['result']['taxCents']+$second['result']['taxCents']);
        $this->assertSame([0,0],$second['capacity']['remainingQuantities']);
        $this->assertFalse($second['result']['stockMovementAllowed']);
        $this->denied(fn()=>$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-5',$credit));
        $recurring=['kind'=>'recurring','date'=>'2027-01-31','months'=>3];
        $schedule=$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-6',$recurring);
        $schedule=$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-6',$recurring,'apply',$schedule['snapshot']);
        $this->assertSame(['2027-01-31','2027-02-28','2027-03-31'],$schedule['result']['dates']);
        $this->assertSame(67111,$schedule['result']['perOccurrenceGrossCents']);
        $this->assertFalse($schedule['result']['schedulerEnabled']);
        $this->denied(fn()=>$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-7',$recurring));
        DB::table('invoice_sequences')->insert(['company_id'=>$c,'key'=>'sales_invoice','year'=>2027,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        // A separate QA sequence year must not collide with the source invoice's number.
        DB::table('invoice_sequences')->where('company_id',$c)->where('year',2027)->update(['next_number'=>100]);
        $this->denied(fn()=>$invoices->createRecurringDraft($c,$reader->id,$iid,'SYN-PLAN-6',1,$schedule['snapshot']));
        $this->denied(fn()=>$invoices->createRecurringDraft($c,$outsider->id,$iid,'SYN-PLAN-6',1,$schedule['snapshot']));
        $this->denied(fn()=>$invoices->createRecurringDraft($c,$a,$iid,'SYN-PLAN-6',4,$schedule['snapshot']));
        $this->denied(fn()=>$invoices->createRecurringDraft($c,$a,$iid,'SYN-PLAN-6',1,str_repeat('0',64)));
        $occ=$plans->recurringOccurrence($c,$a,$iid,'SYN-PLAN-6',1,false);
        $this->denied(fn()=>$invoices->createDraft($c,$a,$partner,$occ['reference'],'2027-01-31','2027-02-18',$items));
        $rd=$invoices->createRecurringDraft($c,$a,$iid,'SYN-PLAN-6',1,$schedule['snapshot']);
        $rid=$rd['invoiceId'];
        $this->assertTrue($rd['recurringSource']);
        $this->assertDatabaseHas('issued_invoices',['id'=>$rid,'partner_id'=>$partner,'issue_date'=>'2027-01-31','due_date'=>'2027-02-18','status'=>'draft','gross_amount'=>671.11,'number'=>null]);
        $this->denied(fn()=>$invoices->createRecurringDraft($c,$a,$iid,'SYN-PLAN-6',1,$schedule['snapshot']));
        $this->denied(fn()=>$invoices->editDraft($c,$rid,$a,$rd['snapshot'],$partner,'2027-01-31','2027-02-18',$items));
        $issued=$invoices->issue($c,$rid,$a,$rd['snapshot']);
        $this->assertSame('issued',$issued['status']);
        $this->assertFalse($issued['sent']);
        $this->assertFalse($issued['posted']);
        $this->denied(fn()=>$invoices->simulateDelivery($c,$rid,$a));
        $secondDraft=$invoices->createRecurringDraft($c,$a,$iid,'SYN-PLAN-6',2,$schedule['snapshot']);
        $this->assertDatabaseHas('issued_invoices',['id'=>$secondDraft['invoiceId'],'issue_date'=>'2027-02-28','due_date'=>'2027-03-18','status'=>'draft']);
        $this->assertDatabaseCount('issued_invoices',3);
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseCount('invoice_deliveries',0);
        $this->assertSame(4,DB::table('audit_logs')->where('event_type','synthetic_commercial.plan_saved')->count());
        config(['finai.synthetic_open_item_settlement_enabled'=>true]);
        $this->denied(fn()=>$plans->journalEvidence($c,$a,'proforma_invoice',$pid,'SYN-PLAN-1'));
        $reviewer=$this->actor($company,'plan-ledger-reviewer',['quotes.read','invoices.read','ledger.post']);
        $poster=$this->actor($company,'plan-ledger-poster',['ledger.post','quotes.read','invoices.read']);
        $approver=$this->actor($company,'adjustment-approver',['ledger.post','quotes.read','invoices.read','invoices.approve']);
        $unscopedPoster=$this->actor($company,'adjustment-unscoped-poster',['ledger.post']);
        config(['finai.synthetic_document_vault_enabled'=>true]);
        $documentWriter=$this->actor($company,'adjustment-document-writer',['quotes.read','quotes.write','invoices.read','invoices.write','ledger.post']);
        $vault=app(\App\Application\Documents\SyntheticDocumentVault::class);
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $this->actingAs($documentWriter,'web')->withSession(['active_company_id'=>$c]);
        $fy=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$fy,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $accounts=[];
        foreach (['synthetic_bank','synthetic_customer_advance','synthetic_revenue','synthetic_vat_output','synthetic_receivable'] as $k=>$type) {
            $code=(string)(5400+$k);
            $accounts[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,'name'=>'Synthetic account '.$code,'type'=>$type]);
        }
        DB::table('accounts')->where('id',$accounts['synthetic_receivable'])->update(['requires_open_item'=>true]);
        foreach (['2026_12_04_000001_create_qa_open_item_allocations.php',
            '2026_12_04_000002_create_qa_open_item_reversals.php'] as $migration)
            $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/'.$migration,'--force'=>true])->assertExitCode(0);
        $originalJournal=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
            'number'=>'SYN-INV-6201','document_ref'=>'SYN-ADJ-SOURCE-'.$iid,'posting_date'=>'2026-11-12',
            'description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$documentWriter->id]);
        $receivableEntry=DB::table('journal_entries')->insertGetId(['journal_id'=>$originalJournal,'line_no'=>1,
            'account_id'=>$accounts['synthetic_receivable'],'debit'=>671.11,'credit'=>0,
            'counterparty_ref'=>'SYN-PART-'.$partner,'open_item_ref'=>'SYN-OI-'.$iid]);
        DB::table('journal_entries')->insert([
            ['journal_id'=>$originalJournal,'line_no'=>2,'account_id'=>$accounts['synthetic_revenue'],'debit'=>0,'credit'=>550.09],
            ['journal_id'=>$originalJournal,'line_no'=>3,'account_id'=>$accounts['synthetic_vat_output'],'debit'=>0,'credit'=>121.02],
        ]);
        app(\App\Application\Accounting\PostJournal::class)->execute($originalJournal,$poster->id);
        $item=DB::table('open_items')->insertGetId(['company_id'=>$c,'account_id'=>$accounts['synthetic_receivable'],
            'source_journal_entry_id'=>$receivableEntry,'counterparty_ref'=>'SYN-PART-'.$partner,'reference'=>'SYN-OI-'.$iid,
            'due_date'=>'2026-11-30','original_amount'=>671.11,'open_amount'=>671.11,'currency'=>'EUR','status'=>'open']);
        $settlement=app(\App\Application\Accounting\SyntheticOpenItemSettlement::class);
        $this->assertSame(67111,$settlement->ageing($c,$reviewer->id,[$item],'2026-11-12')['rows'][0]['remainingCents']);
        config(['finai.synthetic_bank_statement_enabled'=>true]);
        foreach (['2026_12_05_000003_create_qa_bank_statement_tables.php',
            '2026_12_05_000004_create_qa_bank_item_reviews.php',
            '2026_12_05_000005_create_qa_bank_link_revocations.php'] as $migration)
            $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/'.$migration,'--force'=>true])->assertExitCode(0);
        $bankWriter=$this->actor($company,'advance-bank-writer',['quotes.read','quotes.write','ledger.post','bank.read','bank.reconcile']);
        $bankReader=$this->actor($company,'advance-bank-reader',['quotes.read','ledger.post','bank.read']);
        $bank=$accounts['synthetic_bank'];
        $csv="transaction,date,partner,item_reference,amount_cents,currency\n".
            "SYN-BTX-6301,2026-11-12,SYN-PART-".$partner.",,30000,EUR\n".
            "SYN-BTX-6302,2026-11-12,SYN-PART-".$partner.",,29999,EUR\n".
            "SYN-BTX-6303,2026-11-12,SYN-PART-".$partner.",,30000,EUR";
        $bankPreview=$settlement->importBankStatement($c,$bankWriter->id,$bank,'SYN-BST-6301',$csv,'preview');
        $settlement->importBankStatement($c,$bankWriter->id,$bank,'SYN-BST-6301',$csv,'apply',$bankPreview['snapshot']);
        $stockWriter=$this->actor($company,'return-stock-writer',['inventory.read','inventory.write','orders.read','invoices.read','invoices.write','ledger.post']);
        $stockReader=$this->actor($company,'return-stock-reader',['inventory.read','orders.read','invoices.read','ledger.post']);
        $stockApprover=$this->actor($company,'return-stock-approver',['inventory.read','inventory.approve','inventory.write','orders.read','invoices.read','invoices.write','ledger.post']);
        $stock=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
        $unit=DB::table('units_of_measure')->insertGetId(['company_id'=>$c,'code'=>'SYN-KOS','name'=>'Synthetic unit']);
        $products=[];
        foreach ([1,2] as $idx) $products[]=DB::table('products')->insertGetId(['company_id'=>$c,'unit_of_measure_id'=>$unit,
            'sku'=>'SYN-STOCK-'.$idx,'name'=>'Synthetic inventory product','track_inventory'=>true]);
        $wh=DB::table('warehouses')->insertGetId(['company_id'=>$c,'code'=>'SYN-WH-1','name'=>'Synthetic A']);
        $loc=DB::table('warehouse_locations')->insertGetId(['warehouse_id'=>$wh,'code'=>'SYN-LOC-1']);
        $map=array_map(fn($id)=>['product'=>$id,'warehouse'=>$wh,'location'=>$loc],$products);
        // Original inventory costs deliberately differ from sales prices; retain exact eight-decimal values.
        foreach ([[3,123],[2,1234567]] as $idx=>[$qty,$cost]) {
            $args=[$c,$stockWriter->id,$products[$idx],'receipt',$wh,$loc,$qty*10000,$cost,null,null,'SYN-VAL-640'.($idx+1)];
            $opening=$stock->qaPreview(...$args);
            $approveArgs=$args;$approveArgs[1]=$stockApprover->id;
            $stock->qaApprove(...[...$approveArgs,$opening['snapshot']]);
            $stock->qaApply(...[...$args,$opening['snapshot']]);
        }
        $issueArgs=[$c,$stockWriter->id,'delivery_note',$d['documentId'],'1',$map,[3,2]];
        $issuePlan=$stock->qaDocumentBatch(...[...$issueArgs,'preview']);
        $issueApplied=$stock->qaDocumentBatch(...[...$issueArgs,'apply',$issuePlan['snapshot']]);
        $this->assertSame([3690000,24691340000],array_column($issueApplied['lines'],'movementValue'));
        $this->assertSame(0,$stock->qaReadPosition($c,$stockReader->id,$products[0],$wh,$loc)['quantity']);
        $correctionEvents=[];$advanceEvent=null;
        foreach ([
            ['proforma_invoice',$pid,'SYN-PLAN-1','2026-11-12',30000],
            ['issued_invoice',$iid,'SYN-PLAN-3','2026-11-15',33554],
            ['issued_invoice',$iid,'SYN-PLAN-4','2026-11-16',33557],
        ] as $index=>[$sourceKind,$sourceId,$ref,$date,$amount]) {
            $evidence=$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref);
            $this->assertSame('awaiting_journal',$evidence['status']);
            $this->assertSame($amount,$evidence['amountCents']);
            $eventId=(int)substr($evidence['documentRef'],strlen('SYN-ADJ-PLAN-'));
            $this->denied(fn()=>$vault->previewCommercialArchive($c,$reviewer->id,'adjustment_document',$eventId));
            $independent=match($index) {
                0=>[['synthetic_bank',30000,0,null],['synthetic_customer_advance',0,30000,'SYN-PART-'.$partner]],
                1=>[['synthetic_revenue',27503,0,null],['synthetic_vat_output',6051,0,null],['synthetic_receivable',0,33554,'SYN-PART-'.$partner]],
                2=>[['synthetic_revenue',27506,0,null],['synthetic_vat_output',6051,0,null],['synthetic_receivable',0,33557,'SYN-PART-'.$partner]],
            };
            $this->assertSame($independent,array_map(fn($l)=>[$l['accountType'],$l['debitCents'],$l['creditCents'],$l['counterparty']],$evidence['expectedLines']));
            $before=$plans->journalWorkflow($c,$reviewer->id,$eventId);
            $this->assertSame($index!==0,$before['requiresApproval']);
            $this->denied(fn()=>$plans->journalWorkflow($c,$reviewer->id,$eventId,'prepare',$before['snapshot']));
            $this->denied(fn()=>$plans->journalWorkflow($c,$documentWriter->id,$eventId,'prepare',str_repeat('0',64)));
            $url='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$eventId.'/workflow';
            $this->getJson($url)->assertOk()->assertJsonPath('data.snapshot',$before['snapshot']);
            $this->postJson($url,['action'=>'post','snapshot'=>$before['snapshot'],'confirmed'=>true])->assertUnprocessable();
            $this->postJson($url,['action'=>'prepare','snapshot'=>$before['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
            $prepared=$this->postJson($url,['action'=>'prepare','snapshot'=>$before['snapshot'],'confirmed'=>true])->assertOk()->json('data');
            $jid=$prepared['evidence']['journalId'];
            $this->assertSame('draft_prepared',$prepared['evidence']['status']);
            $this->denied(fn()=>$plans->journalWorkflow($c,$documentWriter->id,$eventId,'prepare',$before['snapshot']));
            $this->denied(fn()=>$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref));
            $posting=app(\App\Application\Accounting\PostJournal::class);
            $this->denied(fn()=>$posting->execute($jid,$documentWriter->id));
            $this->denied(fn()=>$posting->execute($jid,$unscopedPoster->id));
            if ($index!==0) {
                $this->denied(fn()=>$posting->execute($jid,$poster->id));
                $this->denied(fn()=>$plans->journalWorkflow($c,$reviewer->id,$eventId,'approve',$prepared['snapshot']));
                $approved=$plans->journalWorkflow($c,$approver->id,$eventId,'approve',$prepared['snapshot']);
                $this->assertTrue($approved['approved']);
                $this->denied(fn()=>$plans->journalWorkflow($c,$approver->id,$eventId,'approve',$prepared['snapshot']));
            }
            DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->update(['counterparty_ref'=>'SYN-PART-999']);
            $this->denied(fn()=>$posting->execute($jid,$poster->id));
            DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->update(['counterparty_ref'=>null]);
            $this->assertDatabaseHas('journals',['id'=>$jid,'status'=>'draft','posted_by'=>null]);
            $posting->execute($jid,$poster->id);
            $this->assertSame('matched_synthetic_journal',$plans->journalWorkflow($c,$reviewer->id,$eventId)['evidence']['status']);
            $matched=$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref);
            $this->assertSame('matched_synthetic_journal',$matched['status']);
            $this->assertSame($jid,$matched['journalId']);
            $this->assertFalse($matched['bankConfirmed']);
            $this->assertFalse($matched['taxFiled']);
            $this->assertFalse($matched['paymentAllowed']);
            $this->assertSame($matched,$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref));
            $preview=$vault->previewCommercialArchive($c,$reviewer->id,'adjustment_document',$eventId);
            $this->assertSame($index===0?$amount:-$amount,$preview['adjustment']['grossCents']);
            $this->assertSame($jid,$preview['adjustment']['journalId']);
            $this->assertFalse($preview['adjustment']['invoiceCreated']);
            $this->assertNull($preview['archiveId']);
            $this->denied(fn()=>$vault->archiveCommercial($c,$reviewer->id,'adjustment_document',$eventId,$preview['snapshot']));
            $this->denied(fn()=>$vault->archiveCommercial($c,$documentWriter->id,'adjustment_document',$eventId,str_repeat('0',64)));
            $archive=$vault->archiveCommercial($c,$documentWriter->id,'adjustment_document',$eventId,$preview['snapshot']);
            $this->assertFalse($archive['replayed']);
            $this->assertTrue($vault->archiveCommercial($c,$documentWriter->id,'adjustment_document',$eventId,$preview['snapshot'])['replayed']);
            $pdf=$vault->readCommercialArchive($c,$reviewer->id,'adjustment_document',$eventId);
            $this->assertStringContainsString('NOT A FISCAL DOCUMENT',$pdf);
            $this->assertStringContainsString('Gross cents: '.($index===0?$amount:-$amount),$pdf);
            $this->assertSame($archive['sha256'],hash('sha256',$pdf));
            $this->assertStringNotContainsString('%PDF-',DB::table('synthetic_documents')->where('id',$archive['archiveId'])->value('encrypted_payload'));
            try {
                $vault->read($reviewer->id,$c,$archive['archiveId']);
                $this->fail('Generic vault bypass.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(404,$e->getStatusCode());}
            try {
                $vault->readCommercialArchive($c,$outsider->id,'adjustment_document',$eventId);
                $this->fail('Foreign adjustment archive access.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
            $this->denied(fn()=>$vault->readCommercialArchive($c,$unscopedPoster->id,'adjustment_document',$eventId));

            DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->update(['counterparty_ref'=>'SYN-PART-999']);
            $this->denied(fn()=>$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref));
            $this->denied(fn()=>$vault->readCommercialArchive($c,$reviewer->id,'adjustment_document',$eventId));
            DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->update(['counterparty_ref'=>null]);
            $this->assertSame($matched,$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref));
            DB::table('journals')->where('id',$jid)->update(['posted_by'=>$a]);
            $this->denied(fn()=>$plans->journalEvidence($c,$reviewer->id,$sourceKind,$sourceId,$ref));
            DB::table('journals')->where('id',$jid)->update(['posted_by'=>$poster->id]);
            if ($index===0) {
                $advanceEvent=$eventId;
                $this->denied(fn()=>$settlement->applyReceivableCorrection($c,$documentWriter->id,$item,$eventId));
                $this->denied(fn()=>$settlement->advanceReceipt($c,$bankWriter->id,$eventId,$bank,'SYN-BTX-6302'));
                $receipt=$settlement->advanceReceipt($c,$bankReader->id,$eventId,$bank,'SYN-BTX-6301');
                $this->assertFalse($receipt['linked']);
                $this->assertSame(30000,$receipt['target']['taxProjection']['grossCents']);
                $this->assertSame(24590,$receipt['target']['taxProjection']['netCents']);
                $this->assertSame(5410,$receipt['target']['taxProjection']['taxCents']);
                $this->assertFalse($receipt['target']['bankConfirmed']);
                $this->assertFalse($receipt['target']['taxFiled']);
                $this->denied(fn()=>$settlement->advanceReceipt($c,$bankReader->id,$eventId,$bank,'SYN-BTX-6301','apply',$receipt['snapshot']));
                $this->denied(fn()=>$settlement->advanceReceipt($c,$bankWriter->id,$eventId,$bank,'SYN-BTX-6301','apply',str_repeat('0',64)));
                // Switch to a fresh authenticated test session; preserve real middleware.
                $this->flushSession();
                \Illuminate\Support\Facades\Auth::forgetGuards();
                $this->actingAs($bankWriter,'web')->withSession(['active_company_id'=>$c]);
                $advanceUrl='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$eventId.'/advance/'.$bank.'/SYN-BTX-6301';
                $this->getJson($advanceUrl)->assertOk()->assertJsonPath('data.snapshot',$receipt['snapshot']);
                $this->postJson($advanceUrl,['snapshot'=>$receipt['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
                $linked=$this->postJson($advanceUrl,['snapshot'=>$receipt['snapshot'],'confirmed'=>true])->assertOk()->json('data');
                $this->flushSession();
                \Illuminate\Support\Facades\Auth::forgetGuards();
                $this->actingAs($documentWriter,'web')->withSession(['active_company_id'=>$c]);
                $this->assertTrue($linked['linked']);
                $this->assertTrue($settlement->advanceReceipt($c,$bankReader->id,$eventId,$bank,'SYN-BTX-6301')['replayed']);
                $this->denied(fn()=>$settlement->advanceReceipt($c,$bankWriter->id,$eventId,$bank,'SYN-BTX-6303'));
                $this->denied(fn()=>$settlement->advanceReceipt($c,$outsider->id,$eventId,$bank,'SYN-BTX-6301'));
                $overview=$settlement->bankStatementOverview($c,$bankReader->id,'SYN-BST-6301','2026-11-30');
                $this->assertSame('advance_linked',$overview['rows'][0]['status']);
                $this->assertSame(30000,$overview['totals']['advanceInflowCents']);
                $this->assertSame(30000,$overview['assignmentTotals']['advanceLinkedCents']);
                $this->assertSame(59999,$overview['assignmentTotals']['unassignedInflowCents']);
                $this->assertSame(0,$overview['assignmentTotals']['allocatedInflowCents']);
                $this->denied(fn()=>$settlement->linkBankPayment($c,$bankWriter->id,$bank,'SYN-BTX-6301',$receivableEntry,'preview'));
                // The reserved advance transaction must not create an ordinary payment link.
                $this->assertDatabaseCount('qa_bank_payment_links',0);
                $bankLine=(int)DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->value('id');
                DB::table('journal_entries')->where('id',$bankLine)->update(['debit'=>299.99]);
                $this->denied(fn()=>$settlement->advanceReceipt($c,$bankReader->id,$eventId,$bank,'SYN-BTX-6301'));
                DB::table('journal_entries')->where('id',$bankLine)->update(['debit'=>300]);
                $this->assertSame($linked['snapshot'],$settlement->advanceReceipt($c,$bankReader->id,$eventId,$bank,'SYN-BTX-6301')['snapshot']);

            } else {
                $correctionEvents[]=$eventId;
                $p=$settlement->applyReceivableCorrection($c,$reviewer->id,$item,$eventId);
                $this->denied(fn()=>$settlement->applyReceivableCorrection($c,$reviewer->id,$item,$eventId,'apply',$p['snapshot']));
                $this->denied(fn()=>$settlement->applyReceivableCorrection($c,$outsider->id,$item,$eventId));
                $this->denied(fn()=>$settlement->applyReceivableCorrection($c,$documentWriter->id,$item,$eventId,'apply',str_repeat('0',64)));
                $creditEntry=(int)DB::table('journal_entries')->where('journal_id',$jid)->where('account_id',$accounts['synthetic_receivable'])->value('id');
                $this->denied(fn()=>$settlement->paymentReconciliation($c,$reviewer->id,[$creditEntry]));
                if ($index===2) {
                    // A genuine synthetic payment competes for the same remaining capacity.
                    $payment=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
                        'number'=>'SYN-PAY-6201','posting_date'=>'2026-11-15','description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$poster->id]);
                    DB::table('journal_entries')->insert(['journal_id'=>$payment,'line_no'=>1,'account_id'=>$accounts['synthetic_bank'],'debit'=>335.58,'credit'=>0]);
                    $paymentEntry=DB::table('journal_entries')->insertGetId(['journal_id'=>$payment,'line_no'=>2,
                        'account_id'=>$accounts['synthetic_receivable'],'debit'=>0,'credit'=>335.58,'counterparty_ref'=>'SYN-PART-'.$partner]);
                    $posting->execute($payment,$poster->id);
                    $this->denied(fn()=>$settlement->allocate($c,$reviewer->id,$item,$paymentEntry,33558,'SYN-SET-6201','preview'));
                    $allocation=$settlement->allocate($c,$reviewer->id,$item,$paymentEntry,1,'SYN-SET-6201','preview');
                    $settlement->allocate($c,$reviewer->id,$item,$paymentEntry,1,'SYN-SET-6201','apply',$allocation['snapshot']);
                    $this->denied(fn()=>$settlement->applyReceivableCorrection($c,$documentWriter->id,$item,$eventId,'apply',$p['snapshot']));
                    $reversal=$settlement->reverseAllocation($c,$reviewer->id,'SYN-SET-6201','SYN-REV-6201','2026-11-15',$fy,$period,'preview');
                    $settlement->reverseAllocation($c,$reviewer->id,'SYN-SET-6201','SYN-REV-6201','2026-11-15',$fy,$period,'apply',$reversal['snapshot']);
                    $p=$settlement->applyReceivableCorrection($c,$documentWriter->id,$item,$eventId);
                }
                $correctionUrl='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$eventId.'/receivable/'.$item;
                $this->getJson($correctionUrl)->assertOk()->assertJsonPath('data.snapshot',$p['snapshot']);
                $this->postJson($correctionUrl,['snapshot'=>$p['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
                $applied=$this->postJson($correctionUrl,['snapshot'=>$p['snapshot'],'confirmed'=>true])->assertOk()->json('data');
                $this->assertTrue($applied['applied']);
                $this->assertSame($index===1?33557:0,$applied['remainingAfterCents']);
                $this->assertSame($applied['remainingAfterCents'],$settlement->ageing($c,$reviewer->id,[$item],$date)['rows'][0]['remainingCents']);
                $this->denied(fn()=>$settlement->applyReceivableCorrection($c,$documentWriter->id,$item,$eventId,'apply',$p['snapshot']));
                if ($index===1) {
                    $year=$settlement->yearEndEvidence($c,$reviewer->id,[$item],[],'2026-01-01','2026-12-31');
                    $this->assertSame(33557,$year['remainingByItem'][$item]);
                    $this->assertCount(1,$year['corrections']);
                    $this->assertSame($eventId,$year['corrections'][0]['eventId']);
                    $this->assertSame([], $year['advanceClearings']);
                    $this->denied(fn()=>$settlement->yearEndEvidence($c,$reviewer->id,[$item],[],'2026-01-01','2026-11-14'));
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockWriter->id,$eventId));
                } else {
                    $previewReturn=$stock->qaReturnReceipt($c,$stockReader->id,$eventId);
                    $this->assertSame([2,1],$previewReturn['input']['source']['quantities']);
                    $this->assertSame([2460000,12345670000],array_column($previewReturn['lines'],'movementValue'));
                    $this->assertFalse($previewReturn['stockChanged']);
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockReader->id,$eventId,'apply',$previewReturn['snapshot']));
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$outsider->id,$eventId));
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockWriter->id,$eventId,'apply',str_repeat('0',64)));
                    $this->assertTrue($previewReturn['requiresApproval']);
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockWriter->id,$eventId,'apply',$previewReturn['snapshot']));
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockWriter->id,$eventId,'approve',$previewReturn['snapshot']));
                    $approvedReturn=$stock->qaReturnReceipt($c,$stockApprover->id,$eventId,'approve',$previewReturn['snapshot']);
                    $this->assertSame('approved',$approvedReturn['status']);
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockApprover->id,$eventId,'apply',$previewReturn['snapshot']));
                    $this->flushSession();
                    \Illuminate\Support\Facades\Auth::forgetGuards();
                    $this->actingAs($stockWriter,'web')->withSession(['active_company_id'=>$c]);
                    $returnUrl='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$eventId.'/stock-return';
                    $this->getJson($returnUrl)->assertOk()->assertJsonPath('data.status','approved')
                        ->assertJsonPath('data.snapshot',$previewReturn['snapshot']);
                    $this->postJson($returnUrl,['action'=>'apply','snapshot'=>$previewReturn['snapshot'],'confirmed'=>true,'product'=>999])->assertUnprocessable();
                    $result=$this->postJson($returnUrl,['action'=>'apply','snapshot'=>$previewReturn['snapshot'],'confirmed'=>true])->assertOk()->json('data');
                    $this->flushSession();
                    \Illuminate\Support\Facades\Auth::forgetGuards();
                    $this->actingAs($documentWriter,'web')->withSession(['active_company_id'=>$c]);
                    $this->assertTrue($result['qaLedgerChanged']);
                    $this->assertTrue($stock->qaReturnReceipt($c,$stockWriter->id,$eventId,'apply',$previewReturn['snapshot'])['replayed']);
                    $this->assertSame(20000,$stock->qaReadPosition($c,$stockReader->id,$products[0],$wh,$loc)['quantity']);
                    $this->assertSame(2460000,$stock->qaReadPosition($c,$stockReader->id,$products[0],$wh,$loc)['value']);
                    $this->assertSame(10000,$stock->qaReadPosition($c,$stockReader->id,$products[1],$wh,$loc)['quantity']);
                    $this->assertSame(12345670000,$stock->qaReadPosition($c,$stockReader->id,$products[1],$wh,$loc)['value']);
                    $this->assertDatabaseCount('inventory_movements',0);
                    $this->assertDatabaseCount('inventory_balances',0);
                    $originalRow=DB::table('qa_valuation_operations')->where('reference',$issueApplied['input']['reference'])->first();
                    DB::table('qa_valuation_operations')->where('id',$originalRow->id)->update(['snapshot'=>str_repeat('0',64)]);
                    $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockReader->id,$eventId));
                    DB::table('qa_valuation_operations')->where('id',$originalRow->id)->update(['snapshot'=>$originalRow->snapshot]);
                }

            }

        }
        $this->withSession(['active_company_id'=>$other->id])->getJson($url)->assertForbidden();
        $this->withSession(['active_company_id'=>$c]);
        config(['finai.synthetic_commercial_adjustment_plans_enabled'=>false]);
        $this->getJson($url)->assertNotFound();
        config(['finai.synthetic_commercial_adjustment_plans_enabled'=>true]);
        $this->assertDatabaseCount('journals',5);
        $this->assertDatabaseCount('synthetic_documents',3);
        $this->assertSame([],$vault->listMetadata($reviewer->id,$c));
        $this->assertDatabaseCount('issued_invoices',3);
        $this->assertDatabaseCount('open_items',1);
        $this->assertSame(2,DB::table('audit_logs')->where('event_type','synthetic_adjustment.receivable_applied')->count());
        $this->assertSame(0,$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $this->denied(fn()=>$settlement->ageing($c,$reviewer->id,[$item],'2026-11-15'));
        DB::table('journal_entries')->where('id',$receivableEntry)->update(['counterparty_ref'=>'SYN-PART-999']);
        $this->denied(fn()=>$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30'));
        DB::table('journal_entries')->where('id',$receivableEntry)->update(['counterparty_ref'=>'SYN-PART-'.$partner]);
        $this->denied(fn()=>$plans->journalEvidence($c,$outsider->id,'issued_invoice',$iid,'SYN-PLAN-3'));
        $this->denied(fn()=>$plans->journalEvidence($c,$reviewer->id,'issued_invoice',$iid,'SYN-PLAN-6'));
        $compensator=$this->actor($company,'correction-compensator',['quotes.read','orders.read','invoices.read','invoices.write',
            'invoices.approve','ledger.post','inventory.read','inventory.write','inventory.approve']);
        [$creditEvent,$returnEvent]=$correctionEvents;
        $returnEvidence=$settlement->commercialReturnEvidence($c,$compensator->id,$item,$returnEvent);
        $this->assertSame(-33557,$returnEvidence['grossCorrectionCents']);
        $this->assertSame(33557,$returnEvidence['netReceivableReductionCents']);
        $this->assertSame(12348130000,$returnEvidence['netRestoredCostValue']);
        $this->assertSame(100000000,$returnEvidence['stockValueScale']);
        $this->assertSame([2,1],array_column($returnEvidence['stockLines'],'returnedPieces'));
        $this->assertSame([0,0],array_column($returnEvidence['stockLines'],'compensatedPieces'));
        $this->assertFalse($returnEvidence['costOfSalesPosted']);
        $cost=$returnEvidence['costProjection'];
        $this->assertSame(12348,$cost['receiptCents']);
        $this->assertSame(130000,$cost['receiptRoundingResidualValue']);
        $this->assertSame([['role'=>'inventory_stock','debitCents'=>12348,'creditCents'=>0],
            ['role'=>'cost_of_goods_sold','debitCents'=>0,'creditCents'=>12348]],$cost['receiptLines']);
        $this->assertSame([],$cost['compensationLines']);
        $this->assertFalse($cost['originalCostPostingVerified']);
        $this->assertFalse($cost['accountMappingVerified']);
        $this->assertFalse($cost['postingAllowed']);
        $round=\App\Domain\Inventory\ReturnCostJournalProjection::class;
        $this->assertSame(0,$round::project(499999,false)['receiptCents']);
        $this->assertSame([], $round::project(499999,true)['compensationLines']);
        $this->assertSame(1,$round::project(500000,false)['receiptCents']);
        $this->assertSame(-500000,$round::project(500000,false)['receiptRoundingResidualValue']);
        $this->denied(fn()=>$round::project(-1,false));
        $this->assertSame($previewReturn['snapshot'],$returnEvidence['returnSnapshot']);
        $this->denied(fn()=>$settlement->commercialReturnEvidence($c,$reviewer->id,$item,$returnEvent));
        $this->denied(fn()=>$settlement->commercialReturnEvidence($c,$outsider->id,$item,$returnEvent));
        $this->denied(fn()=>$settlement->commercialReturnEvidence($c,$compensator->id,$item,$creditEvent));
        $returnEvidenceUrl='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$returnEvent.'/receivable/'.$item.'/return-evidence';
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($compensator,'web')->withSession(['active_company_id'=>$c]);
        $this->getJson($returnEvidenceUrl)->assertOk()->assertHeader('Cache-Control','no-store, private')
            ->assertJsonPath('data.snapshot',$returnEvidence['snapshot']);
        $this->getJson($returnEvidenceUrl.'?amount=1')->assertUnprocessable();
        $this->postJson($returnEvidenceUrl,['confirmed'=>true])->assertStatus(405);
        $this->withSession(['active_company_id'=>$other->id])->getJson($returnEvidenceUrl)->assertForbidden();
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($reviewer,'web')->withSession(['active_company_id'=>$c]);
        $this->getJson($returnEvidenceUrl)->assertStatus(409);
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($documentWriter,'web')->withSession(['active_company_id'=>$c]);
        $taxReviewer=$this->actor($company,'commercial-tax-reviewer',['quotes.read','invoices.read','ledger.post','bank.read','tax.read','tax.prepare']);
        $taxArgs=[$c,$taxReviewer->id,$item,$advanceEvent,$bank,'SYN-BTX-6301','2026-11-01','2026-11-30'];
        $tax=$settlement->commercialTaxEvidence(...$taxArgs);
        $this->assertSame(['netCents'=>-55009,'taxCents'=>-12102,'grossCents'=>-67111],$tax['correctionTotals']);
        $this->assertSame(['credit','return'],array_column($tax['correctionMovements'],'kind'));
        $this->assertSame(5410,$tax['advanceProjection']['taxCents']);
        $this->assertFalse($tax['advanceProjection']['taxPosted']);
        $this->assertFalse($tax['submissionAllowed']);
        $this->assertSame($tax,$settlement->commercialTaxEvidence(...$taxArgs));
        $this->denied(fn()=>$settlement->commercialTaxEvidence($c,$bankReader->id,$item,$advanceEvent,$bank,'SYN-BTX-6301','2026-11-01','2026-11-30'));
        $this->denied(fn()=>$settlement->commercialTaxEvidence($c,$outsider->id,$item,$advanceEvent,$bank,'SYN-BTX-6301','2026-11-01','2026-11-30'));
        $this->denied(fn()=>$settlement->commercialTaxEvidence($c,$taxReviewer->id,$item,$advanceEvent,$bank,'SYN-BTX-6302','2026-11-01','2026-11-30'));
        $taxUrl='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$advanceEvent.'/advance/'.$bank.'/SYN-BTX-6301/tax-evidence/'.$item.'/2026-11';
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($taxReviewer,'web')->withSession(['active_company_id'=>$c]);
        $this->getJson($taxUrl)->assertOk()->assertHeader('Cache-Control','no-store, private')->assertJsonPath('data.snapshot',$tax['snapshot']);
        $this->getJson($taxUrl.'?amount=1')->assertUnprocessable();
        $this->postJson($taxUrl,['confirmed'=>true])->assertStatus(405);
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($bankReader,'web')->withSession(['active_company_id'=>$c]);
        $this->getJson($taxUrl)->assertStatus(409);
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($taxReviewer,'web')->withSession(['active_company_id'=>$c+1]);
        $this->getJson($taxUrl)->assertForbidden();
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($documentWriter,'web')->withSession(['active_company_id'=>$c]);
        $credit=$settlement->compensateCorrection($c,$reviewer->id,$item,$creditEvent,'2026-11-17');
        $this->assertSame(0,$credit['remainingBeforeCents']);$this->assertSame(33554,$credit['remainingAfterCents']);
        $this->assertNull($credit['stock']);
        $this->denied(fn()=>$settlement->compensateCorrection($c,$reviewer->id,$item,$creditEvent,'2026-11-17','apply',$credit['snapshot']));
        $this->denied(fn()=>$settlement->compensateCorrection($c,$documentWriter->id,$item,$creditEvent,'2026-11-17'));
        $this->denied(fn()=>$settlement->compensateCorrection($c,$approver->id,$item,$creditEvent,'2026-11-17'));
        $this->denied(fn()=>$settlement->compensateCorrection($c,$outsider->id,$item,$creditEvent,'2026-11-17'));
        $this->denied(fn()=>$settlement->compensateCorrection($c,$compensator->id,$item,$creditEvent,'2026-11-17','apply',str_repeat('0',64)));
        $creditDone=$settlement->compensateCorrection($c,$compensator->id,$item,$creditEvent,'2026-11-17','apply',$credit['snapshot']);
        $this->assertTrue($creditDone['applied']);
        $this->assertDatabaseHas('journals',['id'=>$credit['target']['adjustmentJournalId'],'status'=>'posted']);
        $this->assertDatabaseHas('journals',['id'=>$creditDone['journalId'],'number'=>'SYN-COR-REV-'.$creditEvent,'status'=>'posted']);
        $this->assertSame(33554,$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $this->denied(fn()=>$settlement->compensateCorrection($c,$compensator->id,$item,$creditEvent,'2026-11-17','apply',$credit['snapshot']));
        $this->denied(fn()=>app(\App\Application\Accounting\ReverseJournal::class)
            ->execute($creditDone['journalId'],$compensator->id,'SYN-COR-REV-999','2026-11-17'));
        $return=$settlement->compensateCorrection($c,$compensator->id,$item,$returnEvent,'2026-11-18');
        $this->assertSame(67111,$return['remainingAfterCents']);
        $this->assertSame([2460000,12345670000],array_column($return['stock']['lines'],'movementValue'));
        $pos=DB::table('qa_valuation_positions')->where('company_id',$c)->where('product_id',$products[0])->first();
        DB::table('qa_valuation_positions')->where('company_id',$c)->where('product_id',$products[0])->update(['version'=>$pos->version+1]);
        $this->denied(fn()=>$settlement->compensateCorrection($c,$compensator->id,$item,$returnEvent,'2026-11-18','apply',$return['snapshot']));
        $this->assertDatabaseCount('journals',6);
        $this->assertSame(33554,$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        DB::table('qa_valuation_positions')->where('company_id',$c)->where('product_id',$products[0])->update(['version'=>$pos->version]);
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($compensator,'web')->withSession(['active_company_id'=>$c]);
        $compUrl='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$returnEvent.'/receivable/'.$item.'/compensate/2026-11-18';
        $this->getJson($compUrl)->assertOk()->assertJsonPath('data.snapshot',$return['snapshot']);
        $this->postJson($compUrl,['snapshot'=>$return['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
        $returnDone=$this->postJson($compUrl,['snapshot'=>$return['snapshot'],'confirmed'=>true])->assertOk()->json('data');
        $this->assertTrue($returnDone['applied']);
        $this->assertSame(67111,$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $afterReturn=$settlement->commercialReturnEvidence($c,$compensator->id,$item,$returnEvent);
        $this->assertSame(0,$afterReturn['netReceivableReductionCents']);
        $this->assertSame(0,$afterReturn['netRestoredCostValue']);
        $inverseCost=$afterReturn['costProjection'];
        $this->assertSame($cost['receiptLines'],$inverseCost['receiptLines']);
        $this->assertSame([['role'=>'inventory_stock','debitCents'=>0,'creditCents'=>12348],
            ['role'=>'cost_of_goods_sold','debitCents'=>12348,'creditCents'=>0]],$inverseCost['compensationLines']);
        $this->assertSame(0,$inverseCost['netStockIncreaseCents']);
        $this->assertSame(0,$inverseCost['netRoundingResidualValue']);
        $this->assertSame([2,1],array_column($afterReturn['stockLines'],'compensatedPieces'));
        $this->assertSame($returnDone['journalId'],$afterReturn['compensation']['journalId']);
        $this->assertSame($returnEvidence['returnSnapshot'],$afterReturn['returnSnapshot']);
        $this->assertNotSame($returnEvidence['snapshot'],$afterReturn['snapshot']);
        $this->getJson($returnEvidenceUrl)->assertOk()->assertJsonPath('data.snapshot',$afterReturn['snapshot']);
        $afterTax=$settlement->commercialTaxEvidence(...$taxArgs);
        $this->assertSame(['netCents'=>0,'taxCents'=>0,'grossCents'=>0],$afterTax['correctionTotals']);
        $this->assertSame(['credit','return','compensation','compensation'],array_column($afterTax['correctionMovements'],'kind'));
        $this->assertSame($tax['advanceProjection'],$afterTax['advanceProjection']);
        $this->assertNotSame($tax['snapshot'],$afterTax['snapshot']);
        foreach ($products as $product) {
            $position=$stock->qaReadPosition($c,$stockReader->id,$product,$wh,$loc);
            $this->assertSame(0,$position['quantity']);$this->assertSame(0,$position['value']);
        }
        $this->denied(fn()=>$stock->qaReturnReceipt($c,$stockWriter->id,$returnEvent,'apply',$previewReturn['snapshot']));
        $this->assertDatabaseCount('journals',7);
        $this->assertDatabaseCount('inventory_movements',0);
        $this->assertSame(2,DB::table('audit_logs')->where('event_type','synthetic_adjustment.compensation_posted')->count());
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_inventory.return_compensated')->count());
        // Grouped P09 acceptance: preserve the entire commercial chain across an
        // actual SQLite file reopen, not just a second read of in-memory objects.
        $archiveHashes=[];
        foreach ([$advanceEvent,$creditEvent,$returnEvent] as $eventId)
            $archiveHashes[$eventId]=hash('sha256',$vault->readCommercialArchive($c,$reviewer->id,'adjustment_document',$eventId));
        $ageingBefore=$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30');
        $this->openCrmQaFile();
        $this->reopenCrmQaFile();
        $this->assertSame($ageingBefore,$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30'));
        $this->assertSame($afterReturn,$settlement->commercialReturnEvidence($c,$compensator->id,$item,$returnEvent));
        $this->assertSame($afterTax,$settlement->commercialTaxEvidence(...$taxArgs));
        // File readback is restricted to previously linked advance evidence; all bank writes remain memory-only.
        $this->denied(fn()=>$settlement->advanceReceipt($c,$taxReviewer->id,$advanceEvent,$bank,'SYN-BTX-6301','apply',str_repeat('0',64)));
        foreach ($archiveHashes as $eventId=>$sha)
            $this->assertSame($sha,hash('sha256',$vault->readCommercialArchive($c,$reviewer->id,'adjustment_document',$eventId)));
        foreach ($products as $product) {
            $position=$stock->qaReadPosition($c,$stockReader->id,$product,$wh,$loc);
            $this->assertSame(0,$position['quantity']);$this->assertSame(0,$position['value']);
        }
        $this->assertDatabaseCount('journals',7);
        $this->assertDatabaseCount('synthetic_documents',3);
        DB::table('journal_entries')->where('journal_id',$returnDone['journalId'])->where('line_no',1)->update(['credit'=>0]);
        $this->denied(fn()=>$settlement->ageing($c,$reviewer->id,[$item],'2026-11-30'));
        $this->denied(fn()=>$settlement->commercialTaxEvidence(...$taxArgs));
        $this->denied(fn()=>$settlement->commercialReturnEvidence($c,$compensator->id,$item,$returnEvent));

        DB::table('delivery_note_lines')->where('delivery_note_id',$d['documentId'])->where('line_no',1)->update(['quantity'=>4]);
        $this->denied(fn()=>$plans->plan($c,$a,'issued_invoice',$iid,'SYN-PLAN-6',$recurring));
        $this->denied(fn()=>$invoices->issue($c,$secondDraft['invoiceId'],$a,$secondDraft['snapshot']));
    }
}
