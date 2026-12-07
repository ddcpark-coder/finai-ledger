<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticVatRegister;
use App\Application\Accounting\PostJournal;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticVatRegisterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php','2026_11_02_000004_create_incoming_invoice_tables.php',
            '2026_11_02_000006_create_issued_invoice_tables.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_vat_register_enabled'=>true]);
    }

    private function actor(int $company,string $name,array $permissions): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-vat-'.$name,'name'=>'Synthetic VAT']);
        foreach ($permissions as $key) {
            $p=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$p]);
        }
        $u->companies()->attach($company,['role_id'=>$role,'status'=>'active']);
        return $u->id;
    }

    private function money(int $c): string
    {
        return intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);
    }

    private function invoice(int $company,int $actor,int $year,int $period,int $party,bool $out,int $seq,array $amounts,array $deductions=[],?int $original=null,string $date='2026-11-15'): array
    {
        $dir=$out?'output':'input';$prefix=$out?'SYN-VAT-OUT-':'SYN-VAT-IN-';
        $credit=$original!==null;$debitGross=$out!==$credit;
        $ref=$prefix.($credit?'CN-'.$original.'-':'').$seq;
        $signed=fn(int $c): string=>($credit && $c>0?'-':'').$this->money($c);
        $accounts=[];
        foreach ($out?['synthetic_receivable','synthetic_revenue','synthetic_vat_output']:
            ['synthetic_payable','synthetic_expense','synthetic_vat_input'] as $i=>$type) {
            $code=(string)(1000+$seq*10+$i);
            if ($credit) {
                $source=DB::table($out?'issued_invoices':'incoming_invoices')->where('id',$original)->first();
                $accounts[]=DB::table('journal_entries as e')->join('accounts as a','a.id','=','e.account_id')
                    ->where('e.journal_id',$source->journal_id)->where('a.type',$type)->value('a.id');
                // A zero-deduction source has no VAT entry; keep a fixture account for that unused role.
                if ($accounts[$i]!==null) continue;
                array_pop($accounts);
            }
            $accounts[]=DB::table('accounts')->insertGetId(['company_id'=>$company,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>$type,'requires_open_item'=>$i===0]);
        }
        $j=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$period,
            'number'=>'SYN-VAT-J-'.$seq,'document_ref'=>$ref,'posting_date'=>$date,'description'=>'Synthetic isolated VAT journal',
            'status'=>'draft','created_by'=>$actor]);
        $base=0;$vat=0;$nonDeductible=0;$lines=[];$taxIds=[];$idx=0;
        foreach ($amounts as $rate=>$n) {
            $t=intdiv($n*$rate+500,1000);$base+=$n;$vat+=$t;
            $bps=$out?10000:($deductions[$rate]??10000);
            $eligible=intdiv($t*$bps+5000,10000);$nonDeductible+=$t-$eligible;
            $tag=$out?'SYN-VAT-OUT-'.$rate:($bps===10000?'SYN-VAT-IN-FULL-'.$rate:
                ($bps===0?'SYN-VAT-IN-NONE-'.$rate:'SYN-VAT-IN-PART-'.$rate.'-'.$bps));
            $code=DB::table('tax_codes')->where('company_id',$company)->where('code',$tag)->value('id') ??
                DB::table('tax_codes')->insertGetId(['company_id'=>$company,'code'=>$tag,
                    'name'=>'Synthetic VAT '.$rate,'rate'=>$rate/10,'direction'=>$dir]);
            $lines[]=['line_no'=>++$idx,'description'=>'Synthetic VAT line','quantity'=>1,'unit_price'=>$this->money($n),
                'net_amount'=>$signed($n),'tax_rate'=>$rate/10,'tax_amount'=>$signed($t),
                'gross_amount'=>$signed($n+$t),'tax_code_id'=>$code];
            $taxIds[$rate]=$code;
            if ($eligible>0) DB::table('journal_entries')->insert(['journal_id'=>$j,'line_no'=>$idx+2,'account_id'=>$accounts[2],
                'tax_code_id'=>$code,'debit'=>$debitGross?0:$this->money($eligible),'credit'=>$debitGross?$this->money($eligible):0]);
        }
        DB::table('journal_entries')->insert([
            ['journal_id'=>$j,'line_no'=>1,'account_id'=>$accounts[0],'partner_id'=>$party,
                'debit'=>$debitGross?$this->money($base+$vat):0,'credit'=>$debitGross?0:$this->money($base+$vat)],
            ['journal_id'=>$j,'line_no'=>2,'account_id'=>$accounts[1],'partner_id'=>null,
                'debit'=>$debitGross?0:$this->money($base+$nonDeductible),'credit'=>$debitGross?$this->money($base+$nonDeductible):0],
        ]);
        app(PostJournal::class)->execute($j,$actor);
        $data=['company_id'=>$company,'partner_id'=>$party,'journal_id'=>$j,'issue_date'=>$date,'service_date'=>$date,
            'currency'=>'EUR','net_amount'=>$signed($base),'tax_amount'=>$signed($vat),
            'gross_amount'=>$signed($base+$vat),'status'=>$out?'issued':'posted'];
        if ($out) {
            $id=DB::table('issued_invoices')->insertGetId($data+['number'=>$ref,'created_by'=>$actor]);
        } else {
            $doc=DB::table('documents')->insertGetId(['company_id'=>$company,'uploaded_by'=>$actor,
                'original_name'=>'synthetic.pdf','mime_type'=>'application/pdf','size_bytes'=>1,'sha256'=>hash('sha256','synthetic-vat-'.$seq),
                'storage_disk'=>'synthetic_vat_qa','storage_path'=>'synthetic-only']);
            $id=DB::table('incoming_invoices')->insertGetId($data+['invoice_number'=>$ref,'document_id'=>$doc,'source_type'=>'synthetic_vat_qa']);
        }
        foreach ($lines as $l) DB::table($out?'issued_invoice_lines':'incoming_invoice_lines')->insert(
            $l+[$out?'issued_invoice_id':'incoming_invoice_id'=>$id]);
        return [$id,$j,$taxIds];
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Invalid synthetic VAT evidence accepted.');}
        catch (\DomainException) {$this->assertTrue(true);}
    }

    public function test_credit_notes_use_original_capacity_across_periods_and_deduction_codes(): void
    {
        $c=Company::create(['name'=>'Synthetic VAT credit','active'=>true])->id;
        $actor=$this->actor($c,'credit-writer',['ledger.post','tax.read','tax.prepare']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $nov=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $dec=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>12,'starts_on'=>'2026-12-01','ends_on'=>'2026-12-31','status'=>'open']);
        $party=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 1']);
        [$out,$oj]=$this->invoice($c,$actor,$y,$nov,$party,true,11,[220=>10000,95=>10000]);
        [$in,$ij]=$this->invoice($c,$actor,$y,$nov,$party,false,12,[220=>10000],[220=>5000]);
        [$novCredit]=$this->invoice($c,$actor,$y,$nov,$party,true,13,[220=>3000],[],$out,'2026-11-20');
        DB::table('accounting_periods')->where('id',$nov)->update(['status'=>'closed']);
        [$outCredit,$ocj]=$this->invoice($c,$actor,$y,$dec,$party,true,14,[220=>7000],[],$out,'2026-12-02');
        [$inCredit,$icj,$inputCodes]=$this->invoice($c,$actor,$y,$dec,$party,false,15,[220=>4000],[220=>5000],$in,'2026-12-03');
        $s=app(SyntheticVatRegister::class);
        $r=$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31');
        $this->assertSame(-1540,$r['totals']['output']['recognizedVatCents']);
        $this->assertSame(-880,$r['totals']['input']['vatCents']);
        $this->assertSame(-440,$r['totals']['input']['recognizedVatCents']);
        $this->assertSame(-440,$r['totals']['input']['nonDeductibleCents']);
        $this->assertSame(-1100,$r['netVatCents']);
        $this->assertSame(1100,$r['excessDeductionCents']);
        $this->assertSame('credit_note',$r['registers']['output'][0]['documentKind']);
        $this->assertSame($out,$r['registers']['output'][0]['originalInvoiceId']);
        $this->assertSame($r,$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31'));
        $old=$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30');
        $this->assertSame(1390,$old['netVatCents']);
        $quarter=$s->previewPeriod($c,$actor,'2026-10-01','2026-12-31');
        $this->assertSame(290,$quarter['netVatCents']);
        // Wrong original partner, incorrect account, or missing deduction mapping cannot be accepted.
        $other=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 2']);
        DB::table('issued_invoices')->where('id',$outCredit)->update(['partner_id'=>$other]);
        DB::table('journal_entries')->where('journal_id',$ocj)->where('line_no',1)->update(['partner_id'=>$other]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31'));
        DB::table('issued_invoices')->where('id',$outCredit)->update(['partner_id'=>$party]);
        DB::table('journal_entries')->where('journal_id',$ocj)->where('line_no',1)->update(['partner_id'=>$party]);
        $origAccount=DB::table('journal_entries')->where('journal_id',$ocj)->where('line_no',2)->value('account_id');
        $wrong=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>'9900','name'=>'Synthetic account 9900','type'=>'synthetic_revenue']);
        DB::table('journal_entries')->where('journal_id',$ocj)->where('line_no',2)->update(['account_id'=>$wrong]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31'));
        DB::table('journal_entries')->where('journal_id',$ocj)->where('line_no',2)->update(['account_id'=>$origAccount]);
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$inCredit)->update(['net_amount'=>'40.00']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31'));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$inCredit)->update(['net_amount'=>'-40.00']);
        $this->assertSame($r,$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31'));
        $this->assertDatabaseCount('journals',5);
        // Even a credit omitted by explicit selection must count against the original's capacity.
        $this->invoice($c,$actor,$y,$dec,$party,true,16,[220=>100],[],$out,'2026-12-04');
        $this->denied(fn()=>$s->preview($c,$actor,'2026-12-01','2026-12-31',[$outCredit],[$inCredit]));
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-12-01','2026-12-31'));
        $this->assertDatabaseCount('journals',6);
    }

    public function test_mixed_rate_register_and_fail_closed_reconciliation(): void
    {
        $c=Company::create(['name'=>'Synthetic VAT A','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic VAT B','active'=>true])->id;
        $actor=$this->actor($c,'writer',['ledger.post','tax.read','tax.prepare']);
        $limited=$this->actor($c,'limited',['ledger.post','tax.read']);
        $outsider=$this->actor($other,'outsider',['ledger.post','tax.read','tax.prepare']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $p=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $party=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 1']);
        [$out,$oj,$codes]=$this->invoice($c,$actor,$y,$p,$party,true,1,[220=>10000,95=>10000,50=>10000]);
        [$in,$ij]=$this->invoice($c,$actor,$y,$p,$party,false,2,[220=>5000,95=>2000]);
        $s=app(SyntheticVatRegister::class);
        $args=[$c,$actor,'2026-11-01','2026-11-30',[$out],[$in]];
        $r=$s->preview(...$args);
        $this->assertSame(3650,$r['totals']['output']['vatCents']);
        $this->assertSame(1290,$r['totals']['input']['vatCents']);
        $this->assertSame(2360,$r['netVatCents']);
        $this->assertSame(2360,$r['payableCents']);
        $this->assertSame(0,$r['excessDeductionCents']);
        $this->assertSame(950,$r['totals']['output']['byRate'][95]['vatCents']);
        $this->assertSame(500,$r['totals']['output']['byRate'][50]['vatCents']);
        $this->assertFalse($r['submissionAllowed']);$this->assertFalse($r['completeReturn']);
        $this->assertSame($r,$s->preview(...$args));
        $this->assertSame(1290,$s->preview($c,$actor,'2026-11-01','2026-11-30',[],[$in])['excessDeductionCents']);
        $this->denied(fn()=>$s->preview($c,$limited,'2026-11-01','2026-11-30',[$out],[$in]));
        $this->denied(fn()=>$s->preview($other,$outsider,'2026-11-01','2026-11-30',[$out],[]));
        $this->denied(fn()=>$s->preview($c,$actor,'2026-10-01','2026-10-31',[$out],[]));
        $this->denied(fn()=>$s->preview($c,$actor,'2026-11-01','2026-11-29',[$out],[]));
        $this->denied(fn()=>$s->preview($c,$actor,'2026-11-01','2026-11-30',[$out,$out],[]));
        DB::table('issued_invoice_lines')->where('issued_invoice_id',$out)->where('line_no',1)->update(['tax_amount'=>'21.99']);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('issued_invoice_lines')->where('issued_invoice_id',$out)->where('line_no',1)->update(['tax_amount'=>'22.00']);
        DB::table('tax_codes')->where('id',$codes[220])->update(['active'=>false]);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('tax_codes')->where('id',$codes[220])->update(['active'=>true]);
        // Keep the journal balanced but move one cent from VAT to revenue.
        DB::table('journal_entries')->where('journal_id',$oj)->where('line_no',3)->update(['credit'=>'21.99']);
        DB::table('journal_entries')->where('journal_id',$oj)->where('line_no',2)->update(['credit'=>'300.01']);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('journal_entries')->where('journal_id',$oj)->where('line_no',3)->update(['credit'=>'22.00']);
        DB::table('journal_entries')->where('journal_id',$oj)->where('line_no',2)->update(['credit'=>'300.00']);
        DB::table('journals')->where('id',$ij)->update(['status'=>'reversed']);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('journals')->where('id',$ij)->update(['status'=>'posted']);
        $this->assertSame($r,$s->preview(...$args));
        DB::table('accounting_periods')->where('id',$p)->update(['status'=>'closed']);
        $this->assertSame($r,$s->preview(...$args));
        $this->assertDatabaseCount('journals',2);
        $this->assertDatabaseCount('audit_logs',2);
        // Full period discovery is independent of the caller's explicit selection.
        $scope=$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30');
        $this->assertSame(2360,$scope['netVatCents']);
        $this->assertSame(['output'=>1,'input'=>1],$scope['fixturePeriodScope']['invoiceCounts']);
        $this->assertSame([$oj,$ij],$scope['fixturePeriodScope']['journalIds']);
        $this->assertFalse($scope['completeReturn']);
        $quarter=$s->previewPeriod($c,$actor,'2026-10-01','2026-12-31');
        $this->assertSame('quarter',$quarter['periodType']);
        $this->assertSame(2360,$quarter['netVatCents']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2027-01-31'));

        DB::table('accounting_periods')->where('id',$p)->update(['status'=>'open']);
        [$part,$pj,$partCodes]=$this->invoice($c,$actor,$y,$p,$party,false,3,[220=>10000],[220=>5000]);
        [$none,$nj]=$this->invoice($c,$actor,$y,$p,$party,false,4,[220=>5000],[220=>0]);
        $scope=$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30');
        $this->assertSame(['output'=>1,'input'=>3],$scope['fixturePeriodScope']['invoiceCounts']);
        $this->assertSame(4590,$scope['totals']['input']['vatCents']);
        $this->assertSame(2390,$scope['totals']['input']['recognizedVatCents']);
        $this->assertSame(2200,$scope['totals']['input']['nonDeductibleCents']);
        $this->assertSame(1260,$scope['payableCents']);
        $this->assertSame(1100,$scope['registers']['input'][1]['recognizedVatCents']);
        $this->assertSame(0,$scope['registers']['input'][2]['recognizedVatCents']);
        $this->assertSame(1100,$scope['registers']['input'][2]['nonDeductibleCents']);
        // Wrong deduction code on a balanced journal must fail, even at the same rate.
        $fullCode=DB::table('tax_codes')->where('company_id',$c)->where('code','SYN-VAT-IN-FULL-220')->value('id');
        DB::table('journal_entries')->where('journal_id',$pj)->where('line_no',3)->update(['tax_code_id'=>$fullCode]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('journal_entries')->where('journal_id',$pj)->where('line_no',3)->update(['tax_code_id'=>$partCodes[220]]);
        // Unlinked VAT journal and inconsistent invoice dates block period discovery.
        DB::table('incoming_invoices')->where('id',$part)->update(['journal_id'=>null]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('incoming_invoices')->where('id',$part)->update(['journal_id'=>$pj]);
        DB::table('incoming_invoices')->where('id',$part)->update(['service_date'=>'2026-10-15']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('incoming_invoices')->where('id',$part)->update(['service_date'=>'2026-11-15']);
        $orphan=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$y,'accounting_period_id'=>$p,
            'number'=>'SYN-VAT-J-99','posting_date'=>'2026-11-15','description'=>'Synthetic isolated VAT journal',
            'status'=>'draft','created_by'=>$actor]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('journals')->where('id',$orphan)->delete();
        $this->assertSame($scope,$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        $this->assertDatabaseCount('journals',4);
        $this->assertDatabaseCount('audit_logs',4);
        config(['finai.synthetic_vat_register_enabled'=>false]);
        $this->denied(fn()=>$s->preview(...$args));
    }
}
