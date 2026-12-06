<?php

namespace Tests\Feature;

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

    public function test_synthetic_statement_import_and_confirmed_payment_link(): void
    {
        config(['finai.synthetic_bank_statement_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/2026_12_05_000003_create_qa_bank_statement_tables.php','--force'=>true])->assertExitCode(0);
        $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/2026_12_05_000004_create_qa_bank_item_reviews.php','--force'=>true])->assertExitCode(0);
        $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/2026_12_05_000005_create_qa_bank_link_revocations.php','--force'=>true])->assertExitCode(0);
        $this->artisan('migrate',['--path'=>'tests/fixtures/settlement-migrations/2026_12_06_000006_create_qa_bank_journal_proposals.php','--force'=>true])->assertExitCode(0);
        $company=Company::create(['name'=>'Synthetic bank A','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic bank B','active'=>true])->id;
        $actor=$this->actor($company,'bank-writer');$limited=$this->actor($company,'bank-limited');
        $outsider=$this->actor($other,'bank-outsider');
        foreach ([$actor,$outsider] as $u) {
            $role=DB::table('company_user')->where('user_id',$u)->value('role_id');
            foreach (['bank.read','bank.reconcile'] as $key) {
                $permission=DB::table('permissions')->where('key',$key)->value('id') ??
                    DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
                DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$permission]);
            }
        }
        $year=DB::table('fiscal_years')->insertGetId(['company_id'=>$company,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$year,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $ar=$this->account($company,'1200','synthetic_receivable',true);
        $ap=$this->account($company,'2200','synthetic_payable',true);
        $bank=$this->account($company,'1100','synthetic_bank',false);
        $otherBank=$this->account($company,'1101','synthetic_bank',false);
        $offset=$this->account($company,'7600','synthetic',false);
        $invoice=$this->journal($company,$actor,$year,$period,$ar,$offset,'SYN-INV-11','2026-11-01',100,true,'SYN-OI-11');
        $item=$this->item($company,$ar,$invoice,'SYN-OI-11',100,'2026-11-15');
        $supplierInvoice=$this->journal($company,$actor,$year,$period,$ap,$offset,'SYN-INV-12','2026-11-01',90,false,'SYN-OI-12');
        $supplierItem=$this->item($company,$ap,$supplierInvoice,'SYN-OI-12',90,'2026-11-15');
        $payment=$this->journal($company,$actor,$year,$period,$ar,$bank,'SYN-PAY-11','2026-11-25',60,false,null);
        $supplierPayment=$this->journal($company,$actor,$year,$period,$ap,$bank,'SYN-PAY-12','2026-11-26',40,true,null);
        $wrongBankPayment=$this->journal($company,$actor,$year,$period,$ar,$otherBank,'SYN-PAY-13','2026-11-25',60,false,null);
        $s=app(SyntheticOpenItemSettlement::class);
        $header="transaction,date,partner,item_reference,amount_cents,currency\n";
        $csv=$header."SYN-BTX-1,2026-11-25,SYN-PART-1,SYN-OI-11,6000,EUR\n".
            "SYN-BTX-2,2026-11-26,SYN-PART-1,SYN-OI-12,-4000,EUR\n".
            "SYN-BTX-3,2026-11-25,SYN-PART-1,,6000,EUR\n";
        $this->denied(fn()=>$s->importBankStatement($company,$limited,$bank,'SYN-BST-1',$csv,'preview'));
        $this->denied(fn()=>$s->importBankStatement($other,$outsider,$bank,'SYN-BST-1',$csv,'preview'));
        $this->denied(fn()=>$s->importBankStatement($company,$actor,$bank,'SYN-BST-1',str_replace('EUR','USD',$csv),'preview'));
        $this->denied(fn()=>$s->importBankStatement($company,$actor,$bank,'SYN-BST-1',str_replace('SYN-BTX-3','SYN-BTX-1',$csv),'preview'));
        $preview=$s->importBankStatement($company,$actor,$bank,'SYN-BST-1',$csv,'preview');
        $this->assertCount(3,$preview['rows']);
        // Same immutable canonical snapshot regardless of transport format.
        $entry=fn($id,$date,$amount,$direction,$tag,$item)=>
            '<Ntry><Amt Ccy="EUR">'.$amount.'</Amt><CdtDbtInd>'.$direction.'</CdtDbtInd>'.
            '<Sts><Cd>BOOK</Cd></Sts><BookgDt><Dt>'.$date.'</Dt></BookgDt><AcctSvcrRef>'.$id.'</AcctSvcrRef>'.
            '<NtryDtls><TxDtls><RltdPties><'.$tag.'><Pty><Nm>SYN-PART-1</Nm></Pty></'.$tag.'></RltdPties>'.
            ($item===null?'':'<RmtInf><Ustrd>'.$item.'</Ustrd></RmtInf>').'</TxDtls></NtryDtls></Ntry>';
        $xml='<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">'.
            '<BkToCstmrStmt><GrpHdr><MsgId>SYN-MSG-1</MsgId><CreDtTm>2026-11-27T00:00:00Z</CreDtTm></GrpHdr>'.
            '<Stmt><Id>SYN-BST-1</Id><Acct><Id><Othr><Id>SYN-BANK-1100</Id></Othr></Id><Ccy>EUR</Ccy></Acct>'.
            $entry('SYN-BTX-1','2026-11-25','60.00','CRDT','Dbtr','SYN-OI-11').
            $entry('SYN-BTX-2','2026-11-26','40','DBIT','Cdtr','SYN-OI-12').
            $entry('SYN-BTX-3','2026-11-25','60.0','CRDT','Dbtr',null).'</Stmt></BkToCstmrStmt></Document>';
        $this->assertSame($preview,$s->importBankCamt053($company,$actor,$bank,'SYN-BST-1',$xml,'preview'));
        $this->denied(fn()=>$s->importBankCamt053($company,$limited,$bank,'SYN-BST-1',$xml,'preview'));
        $this->denied(fn()=>$s->importBankCamt053($other,$outsider,$bank,'SYN-BST-1',$xml,'preview'));
        foreach ([
            str_replace('SYN-BANK-1100','SYN-BANK-1101',$xml),
            str_replace('camt.053.001.08','camt.053.001.02',$xml),
            str_replace('60.00','60.001',$xml),
            str_replace('40</Amt>','-40</Amt>',$xml),
            str_replace('>BOOK<','>PDNG<',$xml),
            str_replace('2026-11-25','2026-02-30',$xml),
            str_replace('SYN-BTX-3','SYN-BTX-1',$xml),
            str_replace('<Document ','<!DOCTYPE Document [<!ENTITY x SYSTEM "file:///nonexistent">]><Document ',$xml),
            str_replace('Ccy="EUR"','Ccy="USD"',$xml),
            str_replace('</TxDtls>','</TxDtls><TxDtls/>',$xml),
        ] as $invalid) $this->denied(fn()=>$s->importBankCamt053($company,$actor,$bank,'SYN-BST-1',$invalid,'preview'));

        $this->assertDatabaseCount('qa_bank_transactions',0);
        $this->denied(fn()=>$s->importBankStatement($company,$actor,$bank,'SYN-BST-1',$csv,'apply',str_repeat('0',64)));
        $this->assertFalse($s->importBankCamt053($company,$actor,$bank,'SYN-BST-1',$xml,'apply',$preview['snapshot'])['replayed']);
        $this->assertTrue($s->importBankStatement($company,$actor,$bank,'SYN-BST-1',str_replace("\n","\r\n",$csv),'apply',$preview['snapshot'])['replayed']);
        $this->assertTrue($s->importBankCamt053($company,$actor,$bank,'SYN-BST-1',$xml,'apply',$preview['snapshot'])['replayed']);
        $this->denied(fn()=>$s->importBankCamt053($company,$actor,$bank,'SYN-BST-9',str_replace('SYN-BST-1','SYN-BST-9',$xml),'preview'));

        $this->denied(fn()=>$s->importBankStatement($company,$actor,$bank,'SYN-BST-2',$csv,'preview'));
        $this->denied(fn()=>$s->importBankStatement($company,$actor,$bank,'SYN-BST-1',str_replace('6000','6001',$csv),'apply',$preview['snapshot']));
        $this->assertDatabaseCount('qa_bank_statements',1);
        $this->assertDatabaseCount('qa_bank_transactions',3);
        $before=$s->bankStatementOverview($company,$actor,'SYN-BST-1');
        $this->assertSame(12000,$before['totals']['unlinkedInflowCents']);
        $this->assertSame(4000,$before['totals']['unlinkedOutflowCents']);
        $asOf='2026-12-05';
        $r=$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1',$asOf,'preview');
        $this->assertSame('proposal_available',$r['status']);
        $this->assertSame($item,$r['proposal']['itemId']);
        $this->assertSame(4000,$r['proposal']['projectedRemainingCents']);
        $this->assertFalse($r['proposal']['reserved']);
        $this->assertSame('no_proposal',$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-3',$asOf,'preview')['status']);
        $this->assertSame('no_proposal',$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1','2026-11-24','preview')['status']);
        $this->denied(fn()=>$s->reviewUnbookedBankItem($other,$outsider,$bank,'SYN-BTX-1',$asOf,'preview'));
        $this->denied(fn()=>$s->reviewUnbookedBankItem($company,$limited,$bank,'SYN-BTX-1',$asOf,'preview'));
        DB::table('open_items')->where('id',$item)->update(['due_date'=>'2026-11-16']);
        $this->denied(fn()=>$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1',$asOf,'confirm',$r['proposal']['snapshot']));
        DB::table('open_items')->where('id',$item)->update(['due_date'=>'2026-11-15']);
        $this->assertFalse($s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1',$asOf,'confirm',$r['proposal']['snapshot'])['replayed']);
        $this->assertTrue($s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1',$asOf,'confirm',$r['proposal']['snapshot'])['replayed']);
        $outReview=$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-2',$asOf,'preview');
        $this->assertSame($supplierItem,$outReview['proposal']['itemId']);
        $this->assertSame('payable',$outReview['proposal']['direction']);
        $s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-2',$asOf,'confirm',$outReview['proposal']['snapshot']);
        $reviewed=$s->bankStatementOverview($company,$actor,'SYN-BST-1',$asOf);
        $this->assertSame(['review_confirmed','review_confirmed','no_proposal'],array_column($reviewed['rows'],'reviewState'));
        $this->assertSame(12000,$reviewed['assignmentTotals']['unassignedInflowCents']);
        $this->assertSame(4000,$reviewed['assignmentTotals']['unassignedOutflowCents']);
        $this->assertSame(0,$reviewed['assignmentTotals']['allocatedInflowCents']);
        // Posted payment already exists on the same bank account/date/amount: no new journal proposal.
        $this->assertSame('no_proposal',$s->proposeBankJournal($company,$actor,$bank,'SYN-BTX-1',$asOf,$year,$period,'preview')['status']);
        $this->assertSame('no_proposal',$s->proposeBankJournal($company,$actor,$bank,'SYN-BTX-2',$asOf,$year,$period,'preview')['status']);
        $this->assertDatabaseCount('qa_bank_item_reviews',2);
        $this->assertDatabaseCount('qa_bank_payment_links',0);
        $this->assertDatabaseCount('qa_open_item_allocations',0);
        $this->denied(fn()=>$s->bankOpenItemSuggestions($company,$actor,$bank,'SYN-BTX-1',[$item]));
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$wrongBankPayment,'preview'));
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$supplierPayment,'preview'));
        $link=$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$payment,'preview');
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$payment,'apply',str_repeat('0',64)));
        $s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$payment,'apply',$link['snapshot']);
        $this->assertTrue($s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$payment,'apply',$link['snapshot'])['replayed']);
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-3',$payment,'preview'));
        $link2=$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-2',$supplierPayment,'preview');
        $s->linkBankPayment($company,$actor,$bank,'SYN-BTX-2',$supplierPayment,'apply',$link2['snapshot']);
        $suggest=$s->bankOpenItemSuggestions($company,$actor,$bank,'SYN-BTX-1',[$item,$supplierItem]);
        $this->assertCount(1,$suggest['matches']);$this->assertSame($item,$suggest['matches'][0]['itemId']);
        $this->assertSame(6000,$suggest['matches'][0]['suggestedCents']);
        $this->assertSame(4000,$s->bankOpenItemSuggestions($company,$actor,$bank,'SYN-BTX-2',[$item,$supplierItem])['matches'][0]['suggestedCents']);
        $this->assertDatabaseCount('qa_open_item_allocations',0);
        $p=$s->allocate($company,$actor,$item,$payment,6000,'SYN-SET-11','preview');
        $s->allocate($company,$actor,$item,$payment,6000,'SYN-SET-11','apply',$p['snapshot']);
        $this->assertSame([],$s->bankOpenItemSuggestions($company,$actor,$bank,'SYN-BTX-1',[$item])['matches']);
        $after=$s->bankStatementOverview($company,$actor,'SYN-BST-1');
        $this->assertSame(6000,$after['totals']['linkedInflowCents']);
        $this->assertSame(4000,$after['totals']['linkedOutflowCents']);
        $this->assertSame(6000,$after['totals']['unlinkedInflowCents']);
        $this->assertSame(0,$after['totals']['unlinkedOutflowCents']);
        $assigned=$s->bankStatementOverview($company,$actor,'SYN-BST-1',$asOf);
        $this->assertSame(['historical_review','historical_review','no_proposal'],array_column($assigned['rows'],'reviewState'));
        $this->assertSame(6000,$assigned['assignmentTotals']['allocatedInflowCents']);
        $this->assertSame(6000,$assigned['assignmentTotals']['unassignedInflowCents']);
        $this->assertSame(4000,$assigned['assignmentTotals']['unassignedOutflowCents']);
        $this->assertSame('historical_review',$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1',$asOf,'preview')['status']);
        $this->assertDatabaseCount('qa_bank_item_reviews',2);
        $this->assertDatabaseCount('qa_bank_payment_links',2);
        $this->assertDatabaseCount('journals',5);
        $this->assertDatabaseHas('open_items',['id'=>$item,'open_amount'=>100,'status'=>'open']);
        $this->denied(fn()=>$s->bankStatementOverview($other,$outsider,'SYN-BST-1'));
        // A payment with active settlements cannot be disconnected.
        $dec=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$year,'period_no'=>12,
            'starts_on'=>'2026-12-01','ends_on'=>'2026-12-31','status'=>'open']);
        $rev=[$company,$actor,$bank,'SYN-BTX-1','SYN-BREV-1','2026-12-05',$year,$dec];
        $this->denied(fn()=>$s->revokeBankPaymentLink(...[...$rev,'preview']));
        $undo=$s->reverseAllocation($company,$actor,'SYN-SET-11','SYN-REV-11','2026-12-05',$year,$dec,'preview');
        $s->reverseAllocation($company,$actor,'SYN-SET-11','SYN-REV-11','2026-12-05',$year,$dec,'apply',$undo['snapshot']);
        $this->assertSame(10000,$s->ageing($company,$actor,[$item],$asOf)['rows'][0]['remainingCents']);
        $r=$s->revokeBankPaymentLink(...[...$rev,'preview']);
        $this->assertSame($link['snapshot'],$r['linkSnapshot']);
        $this->denied(fn()=>$s->revokeBankPaymentLink(...[...$rev,'apply',str_repeat('0',64)]));
        DB::table('accounting_periods')->where('id',$dec)->update(['status'=>'closed']);
        $this->denied(fn()=>$s->revokeBankPaymentLink(...[...$rev,'apply',$r['snapshot']]));
        DB::table('accounting_periods')->where('id',$dec)->update(['status'=>'open']);
        $this->assertFalse($s->revokeBankPaymentLink(...[...$rev,'apply',$r['snapshot']])['replayed']);
        $this->assertTrue($s->revokeBankPaymentLink(...[...$rev,'apply',$r['snapshot']])['replayed']);
        $history=$s->bankPaymentLinkHistory($company,$actor,$bank,'SYN-BTX-1');
        $this->assertNull($history['activeSnapshot']);
        $this->assertSame('revoked',$history['events'][0]['status']);
        $this->assertSame($link['snapshot'],$history['events'][0]['link']['snapshot']);
        $this->assertSame($r['snapshot'],$history['events'][0]['revocation']['snapshot']);
        $this->assertSame('historical_review',$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-1',$asOf,'preview')['status']);
        $corrected=$s->bankStatementOverview($company,$actor,'SYN-BST-1',$asOf);
        $this->assertSame(12000,$corrected['totals']['unlinkedInflowCents']);
        $this->assertSame(12000,$corrected['assignmentTotals']['unassignedInflowCents']);
        $this->denied(fn()=>$s->bankStatementOverview($company,$actor,'SYN-BST-1','2026-12-04'));
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-1',$payment,'apply',$link['snapshot']));
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-3',$payment,'preview'));
        $this->denied(fn()=>$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-3',$payment,'preview',null,'2026-12-04',$year,$dec));
        $replacement=$s->linkBankPayment($company,$actor,$bank,'SYN-BTX-3',$payment,'preview',null,$asOf,$year,$dec);
        $s->linkBankPayment($company,$actor,$bank,'SYN-BTX-3',$payment,'apply',$replacement['snapshot'],$asOf,$year,$dec);
        $this->assertTrue($s->linkBankPayment($company,$actor,$bank,'SYN-BTX-3',$payment,'apply',$replacement['snapshot'],$asOf,$year,$dec)['replayed']);
        $this->assertSame($replacement['snapshot'],$s->bankPaymentLinkHistory($company,$actor,$bank,'SYN-BTX-3')['activeSnapshot']);
        $this->assertTrue($s->revokeBankPaymentLink(...[...$rev,'apply',$r['snapshot']])['replayed']);
        $this->assertSame($replacement['snapshot'],$s->bankPaymentLinkHistory($company,$actor,$bank,'SYN-BTX-3')['activeSnapshot']);
        $this->assertDatabaseCount('qa_bank_payment_links',3);
        $this->assertDatabaseCount('qa_bank_link_revocations',1);
        $this->assertDatabaseCount('journals',5);
        // A shared reference across two eligible receivable accounts is ambiguous even at an exact amount.
        $ar2=$this->account($company,'1201','synthetic_receivable',true);
        $a1=$this->journal($company,$actor,$year,$period,$ar,$offset,'SYN-INV-21','2026-11-01',60,true,'SYN-OI-21');
        $a2=$this->journal($company,$actor,$year,$period,$ar2,$offset,'SYN-INV-22','2026-11-01',60,true,'SYN-OI-21');
        $this->item($company,$ar,$a1,'SYN-OI-21',60,'2026-11-15');
        $this->item($company,$ar2,$a2,'SYN-OI-21',60,'2026-11-15');
        $ambiguous=$header."SYN-BTX-4,2026-11-25,SYN-PART-1,SYN-OI-21,6000,EUR\n";
        $amb=$s->importBankStatement($company,$actor,$bank,'SYN-BST-2',$ambiguous,'preview');
        $s->importBankStatement($company,$actor,$bank,'SYN-BST-2',$ambiguous,'apply',$amb['snapshot']);
        $this->assertSame('no_proposal',$s->reviewUnbookedBankItem($company,$actor,$bank,'SYN-BTX-4',$asOf,'preview')['status']);
        $this->assertDatabaseCount('qa_bank_item_reviews',2);

        // A separate statement without existing bank-side journal entries.
        $newCsv=$header."SYN-BTX-5,2026-12-02,SYN-PART-1,SYN-OI-11,3500,EUR\n".
            "SYN-BTX-6,2026-12-03,SYN-PART-1,SYN-OI-12,-2000,EUR\n";
        $new=$s->importBankStatement($company,$actor,$bank,'SYN-BST-3',$newCsv,'preview');
        $s->importBankStatement($company,$actor,$bank,'SYN-BST-3',$newCsv,'apply',$new['snapshot']);
        $args=[$company,$actor,$bank,'SYN-BTX-5',$asOf,$year,$dec];
        $this->assertSame('no_proposal',$s->proposeBankJournal(...[...$args,'preview'])['status']);
        foreach (['SYN-BTX-5','SYN-BTX-6'] as $ref) {
            $review=$s->reviewUnbookedBankItem($company,$actor,$bank,$ref,$asOf,'preview');
            $s->reviewUnbookedBankItem($company,$actor,$bank,$ref,$asOf,'confirm',$review['proposal']['snapshot']);
        }
        $plan=$s->proposeBankJournal(...[...$args,'preview']);
        $this->assertSame('proposal_available',$plan['status']);
        $p=$plan['proposal'];
        $this->assertSame(3500,$p['totalDebitCents']);$this->assertSame(3500,$p['totalCreditCents']);
        $this->assertSame($bank,$p['lines'][0]['accountId']);$this->assertSame(3500,$p['lines'][0]['debitCents']);
        $this->assertSame($ar,$p['lines'][1]['accountId']);$this->assertSame(3500,$p['lines'][1]['creditCents']);
        $this->assertSame(6500,$p['projectedRemainingCents']);$this->assertFalse($p['postingAllowed']);
        $this->assertFalse($p['reserved']);
        $this->assertDatabaseCount('qa_bank_journal_proposals',0);
        $bad=$args;$bad[1]=$limited;$this->denied(fn()=>$s->proposeBankJournal(...[...$bad,'preview']));
        $bad=$args;$bad[0]=$other;$bad[1]=$outsider;$this->denied(fn()=>$s->proposeBankJournal(...[...$bad,'preview']));
        $bad=$args;$bad[6]=$period;$this->denied(fn()=>$s->proposeBankJournal(...[...$bad,'preview']));
        $this->denied(fn()=>$s->proposeBankJournal(...[...$args,'confirm',str_repeat('0',64)]));
        DB::table('open_items')->where('id',$item)->update(['due_date'=>'2026-11-16']);
        $this->denied(fn()=>$s->proposeBankJournal(...[...$args,'confirm',$p['snapshot']]));
        DB::table('open_items')->where('id',$item)->update(['due_date'=>'2026-11-15']);
        $this->assertFalse($s->proposeBankJournal(...[...$args,'confirm',$p['snapshot']])['replayed']);
        $this->assertTrue($s->proposeBankJournal(...[...$args,'confirm',$p['snapshot']])['replayed']);
        $this->assertSame('confirmed_review',$s->proposeBankJournal(...[...$args,'preview'])['status']);
        $outArgs=$args;$outArgs[3]='SYN-BTX-6';
        $out=$s->proposeBankJournal(...[...$outArgs,'preview'])['proposal'];
        $this->assertSame(2000,$out['lines'][0]['creditCents']);
        $this->assertSame($ap,$out['lines'][1]['accountId']);$this->assertSame(2000,$out['lines'][1]['debitCents']);
        // Any existing draft with the exact source reference blocks even before a bank line exists.
        $draft=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$dec,
            'number'=>'SYN-PAY-23','posting_date'=>'2026-12-03','document_ref'=>'SYN-BTX-6',
            'description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$actor]);
        $this->assertSame('no_proposal',$s->proposeBankJournal(...[...$outArgs,'preview'])['status']);
        $this->denied(fn()=>$s->proposeBankJournal(...[...$outArgs,'confirm',$out['snapshot']]));
        DB::table('journals')->where('id',$draft)->where('company_id',$company)->where('status','draft')->delete();
        $s->proposeBankJournal(...[...$outArgs,'confirm',$out['snapshot']]);
        $this->assertDatabaseCount('qa_bank_journal_proposals',2);
        $this->assertDatabaseCount('journals',7);
        $this->assertDatabaseCount('qa_open_item_allocations',1);
        $this->assertSame(10000,$s->ageing($company,$actor,[$item],$asOf)['rows'][0]['remainingCents']);
        $summary=$s->bankStatementOverview($company,$actor,'SYN-BST-3',$asOf);
        $this->assertSame(3500,$summary['assignmentTotals']['unassignedInflowCents']);
        $this->assertSame(2000,$summary['assignmentTotals']['unassignedOutflowCents']);
        DB::table('accounting_periods')->where('id',$dec)->update(['status'=>'closed']);
        $this->assertSame('historical_confirmation',$s->proposeBankJournal(...[...$args,'preview'])['status']);
        DB::table('accounting_periods')->where('id',$dec)->update(['status'=>'open']);
        $this->journal($company,$actor,$year,$dec,$ar,$bank,'SYN-PAY-22','2026-12-02',35,false,null);
        $this->assertSame('historical_confirmation',$s->proposeBankJournal(...[...$args,'preview'])['status']);
        $this->assertDatabaseCount('qa_bank_journal_proposals',2);
        config(['finai.synthetic_bank_statement_enabled'=>false]);
        $this->denied(fn()=>$s->bankStatementOverview($company,$actor,'SYN-BST-1'));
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
}
