<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticBankStatementImport;
use App\Application\Accounting\SyntheticOpenItemSettlement;
use App\Application\Accounting\PostJournal;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticOpenItemSettlementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_01_000002_create_accounting_core_tables.php','--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_open_item_settlement_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/2026_12_04_000001_create_qa_open_item_allocations.php','--force'=>true])->assertExitCode(0);
        $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/2026_12_04_000002_create_qa_open_item_reversals.php','--force'=>true])->assertExitCode(0);
    }

    private function actor(int $company,string $name,bool $writer=true): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-settle-'.$name,'name'=>'Synthetic settlement']);
        if ($writer) {
            $p=DB::table('permissions')->where('key','ledger.post')->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>'ledger.post','name'=>'Post journal']);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$p]);
        }
        $u->companies()->attach($company,['role_id'=>$role,'status'=>'active']);
        return $u->id;
    }

    private function account(int $company,string $code,string $type,bool $open): int
    {
        return DB::table('accounts')->insertGetId(['company_id'=>$company,'code'=>$code,
            'name'=>'Synthetic account '.$code,'type'=>$type,'requires_open_item'=>$open]);
    }

    private function journal(int $company,int $actor,int $year,int $period,int $account,int $offset,
        string $number,string $date,int $amount,bool $debit,?string $ref,string $party='SYN-PART-1'): int
    {
        $id=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$period,
            'number'=>$number,'posting_date'=>$date,'description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$actor]);
        $line=DB::table('journal_entries')->insertGetId(['journal_id'=>$id,'line_no'=>1,'account_id'=>$account,
            'counterparty_ref'=>$party,'open_item_ref'=>$ref,'debit'=>$debit?$amount:0,'credit'=>$debit?0:$amount]);
        DB::table('journal_entries')->insert(['journal_id'=>$id,'line_no'=>2,'account_id'=>$offset,
            'debit'=>$debit?0:$amount,'credit'=>$debit?$amount:0]);
        app(PostJournal::class)->execute($id,$actor);
        return $line;
    }

    private function item(int $company,int $account,int $entry,string $ref,int $amount,string $due): int
    {
        return DB::table('open_items')->insertGetId(['company_id'=>$company,'account_id'=>$account,
            'source_journal_entry_id'=>$entry,'counterparty_ref'=>'SYN-PART-1','reference'=>$ref,'due_date'=>$due,
            'original_amount'=>$amount,'open_amount'=>$amount,'currency'=>'EUR','status'=>'open']);
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Unsafe synthetic allocation must be denied.');}
        catch (\DomainException) {$this->assertTrue(true);}
    }

    public function test_posted_receivables_payables_split_payments_and_stale_snapshots(): void
    {
        $company=Company::create(['name'=>'Synthetic settlement A','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic settlement B','active'=>true])->id;
        $actor=$this->actor($company,'writer');$reader=$this->actor($company,'reader',false);$outsider=$this->actor($other,'other');
        $year=DB::table('fiscal_years')->insertGetId(['company_id'=>$company,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$year,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $ar=$this->account($company,'1200','synthetic_receivable',true);
        $ap=$this->account($company,'2200','synthetic_payable',true);
        $offset=$this->account($company,'1100','synthetic',false);
        $j=fn($account,$number,$date,$amount,$debit,$ref,$party='SYN-PART-1')=>
            $this->journal($company,$actor,$year,$period,$account,$offset,$number,$date,$amount,$debit,$ref,$party);
        $one=$this->item($company,$ar,$j($ar,'SYN-INV-1','2026-11-01',100,true,'SYN-OI-1'),'SYN-OI-1',100,'2026-11-15');
        $two=$this->item($company,$ar,$j($ar,'SYN-INV-2','2026-11-02',70,true,'SYN-OI-2'),'SYN-OI-2',70,'2026-12-15');
        $payable=$this->item($company,$ap,$j($ap,'SYN-INV-3','2026-11-03',90,false,'SYN-OI-3'),'SYN-OI-3',90,'2026-11-20');
        $payment=$j($ar,'SYN-PAY-1','2026-11-25',120,false,null);
        $supplier=$j($ap,'SYN-PAY-2','2026-11-26',40,true,null);
        $foreignParty=$j($ar,'SYN-PAY-3','2026-11-25',50,false,null,'SYN-PART-2');
        $s=app(SyntheticOpenItemSettlement::class);
        $this->denied(fn()=>$s->ageing($company,$reader,[$one],'2026-12-04'));
        $this->denied(fn()=>$s->ageing($other,$outsider,[$one],'2026-12-04'));
        $this->denied(fn()=>$s->allocate($company,$actor,$one,$foreignParty,100,'SYN-SET-8','preview'));
        $this->denied(fn()=>$s->allocate($company,$actor,$one,$supplier,100,'SYN-SET-8','preview'));
        $this->denied(fn()=>$s->allocate($company,$actor,$one,$payment,10001,'SYN-SET-8','preview'));
        $first=$s->allocate($company,$actor,$one,$payment,6000,'SYN-SET-1','preview');
        $stale=$s->allocate($company,$actor,$two,$payment,7000,'SYN-SET-2','preview');
        $this->assertSame(4000,$first['itemRemainingCents']);
        $this->assertSame(6000,$first['paymentRemainingCents']);
        $this->assertFalse($s->allocate($company,$actor,$one,$payment,6000,'SYN-SET-1','apply',$first['snapshot'])['replayed']);
        $this->assertTrue($s->allocate($company,$actor,$one,$payment,6000,'SYN-SET-1','apply',$first['snapshot'])['replayed']);
        $this->denied(fn()=>$s->allocate($company,$actor,$one,$payment,5000,'SYN-SET-1','apply',$first['snapshot']));
        $this->denied(fn()=>$s->allocate($company,$actor,$two,$payment,7000,'SYN-SET-2','apply',$stale['snapshot']));
        $second=$s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-2','preview');
        $s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-2','apply',$second['snapshot']);
        $this->denied(fn()=>$s->allocate($company,$actor,$one,$payment,1,'SYN-SET-3','preview'));
        $p=$s->allocate($company,$actor,$payable,$supplier,4000,'SYN-SET-3','preview');
        $s->allocate($company,$actor,$payable,$supplier,4000,'SYN-SET-3','apply',$p['snapshot']);
        $view=$s->ageing($company,$actor,[$one,$two,$payable],'2026-12-04');
        $this->assertSame(['receivable'=>5000,'payable'=>5000],$view['totals']);
        $this->assertSame(4000,$view['buckets']['receivable']['1_30']);
        $this->assertSame(1000,$view['buckets']['receivable']['not_due']);
        $this->assertSame(5000,$view['buckets']['payable']['1_30']);
        $this->assertSame('partial',$view['rows'][0]['status']);
        $this->denied(fn()=>$s->ageing($company,$actor,[$one],'2026-11-24'));
        $payment2=$j($ar,'SYN-PAY-4','2026-11-27',40,false,null);
        $close=$s->allocate($company,$actor,$one,$payment2,4000,'SYN-SET-4','preview');
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'closed']);
        $this->denied(fn()=>$s->allocate($company,$actor,$one,$payment2,4000,'SYN-SET-4','apply',$close['snapshot']));
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'open']);
        $s->allocate($company,$actor,$one,$payment2,4000,'SYN-SET-4','apply',$close['snapshot']);
        $this->assertSame('closed',$s->ageing($company,$actor,[$one],'2026-12-04')['rows'][0]['status']);
        $this->assertDatabaseCount('qa_open_item_allocations',4);
        $this->assertDatabaseHas('open_items',['id'=>$one,'open_amount'=>100,'status'=>'open']);
        $this->assertDatabaseCount('journals',7);
        // Reverse one split allocation in a later open accounting period.
        $dec=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$year,'period_no'=>12,
            'starts_on'=>'2026-12-01','ends_on'=>'2026-12-31','status'=>'open']);
        $rev=[$company,$actor,'SYN-SET-2','SYN-REV-1','2026-12-04',$year,$dec];
        $before=$s->paymentReconciliation($company,$actor,[$payment,$supplier,$foreignParty,$payment2]);
        $this->assertSame('matched',$before['rows'][0]['status']);
        $this->assertSame('unmatched',$before['rows'][2]['status']);
        $this->assertSame(16000,$before['totals']['receivable']['allocatedCents']);
        $this->denied(fn()=>$s->paymentReconciliation($other,$outsider,[$payment]));
        $bad=$rev;$bad[1]=$reader;$this->denied(fn()=>$s->reverseAllocation(...[...$bad,'preview']));
        $bad=$rev;$bad[0]=$other;$bad[1]=$outsider;$this->denied(fn()=>$s->reverseAllocation(...[...$bad,'preview']));
        $r=$s->reverseAllocation(...[...$rev,'preview']);
        $this->assertSame(7000,$r['itemRemainingCents']);
        $this->assertSame(6000,$r['paymentRemainingCents']);
        DB::table('accounting_periods')->where('id',$dec)->update(['status'=>'closed']);
        $this->denied(fn()=>$s->reverseAllocation(...[...$rev,'apply',$r['snapshot']]));
        DB::table('accounting_periods')->where('id',$dec)->update(['status'=>'open']);
        $this->assertFalse($s->reverseAllocation(...[...$rev,'apply',$r['snapshot']])['replayed']);
        $this->assertTrue($s->reverseAllocation(...[...$rev,'apply',$r['snapshot']])['replayed']);
        $bad=$rev;$bad[3]='SYN-REV-2';$this->denied(fn()=>$s->reverseAllocation(...[...$bad,'preview']));
        $this->assertTrue($s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-2','apply',$second['snapshot'])['reversed']);
        $this->assertSame(7000,$s->ageing($company,$actor,[$two],'2026-12-04')['rows'][0]['remainingCents']);
        $this->denied(fn()=>$s->ageing($company,$actor,[$two],'2026-12-03'));
        $after=$s->paymentReconciliation($company,$actor,[$payment]);
        $this->assertSame('partial',$after['rows'][0]['status']);
        $this->assertSame(6000,$after['rows'][0]['unallocatedCents']);
        $this->assertSame(1,$after['rows'][0]['activeAllocations']);
        DB::table('accounting_periods')->where('id',$period)->update(['status'=>'closed']);
        $this->denied(fn()=>$s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-5','preview'));
        $this->denied(fn()=>$s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-5','preview',null,'2026-12-03',$year,$dec));
        $replacement=$s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-5','preview',null,'2026-12-04',$year,$dec);
        $s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-5','apply',$replacement['snapshot'],'2026-12-04',$year,$dec);
        $this->assertTrue($s->allocate($company,$actor,$two,$payment,6000,'SYN-SET-5','apply',$replacement['snapshot'],'2026-12-04',$year,$dec)['replayed']);
        $this->assertSame('matched',$s->paymentReconciliation($company,$actor,[$payment])['rows'][0]['status']);
        $this->assertSame(1000,$s->ageing($company,$actor,[$two],'2026-12-04')['rows'][0]['remainingCents']);
        $this->assertDatabaseCount('qa_open_item_reversals',1);
        $this->assertDatabaseCount('qa_open_item_allocations',5);
        $this->assertDatabaseCount('journals',7);
        $this->assertDatabaseHas('open_items',['id'=>$two,'open_amount'=>70,'status'=>'open']);
        config(['finai.synthetic_open_item_settlement_enabled'=>false]);
        $this->denied(fn()=>$s->ageing($company,$actor,[$one],'2026-12-04'));
    }

    public function test_synthetic_bank_match_confirmation_records_evidence_without_allocating(): void
    {
        config(['finai.synthetic_bank_statement_import_enabled' => true]);
        $this->artisan('migrate', ['--path' => 'tests/fixtures/bank-import-migrations/2026_12_04_000001_create_qa_bank_transactions.php',
            '--force' => true])->assertExitCode(0);
        $company = Company::create(['name' => 'Synthetic statement matching', 'active' => true])->id;
        $actor = $this->actor($company, 'bankmatcher');
        $year = DB::table('fiscal_years')->insertGetId(['company_id' => $company, 'year' => 2026,
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => 'open']);
        $period = DB::table('accounting_periods')->insertGetId(['fiscal_year_id' => $year, 'period_no' => 12,
            'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'status' => 'open']);
        $ar = $this->account($company, '1200', 'synthetic_receivable', true);
        $otherAr = $this->account($company, '1201', 'synthetic_receivable', true);
        $offset = $this->account($company, '1100', 'synthetic', false);
        $item = fn ($account, $n, $reference) => $this->item($company, $account,
            $this->journal($company, $actor, $year, $period, $account, $offset, "SYN-INV-$n",
                '2026-12-01', 120, true, $reference), $reference, 120, '2026-12-31');

        $expected = $item($ar, 21, 'SYN-OI-21');
        $item($ar, 22, 'SYN-OI-22'); // Same open amount is not a matching reference.
        $s = app(SyntheticBankStatementImport::class);
        $row = fn ($n, $amount, $reference) => ['transactionId' => "SYN-TXN-$n", 'bookedOn' => '2026-12-04',
            'amountCents' => $amount, 'reference' => $reference];
        $s->import($company, $actor, 'SYN-BANK-1', [
            $row(21, 6000, '  syn-oi-21  '), $row(22, 13000, 'SYN-OI-21'),
            $row(23, -6000, 'SYN-OI-21'), $row(24, 6000, 'SYN-OI-99'), $row(27, 6000, 'SYN-OI-21'),
        ]);
        $suggest = fn ($n) => $s->suggest($company, $actor, 'SYN-BANK-1', "SYN-TXN-$n", '2026-12-04');

        $match = $suggest(21);
        $this->assertSame($expected, $match['openItemId']);
        $this->assertSame('EUR', $match['currency']);
        $this->assertSame(12000, $match['openBalanceCents']);
        $this->assertSame(6000, $match['projectedRemainingCents']);
        $this->assertNull($suggest(22)); // More than the current balance.
        $this->assertNull($suggest(23)); // Outflow, not a receipt.
        $this->assertNull($suggest(24)); // No exact reference.
        $this->assertNull($suggest(25)); // Transaction not imported.
        $this->assertDatabaseCount('qa_bank_confirmations', 0);
        $confirm = fn ($n, $snapshot) => $s->confirm($company, $actor, 'SYN-BANK-1', "SYN-TXN-$n", '2026-12-04', $snapshot);
        $this->denied(fn () => $confirm(27, $match['snapshot'])); // Wrong transaction identity.
        $secondMatch = $suggest(27);
        $saved = $confirm(27, $secondMatch['snapshot']);
        $this->assertFalse($saved['replayed']);
        $this->assertFalse($saved['posted']);
        $replay = $confirm(27, $secondMatch['snapshot']);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($saved['confirmationId'], $replay['confirmationId']);
        $this->assertNull($suggest(27));
        $this->denied(fn () => $confirm(27, $match['snapshot']));

        // Existing synthetic QA allocation changes available balance; no bank suggestion is applied.
        $payment = $this->journal($company, $actor, $year, $period, $ar, $offset, 'SYN-PAY-24',
            '2026-12-03', 80, false, null);
        $settlement = app(SyntheticOpenItemSettlement::class);
        $plan = $settlement->allocate($company, $actor, $expected, $payment, 8000, 'SYN-SET-21', 'preview');
        $settlement->allocate($company, $actor, $expected, $payment, 8000, 'SYN-SET-21', 'apply', $plan['snapshot']);
        $this->assertNull($suggest(21)); // 60 EUR exceeds the actual 40 EUR remaining.
        $this->denied(fn () => $confirm(21, $match['snapshot']));
        $s->import($company, $actor, 'SYN-BANK-1', [$row(26, 3000, 'SYN-OI-21')]);
        $this->assertSame(1000, $suggest(26)['projectedRemainingCents']);


        // Even a writer authorized in both tenants cannot mix their rows or totals.
        $otherCompany = Company::create(['name' => 'Synthetic bank other tenant', 'active' => true])->id;
        $role = DB::table('company_user')->where('company_id', $company)->where('user_id', $actor)->value('role_id');
        User::query()->findOrFail($actor)->companies()->attach($otherCompany, ['role_id' => $role, 'status' => 'active']);
        $s->import($otherCompany, $actor, 'SYN-BANK-1', [$row(21, 8888, 'SYN-OI-21'), $row(99, -999, 'SYN-OI-21')]);
        $auditCount = DB::table('audit_logs')->count();
        $view = $s->unassigned($company, $actor, 'SYN-BANK-1', '2026-12-04');
        $this->assertSame('EUR', $view['currency']);
        $this->assertSame(['unassignedCount' => 6, 'incomingCents' => 34000, 'outgoingCents' => 6000, 'netCents' => 28000],
            $view['summary']);
        $this->assertNull($view['nextAfterId']);
        $rows = array_column($view['rows'], null, 'transactionId');
        $this->assertSame('confirmed_evidence', $rows['SYN-TXN-27']['reviewState']);
        $this->assertSame('unassigned', $rows['SYN-TXN-27']['financialStatus']);
        $this->assertSame('proposal_available', $rows['SYN-TXN-26']['reviewState']);
        $this->assertSame($expected, $rows['SYN-TXN-26']['proposedOpenItemId']);
        $this->assertSame('no_proposal', $rows['SYN-TXN-23']['reviewState']);
        $this->assertSame('outgoing', $rows['SYN-TXN-23']['direction']);
        $this->assertSame(-6000, $rows['SYN-TXN-23']['signedAmountCents']);
        $this->assertArrayNotHasKey('SYN-TXN-99', $rows);
        $this->assertSame(['unassignedCount' => 2, 'incomingCents' => 8888, 'outgoingCents' => 999, 'netCents' => 7889],
            $s->unassigned($otherCompany, $actor, 'SYN-BANK-1', '2026-12-04')['summary']);
        $this->assertSame($auditCount, DB::table('audit_logs')->count());
        $this->assertDatabaseCount('qa_bank_transactions', 8);
        $this->assertDatabaseCount('qa_bank_confirmations', 1);
        $this->assertDatabaseCount('qa_open_item_allocations', 1);

        $item($otherAr, 23, 'SYN-OI-21'); // Same reference on another eligible account: ambiguous.
        $this->assertNull($suggest(26));
        $this->assertNull($suggest(21));
        $this->assertDatabaseCount('qa_open_item_allocations', 1);
        $this->assertDatabaseCount('journals', 4);
        $this->assertDatabaseCount('qa_bank_confirmations', 1);
        $this->assertSame(1, DB::table('audit_logs')->where('company_id', $company)
            ->where('actor_user_id', $actor)->where('event_type', 'synthetic_bank.confirmation_recorded')->count());
        $this->assertDatabaseHas('qa_bank_confirmations', ['id' => $saved['confirmationId'],
            'actor_id' => $actor, 'snapshot' => $secondMatch['snapshot']]);
        $this->assertDatabaseHas('open_items', ['id' => $expected, 'open_amount' => 120, 'status' => 'open']);
    }
}
