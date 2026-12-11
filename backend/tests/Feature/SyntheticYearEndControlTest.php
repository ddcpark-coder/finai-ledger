<?php

namespace Tests\Feature;

use App\Application\Accounting\PostJournal;
use App\Application\Accounting\SyntheticYearEndControl;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticYearEndControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_ledger_reports_enabled'=>true]);
    }

    private function actor(int $company,string $name,array $permissions): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-year-'.$name,'name'=>'Synthetic year end']);
        foreach ($permissions as $key) {
            $p=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$p]);
        }
        $u->companies()->attach($company,['role_id'=>$role,'status'=>'active']);
        return $u->id;
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Invalid year-end evidence accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    private function journal(int $c,int $u,int $y,int $p,int $seq,string $date,array $lines,?string $ref=null,bool $post=true): int
    {
        $id=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$y,'accounting_period_id'=>$p,
            'number'=>'SYN-GL-J-'.$seq,'posting_date'=>$date,'document_ref'=>$ref,
            'description'=>'Synthetic isolated ledger journal','status'=>'draft','created_by'=>$u]);
        foreach ($lines as $i=>[$account,$d,$cr]) DB::table('journal_entries')->insert([
            'journal_id'=>$id,'line_no'=>$i+1,'account_id'=>$account,'debit'=>$d,'credit'=>$cr]);
        if ($post) app(PostJournal::class)->execute($id,$u);
        return $id;
    }

    public function test_allocated_payments_reduce_carry_forward_without_duplicate_items(): void
    {
        config(['finai.synthetic_open_item_settlement_enabled'=>true]);
        foreach (['2026_12_04_000001_create_qa_open_item_allocations.php',
            '2026_12_04_000002_create_qa_open_item_reversals.php'] as $m)
            $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/'.$m,'--force'=>true])->assertExitCode(0);
        $c=Company::create(['name'=>'Synthetic ledger report 4','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'allocated-writer',['ledger.read','ledger.post','ledger.close_period','bank.read','bank.reconcile']);
        $reader=$this->actor($c,'liquidity-limited',['ledger.read','ledger.post']);
        $years=[];$periods=[];
        foreach ([2026,2027] as $year) {
            $years[]=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
            $periods[]=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>end($years),
                'period_no'=>1,'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
        }
        [$y,$next]=$years;[$p,$np]=$periods;$a=[];
        foreach (['receivable','payable','equity','revenue','expense','bank'] as $i=>$type) {
            $code=(string)(3000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type,
                'requires_open_item'=>in_array($type,['receivable','payable'],true)]);
        }
        $items=[];$payments=[];
        $settle=app(\App\Application\Accounting\SyntheticOpenItemSettlement::class);
        foreach ([[1,100,60,'receivable'],[2,80,80,'receivable'],[3,70,40,'payable']] as [$seq,$amount,$paid,$type]) {
            $party=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner '.$seq]);
            $ar=$type==='receivable';
            $j=$this->journal($c,$u,$y,$p,$seq,'2026-12-01',
                $ar?[[$a[$type],$amount,0],[$a['revenue'],0,$amount]]:
                    [[$a[$type],0,$amount],[$a['expense'],$amount,0]],null,false);
            DB::table('journals')->where('id',$j)->update(['number'=>'SYN-INV-'.$seq,'description'=>'Synthetic isolated journal']);
            $entry=DB::table('journal_entries')->where('journal_id',$j)->where('line_no',1)->value('id');
            DB::table('journal_entries')->where('id',$entry)->update(['partner_id'=>$party,
                'counterparty_ref'=>'SYN-PART-'.$seq,'open_item_ref'=>'SYN-OI-'.$seq]);
            app(PostJournal::class)->execute($j,$u);
            $item=DB::table('open_items')->insertGetId(['company_id'=>$c,'account_id'=>$a[$type],'partner_id'=>$party,
                'source_journal_entry_id'=>$entry,'counterparty_ref'=>'SYN-PART-'.$seq,'reference'=>'SYN-OI-'.$seq,
                'due_date'=>$seq===3?'2026-12-25':'2026-12-15','original_amount'=>$amount,'open_amount'=>$amount,'currency'=>'EUR','status'=>'open']);
            $items[]=$item;
            $pj=$this->journal($c,$u,$y,$p,$seq+10,'2026-12-20',
                $ar?[[$a[$type],0,$paid],[$a['bank'],$paid,0]]:
                    [[$a[$type],$paid,0],[$a['bank'],0,$paid]],null,false);
            DB::table('journals')->where('id',$pj)->update(['number'=>'SYN-PAY-'.$seq,'description'=>'Synthetic isolated journal']);
            $payment=DB::table('journal_entries')->where('journal_id',$pj)->where('line_no',1)->value('id');
            DB::table('journal_entries')->where('id',$payment)->update(['partner_id'=>$party,'counterparty_ref'=>'SYN-PART-'.$seq]);
            app(PostJournal::class)->execute($pj,$u);$payments[]=$payment;
            $plan=$settle->allocate($c,$u,$item,$payment,$paid*100,'SYN-SET-'.$seq,'preview');
            $settle->allocate($c,$u,$item,$payment,$paid*100,'SYN-SET-'.$seq,'apply',$plan['snapshot']);
        }
        $liquidity=app(\App\Application\Accounting\SyntheticLiquidityControl::class);
        $argsL=[$c,$u,$y,'2026-12-31',30,7500,$a['bank'],7000];
        $l=$liquidity->preview(...$argsL);
        $this->assertSame(10000,$l['bookedBankTotalCents']);
        $this->assertSame(3000,$l['expectedReceiptsCents']);
        $this->assertSame(3000,$l['duePayablesCents']);
        $this->assertSame(10000,$l['forecastClosingCents']);
        $this->assertSame(3000,$l['proposedPaymentTotalCents']);
        $this->assertSame(7000,$l['bankAfterProposalsCents']);
        $this->assertSame([$items[0]],array_column($l['overdueReminderPreviews'],'itemId'));
        $this->assertSame(16,$l['overdueReminderPreviews'][0]['daysOverdue']);
        $this->assertSame([$items[2]],array_column($l['duePaymentProposals'],'itemId'));
        $this->assertFalse($l['paymentAllowed']);
        $this->assertFalse($l['sendAllowed']);
        $this->assertSame($l,$liquidity->preview(...$argsL));
        $sepa=app(\App\Application\Accounting\SyntheticSepaBatch::class);
        $argsS=[$c,$u,$y,'2026-12-31',$a['bank'],7000,'SYN-SEPA-1'];
        $batch=$sepa->preview(...$argsS);
        $this->assertSame(1,$batch['paymentCount']);
        $this->assertSame(3000,$batch['totalCents']);
        $this->assertSame($items[2],$batch['items'][0]['itemId']);
        $this->assertSame('SYN-PART-3',$batch['items'][0]['recipientToken']);
        $this->assertFalse($batch['paymentAllowed']);
        $this->assertFalse($batch['officialSchemaValidated']);
        $xml=$sepa->exportQaXml(...[...$argsS,$batch['snapshot']]);
        $doc=new \DOMDocument();
        $this->assertTrue($doc->loadXML($xml,LIBXML_NONET));
        $this->assertSame('urn:finai:qa:sepa-control:1',$doc->documentElement->namespaceURI);
        $this->assertSame('NOT_FOR_SUBMISSION',$doc->documentElement->localName);
        $this->assertSame('30.00',$doc->getElementsByTagNameNS('urn:finai:qa:sepa-control:1','ControlSumEUR')->item(0)->textContent);
        $this->assertSame('30.00',$doc->getElementsByTagNameNS('urn:finai:qa:sepa-control:1','AmountEUR')->item(0)->textContent);
        $this->assertSame($xml,$sepa->exportQaXml(...[...$argsS,$batch['snapshot']]));
        $this->denied(fn()=>$sepa->exportQaXml(...[...$argsS,str_repeat('0',64)]));
        $blocked=[$c,$u,$y,'2026-12-31',$a['bank'],8000,'SYN-SEPA-1'];
        $empty=$sepa->preview(...$blocked);
        $this->assertSame(0,$empty['paymentCount']);
        $this->denied(fn()=>$sepa->exportQaXml(...[...$blocked,$empty['snapshot']]));
        $this->denied(fn()=>$sepa->preview($c,$reader,$y,'2026-12-31',$a['bank'],7000,'SYN-SEPA-1'));

        $conservative=$liquidity->preview($c,$u,$y,'2026-12-31',30,5000,$a['bank'],8000);
        $this->assertSame(9000,$conservative['forecastClosingCents']);
        $this->assertSame(0,$conservative['proposedPaymentTotalCents']);
        $this->assertSame(10000,$conservative['bankAfterProposalsCents']);
        $future=$liquidity->preview($c,$u,$y,'2026-12-20',14,10000,$a['bank'],7000);
        $this->assertSame(['2026-12-20','2026-12-25'],array_column($future['forecast'],'date'));
        $this->assertSame([14000,11000],array_column($future['forecast'],'forecastClosingCents'));
        $this->assertSame([],$future['duePaymentProposals']);
        $this->denied(fn()=>$liquidity->preview($c,$reader,$y,'2026-12-31',30,7500,$a['bank'],7000));
        $this->denied(fn()=>$liquidity->preview($c,$u,$y,'2026-12-19',30,7500,$a['bank'],7000));
        $this->denied(fn()=>$liquidity->preview($c,$u,$y,'2026-12-31',30,7500,$a['equity'],7000));
        $this->assertDatabaseCount('journals',6);
        $this->assertDatabaseCount('audit_logs',9);
        // Reverse a payment allocation, refuse an incomplete cut-off, then reallocate exactly.
        $rev=$settle->reverseAllocation($c,$u,'SYN-SET-1','SYN-REV-1','2026-12-21',$y,$p,'preview');
        $settle->reverseAllocation($c,$u,'SYN-SET-1','SYN-REV-1','2026-12-21',$y,$p,'apply',$rev['snapshot']);
        $this->denied(fn()=>$settle->yearEndEvidence($c,$u,$items,$payments,'2026-01-01','2026-12-31'));
        $again=$settle->allocate($c,$u,$items[0],$payments[0],6000,'SYN-SET-4','preview',null,'2026-12-22',$y,$p);
        $settle->allocate($c,$u,$items[0],$payments[0],6000,'SYN-SET-4','apply',$again['snapshot'],'2026-12-22',$y,$p);
        $this->denied(fn()=>$settle->yearEndEvidence($c,$u,$items,$payments,'2026-01-01','2026-12-21'));
        $e=$settle->yearEndEvidence($c,$u,$items,$payments,'2026-01-01','2026-12-31');
        $this->assertSame(4000,$e['remainingByItem'][$items[0]]);
        $this->assertCount(4,$e['allocations']);
        $this->assertCount(1,$e['allocationReversals']);
        $this->assertSame($rev['snapshot'],$e['allocationReversals'][0]['snapshot']);
        $this->assertSame($rev['snapshot'],$e['allocations'][0]['reversalSnapshot']);
        DB::table('qa_open_item_reversals')->where('reference','SYN-REV-1')->update(['snapshot'=>str_repeat('0',64)]);
        $this->denied(fn()=>$settle->yearEndEvidence($c,$u,$items,$payments,'2026-01-01','2026-12-31'));
        DB::table('qa_open_item_reversals')->where('reference','SYN-REV-1')->update(['snapshot'=>$rev['snapshot']]);
        DB::table('accounting_periods')->where('id',$p)->update(['status'=>'closed']);
        DB::table('fiscal_years')->where('id',$y)->update(['status'=>'closed']);
        $s=app(SyntheticYearEndControl::class);$args=[$c,$u,$y,$next,$a['equity']];
        $this->denied(fn()=>$s->previewWithOpenItems(...$args));
        $r=$s->previewWithSettlements(...$args);
        $this->assertSame(11000,$r['profitCents']);
        $this->assertSame(4000,$r['subledger']['receivableCents']);
        $this->assertSame(3000,$r['subledger']['payableCents']);
        $this->assertSame([4000,0,3000],array_column($r['subledger']['items'],'openCents'));
        $this->assertSame(['partial','closed','partial'],array_column($r['subledger']['items'],'status'));
        $this->assertSame($items,array_column($r['subledger']['items'],'openItemId'));
        $this->assertSame(['debitCents'=>14000,'creditCents'=>14000],$r['openingTotals']);
        $this->assertCount(4,$r['subledger']['settlementEvidence']['allocations']);
        $this->assertSame($e['allocationReversals'],$r['subledger']['settlementEvidence']['allocationReversals']);
        $this->assertSame($r,$s->previewWithSettlements(...$args));
        $row=DB::table('qa_open_item_allocations')->where('reference','SYN-SET-1')->first();
        DB::table('qa_open_item_allocations')->where('id',$row->id)->update(['cents'=>5900]);
        $this->denied(fn()=>$s->previewWithSettlements(...$args));
        $this->denied(fn()=>$liquidity->preview(...$argsL));
        $this->denied(fn()=>$sepa->exportQaXml(...[...$argsS,$batch['snapshot']]));
        DB::table('qa_open_item_allocations')->where('id',$row->id)->update(['cents'=>6000]);
        $id=$this->journal($c,$u,$next,$np,30,'2027-01-01',[
            [$a['receivable'],40,0],[$a['bank'],100,0],[$a['payable'],0,30],[$a['equity'],0,110]],'SYN-GL-OPEN-'.$y);
        $v=$s->verifyOpeningWithSettlements(...[...$args,$id,$r['snapshot']]);
        $this->assertTrue($v['fixtureSubledgerMatched']);
        $this->assertSame($r,$v['plan']);
        $this->assertDatabaseCount('open_items',3);
        $this->assertDatabaseCount('qa_open_item_allocations',4);
        $this->assertDatabaseCount('qa_open_item_reversals',1);
        $this->assertDatabaseCount('journals',7);
        $this->assertDatabaseCount('audit_logs',12);
    }

    public function test_unsettled_subledger_carry_forward_reconciles_without_duplicate_items(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 3','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'subledger-writer',['ledger.read','ledger.post','ledger.close_period']);
        $years=[];$periods=[];
        foreach ([2026,2027] as $year) {
            $years[]=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
            $periods[]=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>end($years),
                'period_no'=>1,'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
        }
        [$y,$next]=$years;[$p,$np]=$periods;$a=[];
        foreach (['receivable','payable','equity','revenue','expense'] as $i=>$type) {
            $code=(string)(2000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type,
                'requires_open_item'=>in_array($type,['receivable','payable'],true)]);
        }
        $items=[];$entries=[];
        foreach ([[1,100,'receivable'],[2,80,'receivable'],[3,70,'payable']] as [$seq,$amount,$type]) {
            $party=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner '.$seq]);
            $receivable=$type==='receivable';
            $j=$this->journal($c,$u,$y,$p,$seq,'2026-12-01',
                $receivable?[[$a[$type],$amount,0],[$a['revenue'],0,$amount]]:
                    [[$a[$type],0,$amount],[$a['expense'],$amount,0]],null,false);
            $entry=DB::table('journal_entries')->where('journal_id',$j)->where('line_no',1)->value('id');
            $entries[]=$entry;
            DB::table('journal_entries')->where('id',$entry)->update(['partner_id'=>$party,
                'counterparty_ref'=>'SYN-PART-'.$seq,'open_item_ref'=>'SYN-OI-'.$seq]);
            app(PostJournal::class)->execute($j,$u);
            $items[]=DB::table('open_items')->insertGetId(['company_id'=>$c,'account_id'=>$a[$type],'partner_id'=>$party,
                'source_journal_entry_id'=>$entry,'counterparty_ref'=>'SYN-PART-'.$seq,'reference'=>'SYN-OI-'.$seq,
                'due_date'=>'2027-01-15','original_amount'=>$amount,'open_amount'=>$amount,'currency'=>'EUR','status'=>'open']);
        }
        DB::table('accounting_periods')->where('id',$p)->update(['status'=>'closed']);
        DB::table('fiscal_years')->where('id',$y)->update(['status'=>'closed']);
        $s=app(SyntheticYearEndControl::class);$args=[$c,$u,$y,$next,$a['equity']];
        $this->denied(fn()=>$s->preview(...$args));
        $r=$s->previewWithOpenItems(...$args);
        $this->assertSame(11000,$r['profitCents']);
        $this->assertSame(18000,$r['subledger']['receivableCents']);
        $this->assertSame(7000,$r['subledger']['payableCents']);
        $this->assertSame($items,array_column($r['subledger']['items'],'openItemId'));
        $this->assertSame($entries,array_column($r['subledger']['items'],'sourceEntryId'));
        $this->assertSame(['debitCents'=>18000,'creditCents'=>18000],$r['openingTotals']);
        $this->assertCount(3,$r['openingLines']);
        $this->assertTrue($r['subledger']['existingItemIdsRetained']);
        $this->assertFalse($r['subledger']['createsNewItems']);
        $this->assertSame($r,$s->previewWithOpenItems(...$args));
        DB::table('open_items')->where('id',$items[0])->update(['open_amount'=>99]);
        $this->denied(fn()=>$s->previewWithOpenItems(...$args));
        DB::table('open_items')->where('id',$items[0])->update(['open_amount'=>100]);
        DB::table('open_items')->where('id',$items[1])->update(['source_journal_entry_id'=>$entries[0]]);
        $this->denied(fn()=>$s->previewWithOpenItems(...$args));
        DB::table('open_items')->where('id',$items[1])->update(['source_journal_entry_id'=>$entries[1]]);
        $this->assertSame($r,$s->previewWithOpenItems(...$args));
        // A single aggregate opening journal represents the same existing subledger, not new invoices.
        $opening=$this->journal($c,$u,$next,$np,4,'2027-01-01',
            [[$a['receivable'],180,0],[$a['payable'],0,70],[$a['equity'],0,110]],'SYN-GL-OPEN-'.$y);
        $v=$s->verifyOpeningWithOpenItems(...[...$args,$opening,$r['snapshot']]);
        $this->assertTrue($v['fixtureSubledgerMatched']);
        $this->assertSame($r,$v['plan']);
        DB::table('open_items')->where('id',$items[0])->update(['due_date'=>'2027-01-16']);
        $this->denied(fn()=>$s->verifyOpeningWithOpenItems(...[...$args,$opening,$r['snapshot']]));
        DB::table('open_items')->where('id',$items[0])->update(['due_date'=>'2027-01-15']);
        // Wrong account distribution still balances, but must fail reconciliation.
        DB::table('journal_entries')->where('journal_id',$opening)->where('line_no',2)->update(['credit'=>71]);
        DB::table('journal_entries')->where('journal_id',$opening)->where('line_no',3)->update(['credit'=>109]);
        $this->denied(fn()=>$s->verifyOpeningWithOpenItems(...[...$args,$opening,$r['snapshot']]));
        DB::table('journal_entries')->where('journal_id',$opening)->where('line_no',2)->update(['credit'=>70]);
        DB::table('journal_entries')->where('journal_id',$opening)->where('line_no',3)->update(['credit'=>110]);
        $this->assertSame($v,$s->verifyOpeningWithOpenItems(...[...$args,$opening,$r['snapshot']]));
        $this->assertDatabaseCount('open_items',3);
        $this->assertDatabaseCount('journals',4);
        $this->assertDatabaseCount('audit_logs',4);
    }

    public function test_profit_transfer_and_exact_opening_verification(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 1','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 2','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'writer',['ledger.read','ledger.post','ledger.close_period']);
        $reader=$this->actor($c,'reader',['ledger.read']);
        $foreign=$this->actor($other,'foreign',['ledger.read','ledger.close_period']);
        $years=[];$periods=[];
        foreach ([2026,2027] as $year) {
            $years[]=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
            $periods[]=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>end($years),
                'period_no'=>1,'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
        }
        [$y,$next]=$years;[$p,$np]=$periods;
        $a=[];
        foreach (['bank','capital','retained','revenue','expense','payable'] as $i=>$type) {
            $code=(string)(1000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.(in_array($type,['capital','retained'],true)?'equity':$type)]);
        }
        $this->journal($c,$u,$y,$p,1,'2026-01-01',[[$a['bank'],1000,0],[$a['capital'],0,1000]]);
        $this->journal($c,$u,$y,$p,2,'2026-11-01',[[$a['bank'],100,0],[$a['revenue'],0,100]]);
        $expense=$this->journal($c,$u,$y,$p,3,'2026-12-01',[[$a['expense'],50,0],[$a['payable'],0,50]]);
        $draft=$this->journal($c,$u,$y,$p,4,'2026-12-31',[[$a['bank'],1,0],[$a['revenue'],0,1]],null,false);
        $s=app(SyntheticYearEndControl::class);$args=[$c,$u,$y,$next,$a['retained']];
        $this->denied(fn()=>$s->preview(...$args)); // period still open
        DB::table('accounting_periods')->where('id',$p)->update(['status'=>'closed']);
        $this->denied(fn()=>$s->preview(...$args)); // draft still present
        DB::table('journals')->where('id',$draft)->delete();
        $this->denied(fn()=>$s->preview($c,$reader,$y,$next,$a['retained']));
        $this->denied(fn()=>$s->preview($c,$foreign,$y,$next,$a['retained']));
        $this->denied(fn()=>$s->preview($c,$u,$y,$next,$a['revenue']));
        $r=$s->preview(...$args);
        $this->assertSame(5000,$r['profitCents']);
        $this->assertSame(['debitCents'=>10000,'creditCents'=>10000],$r['closingTotals']);
        $this->assertSame(['debitCents'=>110000,'creditCents'=>110000],$r['openingTotals']);
        $lines=array_column($r['closingLines'],null,'accountId');
        $this->assertSame(10000,$lines[$a['revenue']]['debitCents']);
        $this->assertSame(5000,$lines[$a['expense']]['creditCents']);
        $this->assertSame(5000,$lines[$a['retained']]['creditCents']);
        $opening=array_column($r['openingLines'],null,'accountId');
        $this->assertSame(5000,$opening[$a['retained']]['creditCents']);
        $this->assertArrayNotHasKey($a['revenue'],$opening);
        $this->assertArrayNotHasKey($a['expense'],$opening);
        $this->assertFalse($r['postingAllowed']);
        $this->assertSame($r,$s->preview(...$args));
        // A loss reverses the retained-earnings side. This is a separate synthetic fixture mutation.
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',1)->update(['debit'=>150]);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',2)->update(['credit'=>150]);
        $loss=$s->preview(...$args);
        $this->assertSame(-5000,$loss['profitCents']);
        $this->assertSame(5000,array_column($loss['openingLines'],null,'accountId')[$a['retained']]['debitCents']);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',1)->update(['debit'=>50]);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',2)->update(['credit'=>50]);
        DB::table('accounts')->where('id',$a['payable'])->update(['requires_open_item'=>true]);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('accounts')->where('id',$a['payable'])->update(['requires_open_item'=>false]);
        $this->assertSame($r,$s->preview(...$args));
        // Simulate a closed source fixture without enabling any actual year-close operation.
        DB::table('fiscal_years')->where('id',$y)->update(['status'=>'closed']);
        $closed=$s->preview(...$args);
        $this->assertNotSame($r['snapshot'],$closed['snapshot']);
        $id=$this->journal($c,$u,$next,$np,5,'2027-01-01',[
            [$a['bank'],1100,0],[$a['capital'],0,1000],[$a['retained'],0,50],[$a['payable'],0,50]],'SYN-GL-OPEN-'.$y);
        $this->denied(fn()=>$s->preview(...$args));
        $this->denied(fn()=>$s->verifyOpening(...[...$args,$id,$r['snapshot']]));
        $v=$s->verifyOpening(...[...$args,$id,$closed['snapshot']]);
        $this->assertTrue($v['fixtureOpeningMatched']);
        $this->assertSame($closed,$v['plan']);
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',3)->update(['credit'=>49]);
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',4)->update(['credit'=>51]);
        $this->denied(fn()=>$s->verifyOpening(...[...$args,$id,$closed['snapshot']]));
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',3)->update(['credit'=>50]);
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',4)->update(['credit'=>50]);
        $this->assertSame($v,$s->verifyOpening(...[...$args,$id,$closed['snapshot']]));
        $this->assertDatabaseCount('journals',4);
        $this->assertDatabaseCount('audit_logs',4);
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->verifyOpening(...[...$args,$id,$closed['snapshot']]));
    }
}
