<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticVatRegister;
use App\Application\Accounting\SyntheticVatReturnControl;
use App\Application\Accounting\SyntheticKirKprMapping;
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

    private function reverseChargeFixture(int $company,int $actor,int $year,int $period,int $party,int $seq,
        string $kind,string $country,int $bps=5000): array
    {
        $ref='SYN-RC-'.$seq;$date='2026-11-02';$base=10000;$vat=2200;$eligible=intdiv($vat*$bps+5000,10000);
        DB::table('partners')->where('id',$party)->update(['country_code'=>$country]);
        $accounts=[];
        foreach (['synthetic_expense','synthetic_payable','synthetic_vat_input','synthetic_vat_output'] as $i=>$type) {
            $code=(string)(2000+$seq*10+$i);
            $accounts[]=DB::table('accounts')->insertGetId(['company_id'=>$company,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>$type,'requires_open_item'=>$i===1]);
        }
        $inputTag='SYN-RC-IN-220-'.$bps;
        $in=DB::table('tax_codes')->where('company_id',$company)->where('code',$inputTag)->value('id') ??
            DB::table('tax_codes')->insertGetId(['company_id'=>$company,'code'=>$inputTag,
                'name'=>'Synthetic RC input','direction'=>'input','rate'=>22]);
        $out=DB::table('tax_codes')->where('company_id',$company)->where('code','SYN-RC-OUT-220')->value('id') ??
            DB::table('tax_codes')->insertGetId(['company_id'=>$company,'code'=>'SYN-RC-OUT-220',
                'name'=>'Synthetic RC output','direction'=>'output','rate'=>22]);
        $j=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$period,
            'number'=>'SYN-VAT-J-'.$seq,'document_ref'=>$ref,'posting_date'=>$date,'description'=>'Synthetic isolated VAT journal',
            'status'=>'draft','created_by'=>$actor]);
        DB::table('journal_entries')->insert([
            ['journal_id'=>$j,'line_no'=>1,'account_id'=>$accounts[0],'partner_id'=>null,'tax_code_id'=>null,
                'debit'=>$this->money($base+$vat-$eligible),'credit'=>0],
            ['journal_id'=>$j,'line_no'=>2,'account_id'=>$accounts[1],'partner_id'=>$party,'tax_code_id'=>null,
                'debit'=>0,'credit'=>$this->money($base)],
            ['journal_id'=>$j,'line_no'=>3,'account_id'=>$accounts[3],'partner_id'=>null,'tax_code_id'=>$out,
                'debit'=>0,'credit'=>$this->money($vat)],
        ]);
        if ($eligible>0) DB::table('journal_entries')->insert(['journal_id'=>$j,'line_no'=>4,'account_id'=>$accounts[2],
            'tax_code_id'=>$in,'debit'=>$this->money($eligible),'credit'=>0]);
        app(PostJournal::class)->execute($j,$actor);
        $doc=DB::table('documents')->insertGetId(['company_id'=>$company,'uploaded_by'=>$actor,
            'original_name'=>'synthetic.pdf','mime_type'=>'application/pdf','size_bytes'=>1,'sha256'=>hash('sha256',$ref),
            'storage_disk'=>'synthetic_rc_qa','storage_path'=>'synthetic-only/'.$kind]);
        $id=DB::table('incoming_invoices')->insertGetId(['company_id'=>$company,'partner_id'=>$party,'journal_id'=>$j,
            'invoice_number'=>$ref,'document_id'=>$doc,'source_type'=>'synthetic_rc_qa','issue_date'=>'2026-10-28',
            'service_date'=>$date,'currency'=>'EUR','net_amount'=>100,'tax_amount'=>0,'gross_amount'=>100,'status'=>'posted']);
        DB::table('incoming_invoice_lines')->insert(['incoming_invoice_id'=>$id,'line_no'=>1,'description'=>'Synthetic RC line',
            'quantity'=>1,'unit_price'=>100,'net_amount'=>100,'tax_rate'=>0,'tax_amount'=>0,'gross_amount'=>100,'tax_code_id'=>$in]);
        return [$id,$j,$in,$out];
    }

    private function euSupplyFixture(int $company,int $actor,int $year,int $period,int $party,int $seq,
        string $kind,int $base,string $date): array
    {
        $ref='SYN-EU-'.$seq;$tag=$kind==='goods'?'SYN-EU-OUT-GOODS':'SYN-EU-OUT-SERVICES';
        $code=DB::table('tax_codes')->where('company_id',$company)->where('code',$tag)->value('id') ??
            DB::table('tax_codes')->insertGetId(['company_id'=>$company,'code'=>$tag,'name'=>'Synthetic EU '.$kind,
                'direction'=>'output','rate'=>0]);
        $accounts=[];
        foreach (['synthetic_receivable','synthetic_revenue'] as $i=>$type) {
            $number=(string)(3000+$seq*10+$i);
            $accounts[]=DB::table('accounts')->insertGetId(['company_id'=>$company,'code'=>$number,
                'name'=>'Synthetic account '.$number,'type'=>$type,'requires_open_item'=>$i===0]);
        }
        $j=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$period,
            'number'=>'SYN-VAT-J-'.$seq,'document_ref'=>$ref,'posting_date'=>$date,'description'=>'Synthetic isolated VAT journal',
            'status'=>'draft','created_by'=>$actor]);
        DB::table('journal_entries')->insert([
            ['journal_id'=>$j,'line_no'=>1,'account_id'=>$accounts[0],'partner_id'=>$party,'tax_code_id'=>null,
                'debit'=>$this->money($base),'credit'=>0],
            ['journal_id'=>$j,'line_no'=>2,'account_id'=>$accounts[1],'partner_id'=>null,'tax_code_id'=>$code,
                'debit'=>0,'credit'=>$this->money($base)],
        ]);
        app(PostJournal::class)->execute($j,$actor);
        $id=DB::table('issued_invoices')->insertGetId(['company_id'=>$company,'partner_id'=>$party,'journal_id'=>$j,
            'number'=>$ref,'external_ref'=>$kind==='goods'?'SYN-EU-GOODS':'SYN-EU-SERVICES','created_by'=>$actor,
            'issue_date'=>$date,'service_date'=>$date,'currency'=>'EUR','net_amount'=>$this->money($base),
            'tax_amount'=>0,'gross_amount'=>$this->money($base),'status'=>'issued']);
        DB::table('issued_invoice_lines')->insert(['issued_invoice_id'=>$id,'line_no'=>1,'description'=>'Synthetic EU line',
            'quantity'=>1,'unit_price'=>$this->money($base),'net_amount'=>$this->money($base),'tax_rate'=>0,
            'tax_amount'=>0,'gross_amount'=>$this->money($base),'tax_code_id'=>$code]);
        return [$id,$j,$code];
    }

    public function test_ledger_report_reconciles_source_bound_vat_register(): void
    {
        $c=Company::create(['name'=>'Synthetic VAT ledger integration','country_code'=>'SI','active'=>true])->id;
        $actor=$this->actor($c,'vat-ledger-writer',['ledger.post','ledger.read','tax.read','tax.prepare']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $p=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>1,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $domestic=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 1']);
        $eu=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 2']);
        [$out,$oj]=$this->invoice($c,$actor,$y,$p,$domestic,true,1,[220=>10000]);
        [$in,$ij]=$this->invoice($c,$actor,$y,$p,$domestic,false,2,[220=>5000],[220=>5000]);
        [$rc,$rj]=$this->reverseChargeFixture($c,$actor,$y,$p,$eu,3,'eu-goods','DE');
        $vat=app(SyntheticVatRegister::class)->previewPeriod($c,$actor,'2026-11-01','2026-11-30');
        config(['finai.synthetic_ledger_reports_enabled'=>true]);
        $r=app(\App\Application\Accounting\SyntheticLedgerReports::class)->preview($c,$actor,$y,'2026-11-01','2026-11-30');
        $this->assertSame(30500,$r['totals']['periodDebitCents']);
        $this->assertSame(30500,$r['totals']['periodCreditCents']);
        $this->assertSame(13850,$r['balanceSheetControl']['assetsCents']);
        $this->assertSame(20500,$r['balanceSheetControl']['liabilitiesCents']);
        $this->assertSame(-6650,$r['incomeControl']['periodProfitCents']);
        $output=0;$input=0;
        foreach ($r['trialBalance'] as $a) {
            if ($a['type']==='synthetic_vat_output') $output+=$a['periodCreditCents']-$a['periodDebitCents'];
            if ($a['type']==='synthetic_vat_input') $input+=$a['periodDebitCents']-$a['periodCreditCents'];
        }
        $this->assertSame(4400,$output);
        $this->assertSame(1650,$input);
        $this->assertSame(2750,$output-$input);
        $this->assertSame($vat['netVatCents'],$output-$input);
        $this->assertSame([$oj,$ij,$rj],$vat['fixturePeriodScope']['journalIds']);
        $ids=array_column($r['journalHistory'],'journalId');sort($ids,SORT_NUMERIC);
        $this->assertSame($vat['fixturePeriodScope']['journalIds'],$ids);
        $this->assertDatabaseCount('journals',3);
        $this->assertDatabaseCount('audit_logs',3);
    }

    public function test_eu_outbound_rpo_control_is_monthly_and_source_reconciled(): void
    {
        $c=Company::create(['name'=>'Synthetic VAT EU','active'=>true])->id;
        $actor=$this->actor($c,'eu-writer',['ledger.post','tax.read','tax.prepare']);
        $limited=$this->actor($c,'eu-limited',['ledger.post','tax.read']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $nov=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $dec=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>12,'starts_on'=>'2026-12-01','ends_on'=>'2026-12-31','status'=>'open']);
        $domestic=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 1']);
        $de=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 2',
            'country_code'=>'DE','vat_registered'=>true,'vat_id'=>'DE-SYN-2']);
        $gr=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 3',
            'country_code'=>'GR','vat_registered'=>true,'vat_id'=>'EL-SYN-3']);
        $supplier=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 4']);
        [$out]=$this->invoice($c,$actor,$y,$nov,$domestic,true,1,[220=>10000]);
        [$rc]=$this->reverseChargeFixture($c,$actor,$y,$nov,$supplier,2,'eu-goods','AT');
        [$goods,$gj,$gc]=$this->euSupplyFixture($c,$actor,$y,$nov,$de,3,'goods',10000,'2026-11-03');
        [$goods2]=$this->euSupplyFixture($c,$actor,$y,$nov,$de,4,'goods',5000,'2026-11-04');
        [$services,$sj,$sc]=$this->euSupplyFixture($c,$actor,$y,$nov,$de,5,'services',3000,'2026-11-05');
        [$greek]=$this->euSupplyFixture($c,$actor,$y,$dec,$gr,6,'services',20000,'2026-12-02');
        $s=app(SyntheticVatRegister::class);
        $r=$s->previewPeriod($c,$actor,'2026-10-01','2026-12-31');
        $this->assertSame(['output'=>5,'input'=>1],$r['fixturePeriodScope']['invoiceCounts']);
        $this->assertCount(6,$r['fixturePeriodScope']['journalIds']);
        $this->assertCount(1,$r['registers']['output']);
        $this->assertCount(1,$r['reverseCharge']['rows']);
        $this->assertCount(4,$r['euOutbound']['rows']);
        $this->assertSame(3300,$r['netVatCents']);
        $rpo=$r['euOutbound']['rpoControl'];
        $this->assertSame(['goodsCents'=>15000,'servicesCents'=>23000],$rpo['totals']);
        $this->assertSame(38000,$rpo['baseCents']);
        $control=app(SyntheticVatReturnControl::class);
        $args=[$c,$actor,'2026-10-01','2026-12-31'];
        $qa=$control->preview(...$args);
        $fields=$qa['fieldsCents'];
        $this->assertSame($r['snapshot'],$qa['registerSnapshot']);
        $this->assertSame(4400,$qa['totals']['outputVatCents']);
        $this->assertSame(1100,$qa['totals']['deductibleVatCents']);
        $this->assertSame(1100,$qa['totals']['nonDeductibleVatCents']);
        $this->assertSame(3300,$qa['totals']['payableCents']);
        $mapper=app(SyntheticKirKprMapping::class);
        $mapped=$mapper->preview(...$args);
        $this->assertSame($qa['snapshot'],$mapped['controlSnapshot']);
        $this->assertSame(10000,$mapped['totalsCents']['KIR']['P7']);
        $this->assertSame(38000,$mapped['totalsCents']['KIR']['P10']);
        $this->assertSame(2200,$mapped['totalsCents']['KIR']['P14']);
        $this->assertSame(2200,$mapped['totalsCents']['KIR']['P17']);
        $this->assertSame(10000,$mapped['totalsCents']['KPR']['P10']);
        $this->assertSame(1100,$mapped['totalsCents']['KPR']['P17']);
        $this->assertSame(1100,$mapped['totalsCents']['KPR']['P18']);
        $this->assertSame(3300,$mapped['netVatCents']);
        $this->assertCount(6,$mapped['rows']['KIR']);
        $this->assertCount(1,$mapped['rows']['KPR']);
        $this->assertSame('100.00',$mapped['rows']['KPR'][0]['amountsEUR']['P10']);
        $this->assertSame($rc,$mapped['rows']['KPR'][0]['invoiceId']);
        $this->assertSame($mapped,$mapper->preview(...$args));
        $this->assertFalse($mapped['officialSchemaValidated']);
        $this->assertFalse($mapped['submissionAllowed']);
        $payload=json_decode($mapper->exportQaJson(...[...$args,$mapped['snapshot']]),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame(['NOT_FOR_SUBMISSION'=>$mapped],$payload);
        $this->assertArrayNotHasKey('Glava',$payload);
        $this->denied(fn()=>$mapper->exportQaJson(...[...$args,str_repeat('0',64)]));
        $this->denied(fn()=>$mapper->preview($c,$limited,'2026-10-01','2026-12-31'));
        $this->assertSame(10000,$fields['domestic.output.base.220']);
        $this->assertSame(2200,$fields['domestic.output.vat.220']);
        $this->assertSame(10000,$fields['rc.eu_goods_acquisition.base.220']);
        $this->assertSame(2200,$fields['rc.eu_goods_acquisition.output.220']);
        $this->assertSame(1100,$fields['rc.eu_goods_acquisition.deductible.220']);
        $this->assertSame(15000,$fields['eu.outbound.goods.base']);
        $this->assertSame(23000,$fields['eu.outbound.services.base']);
        $this->assertFalse($qa['officialFormat']);$this->assertFalse($qa['submissionAllowed']);
        $this->assertSame($qa,$control->preview(...$args));
        $goodsTrace=array_values(array_filter($qa['trace'],fn($l)=>$l['field']==='eu.outbound.goods.base'));
        $this->assertSame([$goods,$goods2],array_column($goodsTrace,'invoiceId'));
        $this->assertSame([10000,5000],array_column($goodsTrace,'cents'));
        $this->assertSame($gj,$goodsTrace[0]['journalId']);
        $this->assertTrue($control->compare(...[...$args,$qa['snapshot'],$fields])['matched']);
        $draft=$fields;$draft['eu.outbound.goods.base']++;
        $diff=$control->compare(...[...$args,$qa['snapshot'],$draft]);
        $this->assertFalse($diff['matched']);
        $this->assertSame([['field'=>'eu.outbound.goods.base','draftCents'=>15001,'registerCents'=>15000,'differenceCents'=>1]],$diff['differences']);
        $bad=$fields;unset($bad['eu.outbound.goods.base']);
        $this->denied(fn()=>$control->compare(...[...$args,$qa['snapshot'],$bad]));
        $bad=$fields;$bad['eu.outbound.goods.base']='15000';
        $this->denied(fn()=>$control->compare(...[...$args,$qa['snapshot'],$bad]));
        $this->denied(fn()=>$control->compare(...[...$args,str_repeat('0',64),$fields]));
        $csv=$control->exportControlCsv(...[...$args,$qa['snapshot']]);
        $this->assertStringStartsWith("FINAI-QA-ONLY,field,cents,register_snapshot,control_snapshot\n",$csv);
        $this->assertStringContainsString('NOT_FOR_SUBMISSION,eu.outbound.goods.base,15000,',$csv);
        $this->assertSame(count($fields)+1,substr_count($csv,"\n"));
        $this->denied(fn()=>$control->exportControlCsv(...[...$args,str_repeat('0',64)]));
        $this->denied(fn()=>$control->preview($c,$limited,'2026-10-01','2026-12-31'));
        $this->assertCount(2,$rpo['months']);
        $this->assertSame('2026-11',$rpo['months'][0]['month']);
        $this->assertSame('DE-SYN-2',$rpo['months'][0]['partners'][0]['syntheticVatReference']);
        $this->assertSame([$goods,$goods2,$services],$rpo['months'][0]['partners'][0]['sourceInvoiceIds']);
        $this->assertSame(['goodsCents'=>15000,'servicesCents'=>3000],$rpo['months'][0]['totals']);
        $this->assertSame('2026-12',$rpo['months'][1]['month']);
        $this->assertSame('EL',$rpo['months'][1]['partners'][0]['country']);
        $this->assertSame(20000,$rpo['months'][1]['totals']['servicesCents']);
        $this->assertFalse($rpo['submissionAllowed']);$this->assertFalse($rpo['completeReturn']);
        $this->assertTrue($rpo['fixtureScopeReconciled']);
        $this->assertSame($r,$s->previewPeriod($c,$actor,'2026-10-01','2026-12-31'));
        $novOnly=$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30');
        $this->assertSame(18000,$novOnly['euOutbound']['rpoControl']['baseCents']);
        $explicit=$s->preview($c,$actor,'2026-11-01','2026-11-30',[$goods],[]);
        $this->assertSame(10000,$explicit['euOutbound']['rpoControl']['baseCents']);
        $this->assertFalse($explicit['euOutbound']['rpoControl']['fixtureScopeReconciled']);
        $this->denied(fn()=>$s->previewPeriod($c,$limited,'2026-11-01','2026-11-30'));
        DB::table('partners')->where('id',$de)->update(['vat_id'=>'DE123456789']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('partners')->where('id',$de)->update(['vat_id'=>'DE-SYN-2']);
        DB::table('journal_entries')->where('journal_id',$gj)->where('line_no',2)->update(['tax_code_id'=>$sc]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('journal_entries')->where('journal_id',$gj)->where('line_no',2)->update(['tax_code_id'=>$gc]);
        DB::table('issued_invoices')->where('id',$goods)->update(['tax_amount'=>22]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('issued_invoices')->where('id',$goods)->update(['tax_amount'=>0]);
        DB::table('issued_invoices')->where('id',$goods)->update(['external_ref'=>'SYN-EU-SERVICES']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('issued_invoices')->where('id',$goods)->update(['external_ref'=>'SYN-EU-GOODS']);
        DB::table('issued_invoices')->where('id',$goods)->update(['journal_id'=>null]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('issued_invoices')->where('id',$goods)->update(['journal_id'=>$gj]);
        $this->assertSame($r,$s->previewPeriod($c,$actor,'2026-10-01','2026-12-31'));
        $this->assertDatabaseCount('journals',6);
        $this->assertDatabaseCount('audit_logs',6);
    }

    public function test_reverse_charge_sources_are_reconciled_once_in_tax_period(): void
    {
        $c=Company::create(['name'=>'Synthetic VAT RC','active'=>true])->id;
        $actor=$this->actor($c,'rc-writer',['ledger.post','tax.read','tax.prepare']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $p=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>11,'starts_on'=>'2026-11-01','ends_on'=>'2026-11-30','status'=>'open']);
        $domestic=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 1']);
        $eu=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 2']);
        $eu2=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic VAT partner 3']);
        [$out,$oj]=$this->invoice($c,$actor,$y,$p,$domestic,true,1,[220=>10000]);
        [$in,$ij]=$this->invoice($c,$actor,$y,$p,$domestic,false,2,[220=>5000]);
        [$rc,$rj,$ic,$oc]=$this->reverseChargeFixture($c,$actor,$y,$p,$eu,3,'eu-goods','DE');
        [$service]=$this->reverseChargeFixture($c,$actor,$y,$p,$eu2,4,'eu-services','AT',10000);
        [$local]=$this->reverseChargeFixture($c,$actor,$y,$p,$domestic,5,'domestic','SI',0);
        $s=app(SyntheticVatRegister::class);
        $r=$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30');
        $this->assertSame(['output'=>1,'input'=>4],$r['fixturePeriodScope']['invoiceCounts']);
        $this->assertCount(5,$r['fixturePeriodScope']['journalIds']);
        $this->assertCount(1,$r['registers']['input']);
        $this->assertCount(3,$r['reverseCharge']['rows']);
        $this->assertSame(30000,$r['reverseCharge']['totals']['baseCents']);
        $this->assertSame(6600,$r['reverseCharge']['totals']['outputVatCents']);
        $this->assertSame(3300,$r['reverseCharge']['totals']['deductibleVatCents']);
        $this->assertSame(3300,$r['reverseCharge']['totals']['nonDeductibleVatCents']);
        $this->assertSame(8800,$r['combinedVat']['outputVatCents']);
        $this->assertSame(4400,$r['combinedVat']['deductibleVatCents']);
        $this->assertSame(4400,$r['netVatCents']);
        $this->assertSame(1100,$r['reverseCharge']['byKindAndCountry']['eu_goods_acquisition:DE']['deductibleVatCents']);
        $this->assertSame(10000,$r['reverseCharge']['rows'][0]['projection']['supplierPayableCents']);
        $this->assertFalse($r['submissionAllowed']);
        $this->assertSame($r,$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        $this->assertSame(0,$s->previewPeriod($c,$actor,'2026-10-01','2026-10-31')['netVatCents']);
        $this->assertSame(4400,$s->previewPeriod($c,$actor,'2026-10-01','2026-12-31')['netVatCents']);
        // Wrong tax code and balanced but incorrect output tax must both block.
        DB::table('journal_entries')->where('journal_id',$rj)->where('line_no',4)->update(['tax_code_id'=>$oc]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('journal_entries')->where('journal_id',$rj)->where('line_no',4)->update(['tax_code_id'=>$ic]);
        DB::table('journal_entries')->where('journal_id',$rj)->where('line_no',3)->update(['credit'=>'21.99']);
        DB::table('journal_entries')->where('journal_id',$rj)->where('line_no',1)->update(['debit'=>'110.99']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('journal_entries')->where('journal_id',$rj)->where('line_no',3)->update(['credit'=>'22.00']);
        DB::table('journal_entries')->where('journal_id',$rj)->where('line_no',1)->update(['debit'=>'111.00']);
        DB::table('incoming_invoices')->where('id',$rc)->update(['tax_amount'=>22]);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('incoming_invoices')->where('id',$rc)->update(['tax_amount'=>0]);
        DB::table('partners')->where('id',$eu)->update(['country_code'=>'US']);
        $this->denied(fn()=>$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        DB::table('partners')->where('id',$eu)->update(['country_code'=>'DE']);
        $this->assertSame($r,$s->previewPeriod($c,$actor,'2026-11-01','2026-11-30'));
        $this->assertDatabaseCount('journals',5);
        $this->assertDatabaseCount('audit_logs',5);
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
        $control=app(SyntheticVatReturnControl::class)->preview($c,$actor,'2026-12-01','2026-12-31');
        $this->assertSame(-1540,$control['fieldsCents']['domestic.output.vat.220']);
        $this->assertSame(-440,$control['fieldsCents']['domestic.input.deductible.220']);
        $this->assertSame(-440,$control['fieldsCents']['domestic.input.nonDeductible.220']);
        $this->assertSame(1100,$control['totals']['excessDeductionCents']);
        $mapping=app(SyntheticKirKprMapping::class)->preview($c,$actor,'2026-12-01','2026-12-31');
        $this->assertSame(-1540,$mapping['totalsCents']['KIR']['P14']);
        $this->assertSame(-440,$mapping['totalsCents']['KPR']['P18']);
        $this->assertSame(-440,$mapping['totalsCents']['KPR']['P17']);
        $this->assertSame('-15.40',$mapping['rows']['KIR'][0]['amountsEUR']['P14']);
        $this->assertSame(-1100,$mapping['netVatCents']);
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
