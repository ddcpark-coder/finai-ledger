<?php

namespace Tests\Feature;

use App\Application\Documents\SyntheticCommercialDocumentChain;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticAdvanceClearingTest extends TestCase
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

    public function test_advance_clearing_is_atomic_source_bound_and_shares_receivable_capacity(): void
    {
        config(['finai.synthetic_commercial_adjustment_plans_enabled'=>true,'finai.synthetic_issued_invoice_policy_enabled'=>true,
            'finai.synthetic_open_item_settlement_enabled'=>true,'finai.synthetic_bank_statement_enabled'=>true]);
        foreach (['2026_12_04_000001_create_qa_open_item_allocations.php','2026_12_04_000002_create_qa_open_item_reversals.php',
            '2026_12_05_000003_create_qa_bank_statement_tables.php','2026_12_05_000004_create_qa_bank_item_reviews.php',
            '2026_12_05_000005_create_qa_bank_link_revocations.php'] as $migration)
            $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/'.$migration,'--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic advance clearing','active'=>true]);
        $other=Company::create(['name'=>'Synthetic advance foreign','active'=>true]);
        $c=$company->id;$partner=$this->partner($company);
        $writer=$this->actor($company,'clearing-writer',['quotes.read','quotes.write','orders.read','orders.write','invoices.read','invoices.write','ledger.post','bank.read','bank.reconcile']);
        $poster=$this->actor($company,'clearing-poster',['quotes.read','invoices.read','ledger.post','bank.read']);
        $reader=$this->actor($company,'clearing-reader',['quotes.read','invoices.read','ledger.post','bank.read']);
        $unscoped=$this->actor($company,'clearing-unscoped',['ledger.post']);
        $reverser=$this->actor($company,'clearing-reverser',['quotes.read','invoices.read','invoices.write','ledger.post','bank.read']);
        $outsider=$this->actor($other,'clearing-outsider',['quotes.read','invoices.read','invoices.write','ledger.post','bank.read']);
        $a=$writer->id;
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c,'default_mode'=>'direct','overrides'=>'{}','version'=>1]);
        DB::table('invoice_sequences')->insert(['company_id'=>$c,'key'=>'sales_invoice','year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $fy=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$fy,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $accounts=[];
        foreach (['synthetic_bank','synthetic_customer_advance','synthetic_revenue','synthetic_vat_output','synthetic_receivable'] as $i=>$type) {
            $code=(string)(6500+$i);
            $accounts[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,'name'=>'Synthetic account '.$code,
                'type'=>$type,'requires_open_item'=>$type==='synthetic_receivable']);
        }
        $chain=app(SyntheticCommercialDocumentChain::class);
        $invoices=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $plans=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class);
        $settlement=app(\App\Application\Accounting\SyntheticOpenItemSettlement::class);
        $posting=app(\App\Application\Accounting\PostJournal::class);
        $items=[['quantity'=>3,'unitCents'=>3,'taxPermille'=>220],['quantity'=>2,'unitCents'=>27500,'taxPermille'=>220]];
        $makeInvoice=function(string $ref) use($chain,$invoices,$c,$a,$partner,$items,$accounts,$fy,$period,$posting,$poster) {
            $q=$chain->createDraft($c,$a,'quote',$partner,$ref,'2026-11-10','2026-11-30',$items);
            $chain->release($c,$a,'quote',$q['documentId'],$q['snapshot']);
            $chain->simulateCustomerAcceptance($c,$a,$q['documentId']);
            $pf=$chain->deriveDraft($c,$a,'proforma_invoice',$q['documentId'],'2026-11-11');
            $chain->release($c,$a,'proforma_invoice',$pf['documentId'],$pf['snapshot']);
            $o=$chain->deriveDraft($c,$a,'sales_order',$q['documentId'],'2026-11-11');
            $chain->release($c,$a,'sales_order',$o['documentId'],$o['snapshot']);
            $d=$chain->deriveDraft($c,$a,'delivery_note',$o['documentId'],'2026-11-12');
            $chain->release($c,$a,'delivery_note',$d['documentId'],$d['snapshot']);
            $draft=$invoices->createFromDelivery($c,$a,$d['documentId'],'SYN-OUT-'.$ref,'2026-11-12','2026-11-30');
            $iid=$draft['invoiceId'];$invoices->issue($c,$iid,$a,$draft['snapshot']);
            $j=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
                'number'=>'SYN-INV-'.$ref,'document_ref'=>'SYN-ADJ-SOURCE-'.$iid,'posting_date'=>'2026-11-12',
                'description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$a]);
            $entry=DB::table('journal_entries')->insertGetId(['journal_id'=>$j,'line_no'=>1,'account_id'=>$accounts['synthetic_receivable'],
                'debit'=>671.11,'credit'=>0,'counterparty_ref'=>'SYN-PART-'.$partner,'open_item_ref'=>'SYN-OI-'.$iid]);
            DB::table('journal_entries')->insert([
                ['journal_id'=>$j,'line_no'=>2,'account_id'=>$accounts['synthetic_revenue'],'debit'=>0,'credit'=>550.09],
                ['journal_id'=>$j,'line_no'=>3,'account_id'=>$accounts['synthetic_vat_output'],'debit'=>0,'credit'=>121.02],
            ]);
            $posting->execute($j,$poster->id);
            $item=DB::table('open_items')->insertGetId(['company_id'=>$c,'account_id'=>$accounts['synthetic_receivable'],
                'source_journal_entry_id'=>$entry,'counterparty_ref'=>'SYN-PART-'.$partner,'reference'=>'SYN-OI-'.$iid,
                'due_date'=>'2026-11-30','original_amount'=>671.11,'open_amount'=>671.11,'currency'=>'EUR','status'=>'open']);
            return [$pf['documentId'],$iid,$item];
        };
        [$pid,$iid,$item]=$makeInvoice('6501');
        // Same partner, date and amounts, but a different accepted quote must not match.
        [,,$wrongItem]=$makeInvoice('6502');
        $advance=['kind'=>'advance','date'=>'2026-11-11','grossCents'=>30000];
        $saved=$plans->plan($c,$a,'proforma_invoice',$pid,'SYN-PLAN-6501',$advance);
        $plans->plan($c,$a,'proforma_invoice',$pid,'SYN-PLAN-6501',$advance,'apply',$saved['snapshot']);
        $e=$plans->journalEvidence($c,$reader->id,'proforma_invoice',$pid,'SYN-PLAN-6501');
        $event=(int)substr($e['documentRef'],strlen('SYN-ADJ-PLAN-'));
        $workflow=$plans->journalWorkflow($c,$a,$event);
        $draft=$plans->journalWorkflow($c,$a,$event,'prepare',$workflow['snapshot']);
        $posting->execute($draft['evidence']['journalId'],$poster->id);
        $bank=$accounts['synthetic_bank'];
        $csv="transaction,date,partner,item_reference,amount_cents,currency\nSYN-BTX-6501,2026-11-11,SYN-PART-".$partner.",,30000,EUR";
        $import=$settlement->importBankStatement($c,$a,$bank,'SYN-BST-6501',$csv,'preview');
        $settlement->importBankStatement($c,$a,$bank,'SYN-BST-6501',$csv,'apply',$import['snapshot']);
        $this->denied(fn()=>$settlement->advanceClearing($c,$a,$item,$event));
        $receipt=$settlement->advanceReceipt($c,$a,$event,$bank,'SYN-BTX-6501');
        $settlement->advanceReceipt($c,$a,$event,$bank,'SYN-BTX-6501','apply',$receipt['snapshot']);
        $this->denied(fn()=>$settlement->advanceClearing($c,$a,$wrongItem,$event));
        $this->denied(fn()=>$settlement->advanceClearing($c,$outsider->id,$item,$event));
        $p=$settlement->advanceClearing($c,$reader->id,$item,$event);
        $this->assertSame('preview',$p['status']);
        $this->assertSame(67111,$p['remainingBeforeCents']);$this->assertSame(37111,$p['remainingAfterCents']);
        $this->assertSame([30000,0],array_column($p['target']['lines'],'debitCents'));
        $this->assertSame([0,30000],array_column($p['target']['lines'],'creditCents'));
        $this->denied(fn()=>$settlement->advanceClearing($c,$reader->id,$item,$event,'prepare',$p['snapshot']));
        $this->denied(fn()=>$settlement->advanceClearing($c,$a,$item,$event,'prepare',str_repeat('0',64)));
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        $url='/api/companies/'.$c.'/demo/archive-evidence/adjustment_document/'.$event.'/advance-clearing/'.$item;
        $this->actingAs($writer,'web')->withSession(['active_company_id'=>$other->id]);
        $this->getJson($url)->assertForbidden();
        $this->withSession(['active_company_id'=>$c]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.snapshot',$p['snapshot']);
        $this->postJson($url,['snapshot'=>$p['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
        $prepared=$this->postJson($url,['snapshot'=>$p['snapshot'],'confirmed'=>true])->assertOk()->json('data');
        $jid=$prepared['journalId'];
        $this->assertSame('draft_prepared',$prepared['status']);
        $this->assertSame(67111,$settlement->ageing($c,$reader->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $this->denied(fn()=>$posting->execute($jid,$a));
        $this->denied(fn()=>$posting->execute($jid,$unscoped->id));
        DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',2)->update(['counterparty_ref'=>'SYN-PART-999']);
        $this->denied(fn()=>$posting->execute($jid,$poster->id));
        DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',2)->update(['counterparty_ref'=>'SYN-PART-'.$partner]);
        $this->assertDatabaseHas('journals',['id'=>$jid,'status'=>'draft','posted_by'=>null]);
        $this->assertSame(0,DB::table('audit_logs')->where('event_type','synthetic_advance.clearing_applied')->count());
        $posting->execute($jid,$poster->id);
        $done=$settlement->advanceClearing($c,$reader->id,$item,$event);
        $this->assertSame('applied',$done['status']);$this->assertSame(37111,$done['currentRemainingCents']);
        $this->assertSame(37111,$settlement->ageing($c,$reader->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_advance.clearing_applied')->count());
        $this->denied(fn()=>$posting->execute($jid,$poster->id));
        $this->denied(fn()=>$settlement->advanceClearing($c,$a,$item,$event,'prepare',$p['snapshot']));
        $this->denied(fn()=>$settlement->advanceClearing($c,$a,$wrongItem,$event));
        $entry=(int)DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',2)->value('id');
        $this->denied(fn()=>$settlement->paymentReconciliation($c,$reader->id,[$entry]));
        $year=$settlement->yearEndEvidence($c,$reader->id,[$item,$wrongItem],[],'2026-01-01','2026-12-31');
        $shared=json_decode(file_get_contents(base_path('../tests/fixtures/r66-advance-clearing.json')),true,32,JSON_THROW_ON_ERROR);
        $this->assertSame('finai.advance.clearing.qa.v1',$shared['schema']);
        $this->assertTrue($shared['syntheticOnly']);
        $this->assertSame($shared['grossCents'],$p['target']['originalGrossCents']);
        $this->assertSame($shared['advanceCents'],$p['target']['amountCents']);
        $this->assertSame($shared['steps'][0]['expectedRemainingCents'],$year['remainingByItem'][$item]);
        $this->assertCount(1,$year['advanceClearings']);
        $this->assertNull($year['advanceClearings'][0]['reversal']);
        $this->denied(fn()=>$settlement->yearEndEvidence($c,$reader->id,[$wrongItem],[],'2026-01-01','2026-12-31'));
        $reverse=app(\App\Application\Accounting\ReverseJournal::class);
        $this->denied(fn()=>$reverse->execute($jid,$reverser->id,'SYN-ADV-REV-'.$event,'2026-11-14'));
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$a,$item,$event,'2026-11-14'));
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$poster->id,$item,$event,'2026-11-14'));
        $oldReversal=$settlement->advanceClearingReversal($c,$reverser->id,$item,$event,'2026-11-14');
        // A later synthetic payment cannot allocate more than the remaining receivable.
        $payment=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$fy,'accounting_period_id'=>$period,
            'number'=>'SYN-PAY-6501','posting_date'=>'2026-11-13','description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$a]);
        DB::table('journal_entries')->insert(['journal_id'=>$payment,'line_no'=>1,'account_id'=>$bank,'debit'=>371.12,'credit'=>0]);
        $pe=DB::table('journal_entries')->insertGetId(['journal_id'=>$payment,'line_no'=>2,'account_id'=>$accounts['synthetic_receivable'],
            'debit'=>0,'credit'=>371.12,'counterparty_ref'=>'SYN-PART-'.$partner]);
        $posting->execute($payment,$poster->id);
        $this->denied(fn()=>$settlement->allocate($c,$a,$item,$pe,37112,'SYN-SET-6501','preview'));
        $allocation=$settlement->allocate($c,$a,$item,$pe,37111,'SYN-SET-6501','preview');
        $settlement->allocate($c,$a,$item,$pe,37111,'SYN-SET-6501','apply',$allocation['snapshot']);
        $this->assertSame($shared['steps'][1]['expectedRemainingCents'],$settlement->advanceClearing($c,$reader->id,$item,$event)['currentRemainingCents']);
        $this->assertSame(0,$settlement->ageing($c,$reader->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_advance.clearing_applied')->count());
        $this->denied(fn()=>$settlement->yearEndEvidence($c,$reader->id,[$item],[$pe],'2026-01-01','2026-12-31'));
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$reverser->id,$item,$event,'2026-11-14','apply',$oldReversal['snapshot']));
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$reverser->id,$item,$event,'2026-11-12'));
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$reverser->id,$item,$event,'2026-12-01'));
        $reversal=$settlement->advanceClearingReversal($c,$reader->id,$item,$event,'2026-11-14');
        $this->assertSame(0,$reversal['remainingBeforeCents']);$this->assertSame(30000,$reversal['remainingAfterCents']);
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$reader->id,$item,$event,'2026-11-14','apply',$reversal['snapshot']));
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$outsider->id,$item,$event,'2026-11-14'));
        $this->flushSession();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->actingAs($reverser,'web')->withSession(['active_company_id'=>$c]);
        $reverseUrl=$url.'/reverse/2026-11-14';
        $this->getJson($reverseUrl)->assertOk()->assertJsonPath('data.snapshot',$reversal['snapshot']);
        $this->postJson($reverseUrl,['snapshot'=>$reversal['snapshot'],'confirmed'=>true,'amount'=>1])->assertUnprocessable();
        $applied=$this->postJson($reverseUrl,['snapshot'=>$reversal['snapshot'],'confirmed'=>true])->assertOk()->json('data');
        $rid=$applied['reversalJournalId'];
        $this->assertTrue($applied['applied']);
        $this->assertDatabaseHas('journals',['id'=>$jid,'status'=>'reversed']);
        $this->assertDatabaseHas('journals',['id'=>$rid,'reversal_of_id'=>$jid,'status'=>'posted']);
        $this->assertSame('reversed',$settlement->advanceClearing($c,$reader->id,$item,$event)['status']);
        $this->assertSame($shared['steps'][2]['expectedRemainingCents'],$settlement->ageing($c,$reader->id,[$item],'2026-11-30')['rows'][0]['remainingCents']);
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_advance.clearing_reversed')->count());
        $this->denied(fn()=>$settlement->advanceClearingReversal($c,$reverser->id,$item,$event,'2026-11-14','apply',$reversal['snapshot']));
        $this->denied(fn()=>$settlement->advanceClearing($c,$a,$item,$event,'prepare',$p['snapshot']));
        // Finish allocating the previously unassigned cent. Year-end evidence must include the storno.
        $last=$settlement->allocate($c,$a,$item,$pe,1,'SYN-SET-6502','preview',null,'2026-11-14',$fy,$period);
        $settlement->allocate($c,$a,$item,$pe,1,'SYN-SET-6502','apply',$last['snapshot'],'2026-11-14',$fy,$period);
        $year=$settlement->yearEndEvidence($c,$reader->id,[$item,$wrongItem],[$pe],'2026-01-01','2026-12-31');
        $this->assertSame($shared['steps'][3]['expectedRemainingCents'],$year['remainingByItem'][$item]);
        $this->assertSame($rid,$year['advanceClearings'][0]['reversal']['journalId']);
        $this->denied(fn()=>$settlement->yearEndEvidence($c,$reader->id,[$item,$wrongItem],[$pe],'2026-01-01','2026-11-13'));
        DB::table('journal_entries')->where('journal_id',$rid)->where('line_no',1)->update(['credit'=>299.99]);
        $this->denied(fn()=>$settlement->ageing($c,$reader->id,[$item],'2026-11-30'));
        DB::table('journal_entries')->where('journal_id',$rid)->where('line_no',1)->update(['credit'=>300]);
        DB::table('journal_entries')->where('journal_id',$jid)->where('line_no',1)->update(['debit'=>299.99]);
        $this->denied(fn()=>$settlement->ageing($c,$reader->id,[$item],'2026-11-30'));
    }
}
