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

    private function invoice(int $company,int $actor,int $year,int $period,int $party,bool $out,int $seq,array $amounts): array
    {
        $dir=$out?'output':'input';$prefix=$out?'SYN-VAT-OUT-':'SYN-VAT-IN-';
        $ref=$prefix.$seq;$date='2026-11-15';
        $accounts=[];
        foreach ($out?['synthetic_receivable','synthetic_revenue','synthetic_vat_output']:
            ['synthetic_payable','synthetic_expense','synthetic_vat_input'] as $i=>$type) {
            $code=(string)(1000+$seq*10+$i);
            $accounts[]=DB::table('accounts')->insertGetId(['company_id'=>$company,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>$type,'requires_open_item'=>$i===0]);
        }
        $j=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$period,
            'number'=>'SYN-VAT-J-'.$seq,'document_ref'=>$ref,'posting_date'=>$date,'description'=>'Synthetic isolated VAT journal',
            'status'=>'draft','created_by'=>$actor]);
        $base=0;$vat=0;$lines=[];$taxIds=[];$idx=0;
        foreach ($amounts as $rate=>$n) {
            $t=intdiv($n*$rate+500,1000);$base+=$n;$vat+=$t;
            $code=DB::table('tax_codes')->insertGetId(['company_id'=>$company,'code'=>($out?'SYN-VAT-OUT-':'SYN-VAT-IN-FULL-').$rate,
                'name'=>'Synthetic VAT '.$rate,'rate'=>$rate/10,'direction'=>$dir]);
            $lines[]=['line_no'=>++$idx,'description'=>'Synthetic VAT line','quantity'=>1,'unit_price'=>$this->money($n),
                'net_amount'=>$this->money($n),'tax_rate'=>$rate/10,'tax_amount'=>$this->money($t),
                'gross_amount'=>$this->money($n+$t),'tax_code_id'=>$code];
            $taxIds[$rate]=$code;
            if ($t>0) DB::table('journal_entries')->insert(['journal_id'=>$j,'line_no'=>$idx+2,'account_id'=>$accounts[2],
                'tax_code_id'=>$code,'debit'=>$out?0:$this->money($t),'credit'=>$out?$this->money($t):0]);
        }
        DB::table('journal_entries')->insert([
            ['journal_id'=>$j,'line_no'=>1,'account_id'=>$accounts[0],'partner_id'=>$party,
                'debit'=>$out?$this->money($base+$vat):0,'credit'=>$out?0:$this->money($base+$vat)],
            ['journal_id'=>$j,'line_no'=>2,'account_id'=>$accounts[1],'partner_id'=>null,
                'debit'=>$out?0:$this->money($base),'credit'=>$out?$this->money($base):0],
        ]);
        app(PostJournal::class)->execute($j,$actor);
        $data=['company_id'=>$company,'partner_id'=>$party,'journal_id'=>$j,'issue_date'=>$date,'service_date'=>$date,
            'currency'=>'EUR','net_amount'=>$this->money($base),'tax_amount'=>$this->money($vat),
            'gross_amount'=>$this->money($base+$vat),'status'=>$out?'issued':'posted'];
        if ($out) {
            $id=DB::table('issued_invoices')->insertGetId($data+['number'=>$ref,'created_by'=>$actor]);
        } else {
            $doc=DB::table('documents')->insertGetId(['company_id'=>$company,'uploaded_by'=>$actor,
                'original_name'=>'synthetic.pdf','mime_type'=>'application/pdf','size_bytes'=>1,'sha256'=>str_repeat('a',64),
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
        config(['finai.synthetic_vat_register_enabled'=>false]);
        $this->denied(fn()=>$s->preview(...$args));
    }
}
