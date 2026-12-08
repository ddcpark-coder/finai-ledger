<?php

namespace Tests\Feature;

use App\Application\Accounting\PostJournal;
use App\Application\Accounting\ReverseJournal;
use App\Application\Accounting\SyntheticLedgerReports;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticLedgerReportsTest extends TestCase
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
        $role=DB::table('roles')->insertGetId(['key'=>'qa-gl-'.$name,'name'=>'Synthetic ledger']);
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
        try {$fn();$this->fail('Invalid report evidence accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    private function journal(int $c,int $u,int $y,int $p,int $seq,string $date,array $lines,bool $post=true): int
    {
        $id=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$y,'accounting_period_id'=>$p,
            'number'=>'SYN-GL-J-'.$seq,'posting_date'=>$date,'description'=>'Synthetic isolated ledger journal',
            'status'=>'draft','created_by'=>$u]);
        foreach ($lines as $i=>[$account,$d,$cr]) DB::table('journal_entries')->insert([
            'journal_id'=>$id,'line_no'=>$i+1,'account_id'=>$account,'debit'=>$d,'credit'=>$cr]);
        if ($post) app(PostJournal::class)->execute($id,$u);
        return $id;
    }

    public function test_travel_claim_independent_approval_and_ledger_matching(): void
    {
        $this->artisan('migrate',['--path'=>'tests/fixtures/travel-migrations/2026_12_08_000001_create_qa_travel_claims.php',
            '--force'=>true])->assertExitCode(0);
        $this->artisan('migrate',['--path'=>'tests/fixtures/travel-migrations/2026_12_08_000002_create_qa_travel_orders.php','--force'=>true])->assertExitCode(0);
        $c=Company::create(['name'=>'Synthetic ledger report 10','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 11','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'travel-claimant',['ledger.read','ledger.post','projects.time','procurement.approve']);
        $approver=$this->actor($c,'travel-approver',['ledger.read','ledger.post','procurement.approve','bank.read']);
        $foreign=$this->actor($other,'travel-foreign',['ledger.read','ledger.post','procurement.approve']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $p=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>1,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $a=[];
        foreach (['bank','asset','expense','liability'] as $i=>$type) {
            $code=(string)(7000+$i);
            $a[]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type]);
        }
        [$bank,$advance,$expense,$payable]=$a;
        $j=$this->journal($c,$u,$y,$p,1,'2026-11-01',[[$advance,100,0],[$bank,0,100]],false);
        DB::table('journals')->where('id',$j)->update(['document_ref'=>'SYN-TRIP-1-ADV']);
        app(PostJournal::class)->execute($j,$u);
        $input=['reference'=>'SYN-TRIP-1','start'=>'2026-11-02','end'=>'2026-11-03','distanceMeters'=>250000,
            'rateCentsPerKm'=>40,'dailyCents'=>2000,'receipts'=>[
                ['reference'=>'SYN-REC-1','kind'=>'lodging','cents'=>6000],
                ['reference'=>'SYN-REC-2','kind'=>'parking','cents'=>500]],
            'expenseAccountId'=>$expense,'advanceAccountId'=>$advance,'payableAccountId'=>$payable,'advanceJournalId'=>$j];
        $s=app(\App\Application\Accounting\SyntheticTravelClaims::class);
        $orders=app(\App\Application\Accounting\SyntheticTravelOrders::class);
        $order=['reference'=>'SYN-TRIP-1','requestedDate'=>'2026-10-30','start'=>'2026-11-02','end'=>'2026-11-03',
            'destinationToken'=>'SYN-DEST-1','purposeToken'=>'SYN-PURPOSE-1','maxDistanceMeters'=>250000,'budgetCents'=>20500];
        $o=$orders->request($c,$u,$y,$order);
        $oid=$orders->request($c,$u,$y,$order,'request',$o['snapshot'])['orderId'];
        $this->assertTrue($orders->request($c,$u,$y,$order,'request',$o['snapshot'])['replayed']);
        $this->denied(fn()=>$s->submit($c,$u,$y,$input));
        $this->denied(fn()=>$orders->claim($c,$u,$y,$oid,$input));
        $this->denied(fn()=>$orders->decide($c,$u,$y,$oid,'2026-10-31','approved',$o['snapshot']));
        $this->denied(fn()=>$orders->decide($c,$approver,$y,$oid,'2026-11-02','approved',$o['snapshot']));
        $this->assertFalse($orders->decide($c,$approver,$y,$oid,'2026-10-31','approved',$o['snapshot'])['replayed']);
        $this->assertTrue($orders->decide($c,$approver,$y,$oid,'2026-10-31','approved',$o['snapshot'])['replayed']);
        $this->denied(fn()=>$orders->claim($c,$u,$y,$oid,array_replace($input,['distanceMeters'=>250001])));
        $this->denied(fn()=>$orders->claim($c,$u,$y,$oid,array_replace($input,['dailyCents'=>2001])));
        $rejected=array_replace($order,['reference'=>'SYN-TRIP-4']);
        $rp=$orders->request($c,$u,$y,$rejected);
        $rid=$orders->request($c,$u,$y,$rejected,'request',$rp['snapshot'])['orderId'];
        $orders->decide($c,$approver,$y,$rid,'2026-10-31','rejected',$rp['snapshot']);
        $ri=array_replace($input,['reference'=>'SYN-TRIP-4','advanceJournalId'=>null]);
        $this->denied(fn()=>$orders->claim($c,$u,$y,$rid,$ri));
        $this->denied(fn()=>$s->submit($c,$u,$y,$ri));
        $r=$s->submit($c,$u,$y,$input);
        $this->assertSame(10000,$r['mileageCents']);
        $this->assertSame(4000,$r['dailyAllowanceCents']);
        $this->assertSame(20500,$r['totalCents']);
        $this->assertSame(10500,$r['payableCents']);
        $this->assertSame(0,$r['refundDueCents']);
        $this->assertFalse($r['statutoryRatesVerified']);
        $this->assertDatabaseCount('qa_travel_claims',0);
        $this->denied(fn()=>$s->submit($c,$u,$y,$input,'submit',str_repeat('0',64)));
        $this->denied(fn()=>$s->submit($c,$u,$y,array_replace($input,['advanceJournalId'=>null])));
        $linked=$orders->claim($c,$u,$y,$oid,$input);
        $id=$orders->claim($c,$u,$y,$oid,$input,'submit',$linked['snapshot'])['claimId'];
        $this->assertTrue($orders->claim($c,$u,$y,$oid,$input,'submit',$linked['snapshot'])['replayed']);
        $this->assertTrue($s->submit($c,$u,$y,$input,'submit',$r['snapshot'])['replayed']);
        $this->denied(fn()=>$s->submit($c,$u,$y,array_replace($input,['reference'=>'SYN-TRIP-2','advanceJournalId'=>null])));
        $this->denied(fn()=>$s->approve($c,$u,$y,'2026-11-03',$id,$r['snapshot']));
        $this->denied(fn()=>$s->approve($c,$foreign,$y,'2026-11-03',$id,$r['snapshot']));
        $this->denied(fn()=>$s->reconcile($c,$approver,$y,'2026-11-03',$id));
        $this->assertFalse($s->approve($c,$approver,$y,'2026-11-03',$id,$r['snapshot'])['replayed']);
        $this->assertTrue($s->approve($c,$approver,$y,'2026-11-03',$id,$r['snapshot'])['replayed']);
        $this->assertSame('awaiting_journal',$s->reconcile($c,$approver,$y,'2026-11-03',$id)['status']);
        $posted=$this->journal($c,$approver,$y,$p,2,'2026-11-04',[[$expense,205,0],[$advance,0,100],[$payable,0,105]],false);
        DB::table('journals')->where('id',$posted)->update(['document_ref'=>'SYN-TRIP-1-CLAIM']);
        app(PostJournal::class)->execute($posted,$approver);
        $matched=$s->reconcile($c,$approver,$y,'2026-11-04',$id);
        $this->assertSame('journal_matched',$matched['status']);
        $this->assertSame($posted,$matched['journalId']);
        $this->assertFalse($matched['paymentAllowed']);
        DB::table('journal_entries')->where('journal_id',$posted)->where('line_no',2)->update(['credit'=>99]);
        DB::table('journal_entries')->where('journal_id',$posted)->where('line_no',3)->update(['credit'=>106]);
        $this->denied(fn()=>$s->reconcile($c,$approver,$y,'2026-11-04',$id));
        DB::table('journal_entries')->where('journal_id',$posted)->where('line_no',2)->update(['credit'=>100]);
        DB::table('journal_entries')->where('journal_id',$posted)->where('line_no',3)->update(['credit'=>105]);
        $this->assertSame($matched,$s->reconcile($c,$approver,$y,'2026-11-04',$id));
        $waiting=$s->settlement($c,$approver,$y,'2026-11-04',$id,$bank);
        $this->assertSame('awaiting_payment',$waiting['status']);
        $this->assertSame(10500,$waiting['remainingPayableCents']);
        $payment=$this->journal($c,$approver,$y,$p,4,'2026-11-05',[[$payable,105,0],[$bank,0,105]],false);
        DB::table('journals')->where('id',$payment)->update(['document_ref'=>'SYN-TRIP-1-PAY']);
        app(PostJournal::class)->execute($payment,$approver);
        $paid=$s->settlement($c,$approver,$y,'2026-11-05',$id,$bank);
        $this->assertSame('settlement_matched',$paid['status']);
        $this->assertSame(0,$paid['remainingPayableCents']);
        $this->assertSame($payment,$paid['settlementJournalId']);
        $this->assertFalse($paid['bankStatementVerified']);
        DB::table('journal_entries')->where('journal_id',$payment)->where('line_no',1)->update(['debit'=>104]);
        DB::table('journal_entries')->where('journal_id',$payment)->where('line_no',2)->update(['credit'=>104]);
        $this->denied(fn()=>$s->settlement($c,$approver,$y,'2026-11-05',$id,$bank));
        DB::table('journal_entries')->where('journal_id',$payment)->where('line_no',1)->update(['debit'=>105]);
        DB::table('journal_entries')->where('journal_id',$payment)->where('line_no',2)->update(['credit'=>105]);
        $this->assertSame($paid,$s->settlement($c,$approver,$y,'2026-11-05',$id,$bank));
        $j2=$this->journal($c,$u,$y,$p,3,'2026-11-05',[[$advance,100,0],[$bank,0,100]],false);
        DB::table('journals')->where('id',$j2)->update(['document_ref'=>'SYN-TRIP-3-ADV']);
        app(PostJournal::class)->execute($j2,$u);
        $refund=$s->submit($c,$u,$y,array_replace($input,['reference'=>'SYN-TRIP-3','start'=>'2026-11-06',
            'end'=>'2026-11-06','distanceMeters'=>0,'receipts'=>[],'advanceJournalId'=>$j2]));
        $this->assertSame(2000,$refund['totalCents']);
        $this->assertSame(8000,$refund['refundDueCents']);
        $this->assertSame(0,$refund['payableCents']);
        $refundInput=array_replace($input,['reference'=>'SYN-TRIP-3','start'=>'2026-11-06',
            'end'=>'2026-11-06','distanceMeters'=>0,'receipts'=>[],'advanceJournalId'=>$j2]);
        $refundOrder=array_replace($order,['reference'=>'SYN-TRIP-3','requestedDate'=>'2026-11-03',
            'start'=>'2026-11-06','end'=>'2026-11-06','maxDistanceMeters'=>0,'budgetCents'=>10000]);
        $ro=$orders->request($c,$u,$y,$refundOrder);
        $roid=$orders->request($c,$u,$y,$refundOrder,'request',$ro['snapshot'])['orderId'];
        $orders->decide($c,$approver,$y,$roid,'2026-11-04','approved',$ro['snapshot']);
        $refundId=$s->submit($c,$u,$y,$refundInput,'submit',$refund['snapshot'])['claimId'];
        $this->assertSame($refundId,(int)DB::table('qa_travel_orders')->where('id',$roid)->value('claim_id'));
        $this->assertTrue($s->submit($c,$u,$y,$refundInput,'submit',$refund['snapshot'])['replayed']);
        DB::table('qa_travel_orders')->where('id',$roid)->update(['claim_id'=>null]);
        $this->denied(fn()=>$s->approve($c,$approver,$y,'2026-11-06',$refundId,$refund['snapshot']));
        DB::table('qa_travel_orders')->where('id',$roid)->update(['claim_id'=>$refundId]);
        $s->approve($c,$approver,$y,'2026-11-06',$refundId,$refund['snapshot']);
        $expenseJ=$this->journal($c,$approver,$y,$p,5,'2026-11-07',[[$expense,20,0],[$advance,0,20]],false);
        DB::table('journals')->where('id',$expenseJ)->update(['document_ref'=>'SYN-TRIP-3-CLAIM']);
        app(PostJournal::class)->execute($expenseJ,$approver);
        $this->assertSame(8000,$s->settlement($c,$approver,$y,'2026-11-07',$refundId,$bank)['remainingRefundCents']);
        $refundJ=$this->journal($c,$approver,$y,$p,6,'2026-11-08',[[$bank,80,0],[$advance,0,80]],false);
        DB::table('journals')->where('id',$refundJ)->update(['document_ref'=>'SYN-TRIP-3-REFUND']);
        app(PostJournal::class)->execute($refundJ,$approver);
        $returned=$s->settlement($c,$approver,$y,'2026-11-08',$refundId,$bank);
        $this->assertSame('settlement_matched',$returned['status']);
        $this->assertSame(0,$returned['remainingRefundCents']);
        $this->assertDatabaseCount('qa_travel_claims',2);
        $this->assertDatabaseCount('qa_travel_receipts',2);
        $this->assertDatabaseCount('qa_travel_orders',3);
        $this->assertDatabaseCount('journals',6);
        $this->assertDatabaseCount('audit_logs',18);
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->reconcile($c,$approver,$y,'2026-11-04',$id));
    }

    public function test_fixed_asset_register_depreciation_inventory_and_write_off_controls(): void
    {
        $this->artisan('migrate',['--path'=>'tests/fixtures/asset-migrations/2026_12_08_000001_create_qa_fixed_assets.php',
            '--force'=>true])->assertExitCode(0);
        $c=Company::create(['name'=>'Synthetic ledger report 8','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 9','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'asset-writer',['ledger.read','ledger.post']);
        $reader=$this->actor($c,'asset-reader',['ledger.read']);
        $foreign=$this->actor($other,'asset-foreign',['ledger.read','ledger.post']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $p=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>1,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $a=[];
        foreach (['bank','asset','asset','expense','expense','revenue'] as $i=>$type) {
            $code=(string)(6000+$i);
            $a[]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type]);
        }
        [$bank,$asset,$contra,$expense,$loss,$gain]=$a;
        $j=$this->journal($c,$u,$y,$p,1,'2026-01-10',[[$asset,100,0],[$bank,0,100]],false);
        DB::table('journals')->where('id',$j)->update(['document_ref'=>'SYN-FA-1']);
        app(PostJournal::class)->execute($j,$u);
        $entry=(int)DB::table('journal_entries')->where('journal_id',$j)->where('line_no',1)->value('id');
        $s=app(\App\Application\Accounting\SyntheticFixedAssets::class);
        $args=[$c,$u,$y,'2026-01-31',$entry,'SYN-FA-1',$contra,$expense,3,1000];
        $r=$s->register(...$args);
        $this->assertSame(10000,$r['grossCents']);
        $this->assertSame([3000,3000,3000],array_column($r['schedule'],'amountCents'));
        $this->assertSame(['2026-02-28','2026-03-31','2026-04-30'],array_column($r['schedule'],'postingDate'));
        $this->assertSame([7000,4000,1000],array_column($r['schedule'],'bookValueCents'));
        $round=$s->register($c,$u,$y,'2026-01-31',$entry,'SYN-FA-1',$contra,$expense,3,0);
        $this->assertSame([3333,3334,3333],array_column($round['schedule'],'amountCents'));
        $this->assertSame(0,$round['schedule'][2]['bookValueCents']);
        $this->denied(fn()=>$s->register(...[...$args,'apply',$round['snapshot']]));
        $this->assertDatabaseCount('qa_fixed_assets',0);
        $this->denied(fn()=>$s->register(...[...$args,'apply',str_repeat('0',64)]));
        $this->denied(fn()=>$s->register($c,$reader,$y,'2026-01-31',$entry,'SYN-FA-1',$contra,$expense,3,1000));
        $this->denied(fn()=>$s->register($c,$foreign,$y,'2026-01-31',$entry,'SYN-FA-1',$contra,$expense,3,1000));
        $this->denied(fn()=>$s->register($c,$u,$y,'2026-01-31',$entry,'SYN-FA-1',$asset,$expense,3,1000));
        $apply=$s->register(...[...$args,'apply',$r['snapshot']]);
        $this->assertFalse($apply['replayed']);
        $this->assertTrue($s->register(...[...$args,'apply',$r['snapshot']])['replayed']);
        $this->assertDatabaseCount('qa_fixed_assets',1);
        $before=$s->overview($c,$reader,$y,'2026-02-28');
        $this->assertSame(3000,$before['totals']['missingDepreciationCents']);
        $this->denied(fn()=>$s->writeOff($c,$u,$y,'2026-02-28',$apply['assetId'],$loss));
        $dep=$this->journal($c,$u,$y,$p,2,'2026-02-28',[[$expense,30,0],[$contra,0,30]],false);
        DB::table('journals')->where('id',$dep)->update(['document_ref'=>'SYN-FA-1-DEP-202602']);
        app(PostJournal::class)->execute($dep,$u);
        $after=$s->overview($c,$reader,$y,'2026-02-28');
        $this->assertSame(3000,$after['totals']['postedDepreciationCents']);
        $this->assertSame(7000,$after['totals']['bookValueCents']);
        $this->assertSame(0,$after['totals']['missingDepreciationCents']);
        $this->assertSame($dep,$after['assets'][0]['months'][0]['journalId']);
        $this->assertTrue($after['assets'][0]['scheduleCompleteThroughDate']);
        $inv=$s->inventory($c,$reader,$y,'2026-02-28',['SYN-FA-1','SYN-FA-99']);
        $this->assertSame(['SYN-FA-1'],$inv['matched']);
        $this->assertSame(['SYN-FA-99'],$inv['unregisteredObservations']);
        $this->assertSame(['SYN-FA-1'],$s->inventory($c,$reader,$y,'2026-02-28',[])['missing']);
        $this->denied(fn()=>$s->inventory($c,$reader,$y,'2026-02-28',['SYN-FA-1','SYN-FA-1']));
        $off=$s->writeOff($c,$u,$y,'2026-02-28',$apply['assetId'],$loss);
        $this->assertSame(7000,$off['lossCents']);
        $this->assertSame(10000,array_sum(array_column($off['lines'],'debitCents')));
        $this->assertFalse($off['disposalApplied']);
        $this->denied(fn()=>$s->writeOff($c,$reader,$y,'2026-02-28',$apply['assetId'],$loss));
        $this->denied(fn()=>$s->writeOff($c,$u,$y,'2026-03-31',$apply['assetId'],$loss));
        DB::table('journal_entries')->where('journal_id',$dep)->where('line_no',1)->update(['debit'=>29]);
        DB::table('journal_entries')->where('journal_id',$dep)->where('line_no',2)->update(['credit'=>29]);
        $this->denied(fn()=>$s->overview($c,$reader,$y,'2026-02-28'));
        DB::table('journal_entries')->where('journal_id',$dep)->where('line_no',1)->update(['debit'=>30]);
        DB::table('journal_entries')->where('journal_id',$dep)->where('line_no',2)->update(['credit'=>30]);
        $this->assertSame($after,$s->overview($c,$reader,$y,'2026-02-28'));
        $this->assertDatabaseCount('qa_fixed_assets',1);
        $this->assertDatabaseCount('journals',2);
        $this->assertDatabaseCount('audit_logs',3);
        // Independently post the QA write-off proposal through the existing journal service.
        $disposal=$this->journal($c,$u,$y,$p,3,'2026-02-28',
            [[$asset,0,100],[$contra,30,0],[$loss,70,0]],false);
        DB::table('journals')->where('id',$disposal)->update(['document_ref'=>'SYN-FA-1-WRITE-OFF']);
        app(PostJournal::class)->execute($disposal,$u);
        $closed=$s->overview($c,$reader,$y,'2026-04-30');
        $this->assertSame('disposed',$closed['assets'][0]['status']);
        $this->assertSame($disposal,$closed['assets'][0]['disposal']['journalId']);
        $this->assertSame(-7000,$closed['assets'][0]['disposal']['gainLossCents']);
        $this->assertSame(0,$closed['totals']['activeGrossCents']);
        $this->assertSame(0,$closed['totals']['activeAccumulatedCents']);
        $this->assertSame(0,$closed['totals']['bookValueCents']);
        $this->assertSame(0,$closed['totals']['missingDepreciationCents']);
        $this->assertCount(1,$closed['assets'][0]['months']);
        $this->assertSame('active',$s->overview($c,$reader,$y,'2026-01-31')['assets'][0]['status']);
        $this->assertSame([], $s->inventory($c,$reader,$y,'2026-04-30',[])['missing']);
        $this->assertSame(['SYN-FA-1'],$s->inventory($c,$reader,$y,'2026-04-30',['SYN-FA-1'])['unregisteredObservations']);
        $this->denied(fn()=>$s->writeOff($c,$u,$y,'2026-04-30',$apply['assetId'],$loss));
        // Alternate isolated fixture: sale for EUR 80, with EUR 10 gain instead of write-off.
        DB::table('journals')->where('id',$disposal)->update(['document_ref'=>'SYN-FA-1-SALE']);
        DB::table('journal_entries')->where('journal_id',$disposal)->where('line_no',3)
            ->update(['account_id'=>$bank,'debit'=>80,'credit'=>0]);
        DB::table('journal_entries')->insert(['journal_id'=>$disposal,'line_no'=>4,'account_id'=>$gain,'debit'=>0,'credit'=>10]);
        $sale=$s->overview($c,$reader,$y,'2026-04-30');
        $this->assertSame(8000,$sale['assets'][0]['disposal']['proceedsCents']);
        $this->assertSame(1000,$sale['assets'][0]['disposal']['gainLossCents']);
        // Balanced but incorrect result classification is rejected.
        DB::table('journal_entries')->where('journal_id',$disposal)->where('line_no',4)->update(['account_id'=>$loss]);
        $this->denied(fn()=>$s->overview($c,$reader,$y,'2026-04-30'));
        DB::table('journal_entries')->where('journal_id',$disposal)->where('line_no',4)->update(['account_id'=>$gain]);
        $this->assertSame($sale,$s->overview($c,$reader,$y,'2026-04-30'));
        // A later depreciation entry must not revive the disposed asset.
        $later=$this->journal($c,$u,$y,$p,4,'2026-03-31',[[$expense,30,0],[$contra,0,30]],false);
        DB::table('journals')->where('id',$later)->update(['document_ref'=>'SYN-FA-1-DEP-202603']);
        app(PostJournal::class)->execute($later,$u);
        $this->denied(fn()=>$s->overview($c,$reader,$y,'2026-04-30'));
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->overview($c,$reader,$y,'2026-02-28'));
    }

    public function test_accrual_schedule_and_cost_center_reconcile_to_ledger(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 5','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 6','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'advanced-writer',['ledger.read','ledger.post']);
        $outsider=$this->actor($other,'advanced-outsider',['ledger.read']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $ps=[];
        foreach ([['2026-01-01','2026-01-31'],['2026-02-01','2026-02-28'],['2026-03-01','2026-03-31'],['2026-04-01','2026-12-31']] as $i=>[$start,$end])
            $ps[]=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>$i+1,
                'starts_on'=>$start,'ends_on'=>$end,'status'=>'open']);
        $a=[];
        foreach (['bank','asset','liability','revenue','expense'] as $i=>$type) {
            $code=(string)(4000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type]);
        }
        $cc=DB::table('cost_centers')->insertGetId(['company_id'=>$c,'code'=>'SYN-CC-1','name'=>'Synthetic cost center 1']);
        $foreign=DB::table('cost_centers')->insertGetId(['company_id'=>$other,'code'=>'SYN-CC-1','name'=>'Synthetic cost center 1']);
        $j=$this->journal($c,$u,$y,$ps[0],1,'2026-01-10',[[$a['asset'],100,0],[$a['bank'],0,100]]);
        $e=(int)DB::table('journal_entries')->where('journal_id',$j)->where('line_no',1)->value('id');
        DB::table('journals')->where('id',$j)->update(['document_ref'=>'SYN-ACCRUAL-'.$e]);
        $j2=$this->journal($c,$u,$y,$ps[0],2,'2026-01-11',[[$a['bank'],90,0],[$a['liability'],0,90]]);
        $e2=(int)DB::table('journal_entries')->where('journal_id',$j2)->where('line_no',2)->value('id');
        DB::table('journals')->where('id',$j2)->update(['document_ref'=>'SYN-ACCRUAL-'.$e2]);
        $sale=$this->journal($c,$u,$y,$ps[0],3,'2026-01-20',[[$a['bank'],120,0],[$a['revenue'],0,120]],false);
        DB::table('journal_entries')->where('journal_id',$sale)->where('line_no',2)->update(['cost_center_id'=>$cc]);
        app(PostJournal::class)->execute($sale,$u);
        $expense=$this->journal($c,$u,$y,$ps[1],4,'2026-02-05',[[$a['expense'],40,0],[$a['bank'],0,40]],false);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',1)->update(['cost_center_id'=>$cc]);
        app(PostJournal::class)->execute($expense,$u);
        $this->journal($c,$u,$y,$ps[1],5,'2026-02-06',[[$a['expense'],10,0],[$a['bank'],0,10]]);
        $s=app(\App\Application\Accounting\SyntheticAdvancedAccounting::class);
        $r=$s->costCenters($c,$u,$y,'2026-02-01','2026-02-28');
        $this->assertSame(-5000,$r['totals']['periodProfitCents']);
        $this->assertSame(7000,$r['totals']['yearToDateProfitCents']);
        $this->assertSame(-4000,$r['groups'][0]['periodProfitCents']);
        $this->assertSame(8000,$r['groups'][0]['yearToDateProfitCents']);
        $this->assertSame(-1000,$r['groups'][1]['yearToDateProfitCents']);
        $this->assertCount(3,$r['trace']);
        $this->assertSame($r,$s->costCenters($c,$u,$y,'2026-02-01','2026-02-28'));
        $this->denied(fn()=>$s->costCenters($c,$outsider,$y,'2026-02-01','2026-02-28'));
        $args=[$c,$u,$y,$e,$a['expense'],'2026-01-31','2026-03-01',$cc];
        $p=$s->accrual(...$args);
        $this->assertSame(30,$p['days']);
        $this->assertSame([1,28,1],array_column($p['schedule'],'days'));
        $this->assertSame([333,9334,333],array_column($p['schedule'],'amountCents'));
        $this->assertSame([9667,333,0],array_column($p['schedule'],'remainingCents'));
        $this->assertSame('prepaid_expense',$p['kind']);
        $this->assertSame(333,$p['schedule'][0]['lines'][0]['creditCents']);
        $this->assertSame($cc,$p['schedule'][0]['lines'][1]['costCenterId']);
        $this->assertSame($p,$s->accrual(...$args));
        $d=$s->accrual($c,$u,$y,$e2,$a['revenue'],'2026-01-31','2026-03-01');
        $this->assertSame('deferred_revenue',$d['kind']);
        $this->assertSame([300,8400,300],array_column($d['schedule'],'amountCents'));
        $this->assertSame(300,$d['schedule'][0]['lines'][0]['debitCents']);
        $this->assertFalse($d['postingAllowed']);
        $this->denied(fn()=>$s->accrual($c,$u,$y,$e,$a['revenue'],'2026-01-31','2026-03-01'));
        $this->denied(fn()=>$s->accrual($c,$u,$y,$e,$a['expense'],'2026-01-31','2026-03-01',$foreign));
        $this->denied(fn()=>$s->accrual($c,$u,$y,$e,$a['expense'],'2026-01-31','2027-01-01'));
        DB::table('accounting_periods')->where('id',$ps[0])->update(['status'=>'closed']);
        $closed=$s->accrual(...$args);
        $this->assertFalse($closed['schedule'][0]['periodOpen']);
        $this->assertNotSame($p['snapshot'],$closed['snapshot']);
        $this->assertDatabaseCount('journals',5);
        $this->assertDatabaseCount('audit_logs',5);
        $rec=$this->journal($c,$u,$y,$ps[1],6,'2026-02-28',[[$a['expense'],10,0],[$a['asset'],0,10]],false);
        DB::table('journals')->where('id',$rec)->update(['document_ref'=>'SYN-ACCRUAL-REC-'.$e.'-'.$ps[1]]);
        $this->denied(fn()=>$s->accrual(...$args));
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->costCenters($c,$u,$y,'2026-02-01','2026-02-28'));
    }

    public function test_cash_vouchers_and_declared_count_reconcile_to_ledger(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 7','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'cash-writer',['ledger.read','ledger.post']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $p=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>1,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $a=[];
        foreach (['cash','equity','revenue','expense'] as $i=>$type) {
            $code=(string)(5000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type]);
        }
        foreach ([[1,'2026-01-10',200,'equity','IN'],[2,'2026-02-05',75,'revenue','IN'],
            [3,'2026-02-06',30,'expense','OUT']] as [$seq,$date,$amount,$type,$direction]) {
            $in=$direction==='IN';
            $j=$this->journal($c,$u,$y,$p,$seq,$date,$in?
                [[$a['cash'],$amount,0],[$a[$type],0,$amount]]:
                [[$a['cash'],0,$amount],[$a[$type],$amount,0]],false);
            DB::table('journals')->where('id',$j)->update(['document_ref'=>'SYN-CASH-'.$direction.'-'.$seq]);
            app(PostJournal::class)->execute($j,$u);
        }
        $s=app(\App\Application\Accounting\SyntheticCashRegister::class);
        $args=[$c,$u,$y,'2026-02-01','2026-02-28',$a['cash']];
        $r=$s->preview(...[...$args,[10000=>2,2000=>2,500=>1]]);
        $this->assertSame(20000,$r['openingCents']);
        $this->assertSame(7500,$r['receiptsCents']);
        $this->assertSame(3000,$r['disbursementsCents']);
        $this->assertSame(24500,$r['closingCents']);
        $this->assertSame([27500,24500],array_column($r['vouchers'],'runningBalanceCents'));
        $this->assertTrue($r['countMatches']);
        $this->assertFalse($r['physicalCountVerified']);
        $this->assertFalse($r['postingAllowed']);
        $this->assertSame($r,$s->preview(...[...$args,[500=>1,2000=>2,10000=>2]]));
        $short=$s->preview(...[...$args,[10000=>2,2000=>2,200=>2]]);
        $this->assertSame(-100,$short['differenceCents']);
        $this->assertFalse($short['countMatches']);
        $this->denied(fn()=>$s->preview(...[...$args,[3=>1]]));
        $this->denied(fn()=>$s->preview(...[...$args,[100=>-1]]));
        DB::table('journals')->where('id',$j)->update(['document_ref'=>'SYN-CASH-IN-3']);
        $this->denied(fn()=>$s->preview(...[...$args,[]]));
        DB::table('journals')->where('id',$j)->update(['document_ref'=>'SYN-CASH-OUT-3']);
        $this->assertSame($r,$s->preview(...[...$args,[10000=>2,2000=>2,500=>1]]));
        $this->assertDatabaseCount('journals',3);
        $this->assertDatabaseCount('audit_logs',3);
    }

    public function test_period_report_and_reversal_preserve_historical_turnover(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 1','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 2','country_code'=>'SI','active'=>true])->id;
        $writer=$this->actor($c,'writer',['ledger.read','ledger.post']);
        $reader=$this->actor($c,'reader',['ledger.read']);
        $limited=$this->actor($c,'limited',['ledger.post']);
        $foreign=$this->actor($other,'foreign',['ledger.read']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $ps=[];
        foreach ([['2026-01-01','2026-01-31'],['2026-02-01','2026-03-31'],['2026-04-01','2026-12-31']] as $i=>[$start,$end])
            $ps[]=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>$i+1,
                'starts_on'=>$start,'ends_on'=>$end,'status'=>'open']);
        $a=[];
        foreach (['bank','equity','revenue','vat_output','expense','vat_input','payable'] as $i=>$type) {
            $code=(string)(1000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.$type]);
        }
        $this->journal($c,$writer,$y,$ps[0],1,'2026-01-05',[[$a['bank'],1000,0],[$a['equity'],0,1000]]);
        $sale=$this->journal($c,$writer,$y,$ps[1],2,'2026-02-15',[
            [$a['bank'],122,0],[$a['revenue'],0,100],[$a['vat_output'],0,22]]);
        $expense=$this->journal($c,$writer,$y,$ps[1],3,'2026-02-20',[
            [$a['expense'],50,0],[$a['vat_input'],11,0],[$a['payable'],0,61]]);
        $this->journal($c,$writer,$y,$ps[1],4,'2026-02-25',[[$a['expense'],3,0],[$a['bank'],0,3]],false);
        $s=app(SyntheticLedgerReports::class);
        $args=[$c,$reader,$y,'2026-02-01','2026-02-28'];
        $r=$s->preview(...$args);
        $this->assertSame(['openingDebitCents'=>100000,'openingCreditCents'=>100000,'periodDebitCents'=>18300,
            'periodCreditCents'=>18300,'closingDebitCents'=>118300,'closingCreditCents'=>118300],$r['totals']);
        $this->assertSame(5000,$r['incomeControl']['periodProfitCents']);
        $this->assertSame(113300,$r['balanceSheetControl']['assetsCents']);
        $this->assertSame(8300,$r['balanceSheetControl']['liabilitiesCents']);
        $this->assertSame(105000,$r['balanceSheetControl']['equityIncludingProfitCents']);
        $this->assertSame(0,$r['balanceSheetControl']['differenceCents']);
        $this->assertSame([$sale,$expense],array_column($r['journalHistory'],'journalId'));
        $this->assertSame(1,$r['excludedDrafts']);
        $card=$s->accountCard(...[...$args,$a['bank'],$r['snapshot']]);
        $this->assertSame(100000,$card['account']['openingDebitCents']);
        $this->assertSame(112200,$card['account']['closingDebitCents']);
        $this->assertSame(112200,$card['lines'][0]['runningNetCents']);
        $this->assertSame($r,$s->preview(...$args));
        $this->assertFalse($r['officialStatements']);$this->assertFalse($r['priorYearCarryForwardVerified']);
        $this->denied(fn()=>$s->preview($c,$limited,$y,'2026-02-01','2026-02-28'));
        $this->denied(fn()=>$s->preview($c,$foreign,$y,'2026-02-01','2026-02-28'));
        $this->denied(fn()=>$s->preview($other,$foreign,$y,'2026-02-01','2026-02-28'));
        $this->denied(fn()=>$s->preview($c,$reader,$y,'2025-12-01','2026-02-28'));
        $party=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 1']);
        $foreignParty=DB::table('partners')->insertGetId(['company_id'=>$other,'name'=>'Synthetic VAT partner 2']);
        $this->denied(fn()=>app(ReverseJournal::class)->execute($sale,$writer,'SYN-GL-REV-1','2026-02-14'));
        DB::table('journal_entries')->where('journal_id',$sale)->where('line_no',1)->update(['partner_id'=>$foreignParty]);
        $this->denied(fn()=>app(ReverseJournal::class)->execute($sale,$writer,'SYN-GL-REV-1','2026-03-01'));
        DB::table('journal_entries')->where('journal_id',$sale)->where('line_no',1)->update(['partner_id'=>$party]);
        $r=$s->preview(...$args);
        $rev=app(ReverseJournal::class)->execute($sale,$writer,'SYN-GL-REV-1','2026-03-01');
        $this->assertSame($party,(int)DB::table('journal_entries')->where('journal_id',$rev)->where('line_no',1)->value('partner_id'));
        $historical=$s->preview(...$args);
        $this->assertSame($r['totals'],$historical['totals']);
        $this->assertSame($r['incomeControl'],$historical['incomeControl']);
        $this->assertSame('reversed',$historical['journalHistory'][0]['sourceStatus']);
        $this->assertNotSame($r['snapshot'],$historical['snapshot']);
        $this->denied(fn()=>$s->accountCard(...[...$args,$a['bank'],$r['snapshot']]));
        $march=$s->preview($c,$reader,$y,'2026-03-01','2026-03-31');
        $this->assertSame(12200,$march['totals']['periodDebitCents']);
        $this->assertSame(-10000,$march['incomeControl']['periodProfitCents']);
        $this->assertSame(-5000,$march['incomeControl']['yearToDateProfitCents']);
        $this->assertSame(101100,$march['balanceSheetControl']['assetsCents']);
        $this->assertSame(6100,$march['balanceSheetControl']['liabilitiesCents']);
        $this->assertSame(95000,$march['balanceSheetControl']['equityIncludingProfitCents']);
        $this->assertSame($sale,$march['journalHistory'][0]['reversalOfId']);
        $this->assertSame($rev,$march['journalHistory'][0]['journalId']);
        // Balanced but altered reversal must not pass historical report validation.
        DB::table('journal_entries')->where('journal_id',$rev)->where('line_no',2)->update(['debit'=>99]);
        DB::table('journal_entries')->where('journal_id',$rev)->where('line_no',3)->update(['debit'=>23]);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('journal_entries')->where('journal_id',$rev)->where('line_no',2)->update(['debit'=>100]);
        DB::table('journal_entries')->where('journal_id',$rev)->where('line_no',3)->update(['debit'=>22]);
        $this->assertSame($historical,$s->preview(...$args));
        DB::table('accounting_periods')->where('id',$ps[1])->update(['starts_on'=>'2026-02-02']);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('accounting_periods')->where('id',$ps[1])->update(['starts_on'=>'2026-02-01','status'=>'closed']);
        $this->assertSame($historical,$s->preview(...$args));
        $this->assertDatabaseCount('journals',5);
        $this->assertDatabaseCount('audit_logs',4);
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->preview(...$args));
    }
}
