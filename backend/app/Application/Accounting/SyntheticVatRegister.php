<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\BalanceCalculator;
use App\Domain\Accounting\SyntheticReverseChargeProjection;
use Illuminate\Support\Facades\DB;

/** Explicit fixture scope only; never a statutory return or submission. */
final class SyntheticVatRegister
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid or unsupported synthetic VAT evidence.');
    }

    private function money(mixed $v): int
    {
        $s=(string)$v;
        $this->require((bool)preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',$s));
        return BalanceCalculator::toCents($s);
    }

    /** Credit notes carry negative document amounts; journal amounts remain positive. */
    private function documentMoney(mixed $v,bool $credit): int
    {
        if (!$credit) return $this->money($v);
        $s=(string)$v;
        if ($s==='0' || (bool)preg_match('/^0(?:\.0{1,2})?$/D',$s)) return 0;
        $this->require(str_starts_with($s,'-'));
        return $this->money(substr($s,1));
    }

    private function rate(mixed $v): int
    {
        $s=(string)$v;
        $this->require((bool)preg_match('/^(?:22(?:\.0{1,4})?|9\.5(?:0{0,3})|5(?:\.0{1,4})?)$/D',$s));
        $rate=match(rtrim(rtrim(str_contains($s,'.')?$s:$s.'.0','0'),'.')) {'22'=>220,'9.5'=>95,'5'=>50,default=>0};
        $this->require($rate>0);
        return $rate;
    }

    private function date(mixed $v): string
    {
        $this->require(is_string($v) && (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$v) &&
            checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4)));
        return $v;
    }

    private function code(int $company,int $id,string $direction,int $rate): array
    {
        $c=DB::table('tax_codes')->where('company_id',$company)->where('id',$id)->where('active',true)->first();
        $this->require($c!==null && $c->direction===$direction && $this->rate($c->rate)===$rate);
        $bps=10000;
        if ($direction==='output') {
            $this->require($c->code==='SYN-VAT-OUT-'.$rate);
        } elseif ($c->code==='SYN-VAT-IN-FULL-'.$rate) {
            // Existing explicit full-deduction fixture.
        } elseif ($c->code==='SYN-VAT-IN-NONE-'.$rate) {
            $bps=0;
        } else {
            $this->require((bool)preg_match('/^SYN-VAT-IN-PART-'. $rate .'-([1-9][0-9]{0,3})$/D',$c->code,$m));
            $bps=(int)$m[1];
            $this->require($bps<10000);
        }
        // This is a declared fixture policy, never a legal eligibility determination.
        return ['id'=>$id,'code'=>$c->code,'ratePermille'=>$rate,'deductionBps'=>$bps];
    }

    private function invoice(int $company,string $direction,int $id,string $start,string $end,array &$seen): array
    {
        $out=$direction==='output';$table=$out?'issued_invoices':'incoming_invoices';
        $row=DB::table($table)->where('id',$id)->where('company_id',$company)->first();
        $this->require($row!==null && $row->currency==='EUR' && $row->status===($out?'issued':'posted') &&
            $row->journal_id!==null && $row->partner_id!==null);
        $number=$out?$row->number:$row->invoice_number;
        $prefix=$out?'SYN-VAT-OUT-':'SYN-VAT-IN-';
        $this->require(is_string($number));
        $credit=(bool)preg_match('/^'.$prefix.'CN-([1-9][0-9]{0,11})-([1-9][0-9]{0,11})$/D',$number,$match);
        $this->require($credit || (bool)preg_match('/^'.$prefix.'[0-9]{1,12}$/D',$number));
        $originalId=$credit?(int)$match[1]:null;
        $debitGross=$out!==$credit;
        if (!$out) {
            $this->require($row->source_type==='synthetic_vat_qa');
            $doc=DB::table('documents')->where('id',$row->document_id)->where('company_id',$company)->first();
            $this->require($doc!==null && $doc->storage_disk==='synthetic_vat_qa');
        }
        $party=DB::table('partners')->where('id',$row->partner_id)->where('company_id',$company)->first();
        $this->require($party!==null && (bool)preg_match('/^Synthetic VAT partner [0-9]{1,12}$/D',$party->name) &&
            $party->country_code==='SI' && $party->status==='active' && $party->currency==='EUR' &&
            $party->tax_number===null && $party->vat_id===null && $party->registration_number===null);
        $date=$this->date($row->issue_date);
        $this->require($this->date($row->service_date)===$date && $date>=$start && $date<=$end);
        $journal=DB::table('journals')->where('company_id',$company)->where('id',$row->journal_id)->first();
        $this->require($journal!==null && $journal->status==='posted' && $journal->posted_by!==null && $journal->posted_at!==null &&
            $journal->reversal_of_id===null && $journal->posting_date===$date &&
            $journal->description==='Synthetic isolated VAT journal' && $journal->document_ref===$number &&
            (bool)preg_match('/^SYN-VAT-J-[0-9]{1,12}$/D',$journal->number) &&
            !DB::table('journals')->where('reversal_of_id',$journal->id)->exists() &&
            !isset($seen['journal:'.$journal->id]));
        // Historical posted sources may belong to a closed period, but never a foreign or inconsistent one.
        $year=DB::table('fiscal_years')->where('id',$journal->fiscal_year_id)->where('company_id',$company)->first();
        $period=DB::table('accounting_periods')->where('id',$journal->accounting_period_id)
            ->where('fiscal_year_id',$journal->fiscal_year_id)->first();
        $this->require($year!==null && $period!==null && $period->starts_on>=$year->starts_on &&
            $period->ends_on<=$year->ends_on && $date>=$period->starts_on && $date<=$period->ends_on);
        $key=$direction.':'.$party->id.':'.$number;
        $this->require(!isset($seen[$key]));
        $seen[$key]=true;$seen['journal:'.$journal->id]=true;
        $lines=DB::table($out?'issued_invoice_lines':'incoming_invoice_lines')
            ->where($out?'issued_invoice_id':'incoming_invoice_id',$id)->orderBy('line_no')->limit(101)->get();
        $this->require($lines->count()>0 && $lines->count()<=100);
        $base=0;$vat=0;$deductible=0;$buckets=[];$sourceLines=[];$expectedTax=[];
        foreach ($lines as $l) {
            $n=$this->documentMoney($l->net_amount,$credit);$t=$this->documentMoney($l->tax_amount,$credit);$g=$this->documentMoney($l->gross_amount,$credit);
            $rate=$this->rate($l->tax_rate);
            $this->require($n>0 && $g===$n+$t && $t===intdiv($n*$rate+500,1000) && $l->tax_code_id!==null);
            $code=$this->code($company,(int)$l->tax_code_id,$direction,$rate);
            $eligible=$out?$t:intdiv($t*$code['deductionBps']+5000,10000);
            $buckets[$rate]??=['baseCents'=>0,'vatCents'=>0,'recognizedVatCents'=>0,'nonDeductibleCents'=>0];
            $buckets[$rate]['baseCents']+=$n;$buckets[$rate]['vatCents']+=$t;
            $buckets[$rate]['recognizedVatCents']+=$eligible;$buckets[$rate]['nonDeductibleCents']+=$t-$eligible;
            $expectedTax[$code['id']]=($expectedTax[$code['id']]??0)+$eligible;
            $base+=$n;$vat+=$t;$deductible+=$eligible;
            $sourceLines[]=['lineNo'=>(int)$l->line_no,'baseCents'=>$n,'vatCents'=>$t,'grossCents'=>$g,'taxCode'=>$code,
                'recognizedVatCents'=>$eligible,'nonDeductibleCents'=>$t-$eligible];
        }
        $gross=$base+$vat;
        $this->require($base===$this->documentMoney($row->net_amount,$credit) && $vat===$this->documentMoney($row->tax_amount,$credit) &&
            $gross===$this->documentMoney($row->gross_amount,$credit));
        // Bound and validate the money inputs before the generic balance calculator.
        $raw=DB::table('journal_entries')->where('journal_id',$journal->id)->limit(203)->get(['debit','credit']);
        $this->require($raw->count()>=2 && $raw->count()<=202);
        foreach ($raw as $l) {$this->money($l->debit);$this->money($l->credit);}
        $ledger=LedgerPostingGuard::journalEntries($company,(int)$journal->id);
        $this->require(count($ledger)===$raw->count());
        $netLedger=0;$grossLedger=0;$taxLedger=[];$journalLines=[];
        foreach ($ledger as $l) {
            $account=DB::table('accounts')->where('company_id',$company)->where('id',$l->account_id)->first();
            $this->require($account!==null && (bool)preg_match('/^[0-9]{3,8}$/D',$account->code) &&
                $account->name==='Synthetic account '.$account->code);
            $d=$this->money($l->debit);$c=$this->money($l->credit);
            $type=$account->type;$taxCode=null;
            if ($type===($out?'synthetic_receivable':'synthetic_payable')) {
                $this->require(($debitGross?$c:$d)===0 && $l->tax_code_id===null && (int)$l->partner_id===(int)$party->id);
                $grossLedger+=$d+$c;
            } elseif ($type===($out?'synthetic_revenue':'synthetic_expense')) {
                $this->require(($debitGross?$d:$c)===0 && $l->tax_code_id===null);
                $netLedger+=$d+$c;
            } elseif ($type===($out?'synthetic_vat_output':'synthetic_vat_input')) {
                $this->require(($debitGross?$d:$c)===0 && $l->tax_code_id!==null);
                $tc=DB::table('tax_codes')->where('company_id',$company)->where('id',$l->tax_code_id)->first();
                $this->require($tc!==null);
                $rate=$this->rate($tc->rate);$taxCode=$this->code($company,(int)$tc->id,$direction,$rate);
                $taxLedger[$taxCode['id']]=($taxLedger[$taxCode['id']]??0)+$d+$c;
            } else $this->require(false);
            $journalLines[]=['lineNo'=>(int)$l->line_no,'accountId'=>(int)$account->id,'accountCode'=>$account->code,
                'role'=>$type,'debitCents'=>$d,'creditCents'=>$c,'taxCode'=>$taxCode];
        }
        $this->require($grossLedger===$gross && $netLedger===$base+($out?0:$vat-$deductible));
        foreach ($expectedTax as $codeId=>$sum) $this->require(($taxLedger[$codeId]??0)===$sum);
        foreach ($taxLedger as $codeId=>$sum) $this->require(isset($expectedTax[$codeId]) && $expectedTax[$codeId]===$sum);
        ksort($buckets);
        if ($credit) {
            foreach ($buckets as &$bucket) foreach ($bucket as &$amount) $amount=-$amount;
            unset($bucket,$amount);
            foreach ($sourceLines as &$line) foreach (['baseCents','vatCents','grossCents','recognizedVatCents','nonDeductibleCents'] as $field)
                $line[$field]=-$line[$field];
            unset($line);
            $base=-$base;$vat=-$vat;$gross=-$gross;$deductible=-$deductible;
        }
        return ['invoiceId'=>$id,'direction'=>$direction,'number'=>$number,'date'=>$date,'partnerId'=>(int)$party->id,
            'documentKind'=>$credit?'credit_note':'invoice','originalInvoiceId'=>$originalId,
            'journalId'=>(int)$journal->id,'journalNumber'=>$journal->number,'fiscalYearId'=>(int)$year->id,
            'accountingPeriodId'=>(int)$period->id,'baseCents'=>$base,'vatCents'=>$vat,
            'grossCents'=>$gross,'recognizedVatCents'=>$deductible,'nonDeductibleCents'=>$vat-$deductible,
            'byRate'=>$buckets,'sourceLines'=>$sourceLines,'journalLines'=>$journalLines];
    }

    /** Declared EU outbound fixture: no legal exemption or VAT-ID validation is inferred. */
    private function euSupply(int $company,int $id,string $start,string $end,array &$seen): array
    {
        $row=DB::table('issued_invoices')->where('company_id',$company)->where('id',$id)->first();
        $this->require($row!==null && $row->status==='issued' && $row->currency==='EUR' &&
            $row->journal_id!==null && $row->partner_id!==null &&
            (bool)preg_match('/^SYN-EU-([1-9][0-9]{0,11})$/D',(string)$row->number));
        $kind=match($row->external_ref) {
            'SYN-EU-GOODS'=>'goods',
            'SYN-EU-SERVICES'=>'services',
            default=>null,
        };
        $this->require($kind!==null);
        $party=DB::table('partners')->where('company_id',$company)->where('id',$row->partner_id)->first();
        $this->require($party!==null && $party->status==='active' && $party->currency==='EUR' && $party->vat_registered &&
            $party->tax_number===null && $party->registration_number===null &&
            (bool)preg_match('/^Synthetic VAT partner ([1-9][0-9]{0,11})$/D',$party->name,$m));
        $country=$party->country_code;
        $this->require(in_array($country,['AT','BE','BG','CY','CZ','DE','DK','EE','ES','FI','FR','GR','HR','HU',
            'IE','IT','LT','LU','LV','MT','NL','PL','PT','RO','SE','SK'],true));
        $vatCountry=$country==='GR'?'EL':$country;
        // Deliberately not a valid VAT number; never query VIES with it.
        $token=$vatCountry.'-SYN-'.$m[1];
        $this->require($party->vat_id===$token &&
            DB::table('partners')->where('company_id',$company)->where('vat_id',$token)->count()===1);
        $date=$this->date($row->issue_date);
        $this->require($this->date($row->service_date)===$date && $date>=$start && $date<=$end);
        $j=DB::table('journals')->where('company_id',$company)->where('id',$row->journal_id)->first();
        $this->require($j!==null && $j->status==='posted' && $j->posted_by!==null && $j->posted_at!==null &&
            $j->posting_date===$date && $j->reversal_of_id===null &&
            !DB::table('journals')->where('reversal_of_id',$j->id)->exists() &&
            $j->description==='Synthetic isolated VAT journal' && $j->document_ref===$row->number &&
            (bool)preg_match('/^SYN-VAT-J-[0-9]{1,12}$/D',$j->number) && !isset($seen['journal:'.$j->id]));
        $year=DB::table('fiscal_years')->where('company_id',$company)->where('id',$j->fiscal_year_id)->first();
        $period=DB::table('accounting_periods')->where('fiscal_year_id',$j->fiscal_year_id)->where('id',$j->accounting_period_id)->first();
        $this->require($year!==null && $period!==null && $period->starts_on>=$year->starts_on &&
            $period->ends_on<=$year->ends_on && $date>=$period->starts_on && $date<=$period->ends_on);
        $key='eu:'.$row->number;
        $this->require(!isset($seen[$key]));$seen[$key]=true;$seen['journal:'.$j->id]=true;
        $code=DB::table('tax_codes')->where('company_id',$company)->where('active',true)
            ->where('code',$kind==='goods'?'SYN-EU-OUT-GOODS':'SYN-EU-OUT-SERVICES')->first();
        $this->require($code!==null && $code->direction==='output' && $this->money($code->rate)===0);
        $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$id)->orderBy('line_no')->limit(101)->get();
        $this->require($lines->count()>0 && $lines->count()<=100);
        $base=0;$sourceLines=[];$lineNos=[];
        foreach ($lines as $l) {
            $n=$this->money($l->net_amount);$no=(int)$l->line_no;
            $this->require($n>0 && $no>0 && !isset($lineNos[$no]) &&
                $this->money($l->tax_amount)===0 && (float)$l->tax_rate===0.0 &&
                $this->money($l->gross_amount)===$n && (int)$l->tax_code_id===(int)$code->id);
            $lineNos[$no]=true;$base+=$n;$sourceLines[]=['lineNo'=>$no,'baseCents'=>$n,'taxCodeId'=>(int)$code->id];
        }
        $this->require($base===$this->money($row->net_amount) && $base===$this->money($row->gross_amount) &&
            $this->money($row->tax_amount)===0);
        $raw=DB::table('journal_entries')->where('journal_id',$j->id)->limit(203)->get(['debit','credit']);
        $this->require($raw->count()>=2 && $raw->count()<=202);
        foreach ($raw as $l) {$this->money($l->debit);$this->money($l->credit);}
        $ledger=LedgerPostingGuard::journalEntries($company,(int)$j->id);
        $this->require(count($ledger)===$raw->count());
        $receivable=0;$revenue=0;$journalLines=[];
        foreach ($ledger as $l) {
            $a=DB::table('accounts')->where('company_id',$company)->where('id',$l->account_id)->first();
            $this->require($a!==null && (bool)preg_match('/^[0-9]{3,8}$/D',$a->code) && $a->name==='Synthetic account '.$a->code);
            $d=$this->money($l->debit);$c=$this->money($l->credit);
            if ($a->type==='synthetic_receivable') {
                $this->require($c===0 && $l->tax_code_id===null && (int)$l->partner_id===(int)$party->id);$receivable+=$d;
            } elseif ($a->type==='synthetic_revenue') {
                $this->require($d===0 && (int)$l->tax_code_id===(int)$code->id &&
                    ($l->partner_id===null || (int)$l->partner_id===(int)$party->id));$revenue+=$c;
            } else $this->require(false);
            $journalLines[]=['lineNo'=>(int)$l->line_no,'accountId'=>(int)$a->id,'role'=>$a->type,
                'debitCents'=>$d,'creditCents'=>$c,'taxCodeId'=>$l->tax_code_id===null?null:(int)$l->tax_code_id];
        }
        $this->require($receivable===$base && $revenue===$base);
        return ['invoiceId'=>$id,'number'=>$row->number,'partnerId'=>(int)$party->id,'country'=>$country,'vatCountry'=>$vatCountry,
            'syntheticVatReference'=>$token,'kind'=>$kind,'date'=>$date,'baseCents'=>$base,'vatCents'=>0,
            'journalId'=>(int)$j->id,'journalNumber'=>$j->number,'fiscalYearId'=>(int)$year->id,
            'accountingPeriodId'=>(int)$period->id,'taxCodeId'=>(int)$code->id,'taxCode'=>$code->code,
            'sourceLines'=>$sourceLines,'journalLines'=>$journalLines];
    }

    /** RP-O control is always split by calendar month, even within a quarterly VAT preview. */
    private function rpoControl(array $supplies,bool $discover): array
    {
        $months=[];$totals=['goodsCents'=>0,'servicesCents'=>0];
        foreach ($supplies as $r) {
            $month=substr($r['date'],0,7);$token=$r['syntheticVatReference'];
            $months[$month]??=[];
            $months[$month][$token]??=['partnerId'=>$r['partnerId'],'country'=>$r['vatCountry'],
                'syntheticVatReference'=>$token,'goodsCents'=>0,'servicesCents'=>0,'sourceInvoiceIds'=>[]];
            $g=&$months[$month][$token];
            $this->require($g['partnerId']===$r['partnerId']);
            $field=$r['kind']==='goods'?'goodsCents':'servicesCents';
            $g[$field]+=$r['baseCents'];$totals[$field]+=$r['baseCents'];$g['sourceInvoiceIds'][]=$r['invoiceId'];
            unset($g);
        }
        ksort($months);$reports=[];
        foreach ($months as $month=>$groups) {
            ksort($groups);$subtotal=['goodsCents'=>0,'servicesCents'=>0];
            foreach ($groups as $g) foreach ($subtotal as $field=>$unused) $subtotal[$field]+=$g[$field];
            $reports[]=['month'=>$month,'partners'=>array_values($groups),'totals'=>$subtotal];
        }
        return ['months'=>$reports,'totals'=>$totals,'baseCents'=>array_sum($totals),
            'fixtureScopeReconciled'=>$discover,'completeReturn'=>false,'syntheticOnly'=>true,'submissionAllowed'=>false];
    }

    /** Separate canonical reverse-charge input and output tax roles, never infer eligibility. */
    private function reverseChargeCode(int $company,int $id,string $direction): array
    {
        $c=DB::table('tax_codes')->where('company_id',$company)->where('id',$id)->where('active',true)->first();
        $this->require($c!==null && $c->direction===$direction);
        $rate=$this->rate($c->rate);
        $bps=10000;
        if ($direction==='output') {
            $this->require($c->code==='SYN-RC-OUT-'.$rate);
        } else {
            $this->require((bool)preg_match('/^SYN-RC-IN-'.$rate.'-(0|[1-9][0-9]{0,4})$/D',$c->code,$m));
            $bps=(int)$m[1];$this->require($bps<=10000);
        }
        return ['id'=>$id,'code'=>$c->code,'ratePermille'=>$rate,'deductionBps'=>$bps];
    }

    private function reverseChargeInvoice(int $company,int $id,string $start,string $end,array &$seen): array
    {
        $row=DB::table('incoming_invoices')->where('company_id',$company)->where('id',$id)->first();
        $this->require($row!==null && $row->status==='posted' && $row->currency==='EUR' &&
            $row->source_type==='synthetic_rc_qa' && $row->journal_id!==null && $row->partner_id!==null &&
            (bool)preg_match('/^SYN-RC-[1-9][0-9]{0,11}$/D',(string)$row->invoice_number));
        $doc=DB::table('documents')->where('company_id',$company)->where('id',$row->document_id)->first();
        $this->require($doc!==null && $doc->storage_disk==='synthetic_rc_qa');
        $kind=match($doc->storage_path) {
            'synthetic-only/eu-goods'=>'eu_goods_acquisition',
            'synthetic-only/eu-services'=>'eu_services_received',
            'synthetic-only/domestic'=>'domestic_reverse_charge',
            default=>null,
        };
        $this->require($kind!==null);
        $party=DB::table('partners')->where('company_id',$company)->where('id',$row->partner_id)->first();
        $this->require($party!==null && (bool)preg_match('/^Synthetic VAT partner ([1-9][0-9]{0,11})$/D',$party->name,$m) &&
            $party->status==='active' && $party->currency==='EUR' && $party->tax_number===null &&
            $party->vat_id===null && $party->registration_number===null);
        $invoiceDate=$this->date($row->issue_date);$taxDate=$this->date($row->service_date);
        $this->require($taxDate>=$start && $taxDate<=$end);
        $journal=DB::table('journals')->where('company_id',$company)->where('id',$row->journal_id)->first();
        $this->require($journal!==null && $journal->status==='posted' && $journal->posted_by!==null && $journal->posted_at!==null &&
            $journal->posting_date===$taxDate && $journal->reversal_of_id===null &&
            !DB::table('journals')->where('reversal_of_id',$journal->id)->exists() &&
            $journal->description==='Synthetic isolated VAT journal' && $journal->document_ref===$row->invoice_number &&
            (bool)preg_match('/^SYN-VAT-J-[0-9]{1,12}$/D',$journal->number) && !isset($seen['journal:'.$journal->id]));
        $year=DB::table('fiscal_years')->where('company_id',$company)->where('id',$journal->fiscal_year_id)->first();
        $period=DB::table('accounting_periods')->where('fiscal_year_id',$journal->fiscal_year_id)->where('id',$journal->accounting_period_id)->first();
        $this->require($year!==null && $period!==null && $period->starts_on>=$year->starts_on &&
            $period->ends_on<=$year->ends_on && $taxDate>=$period->starts_on && $taxDate<=$period->ends_on);
        $key='rc:'.$row->invoice_number;
        $this->require(!isset($seen[$key]));$seen[$key]=true;$seen['journal:'.$journal->id]=true;
        $lines=DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$id)->orderBy('line_no')->limit(101)->get();
        $this->require($lines->count()>0 && $lines->count()<=100);
        $source=[];$codes=[];
        foreach ($lines as $l) {
            $n=$this->money($l->net_amount);
            // Supplier document has no charged VAT; its tax_code_id declares our fixture self-assessment.
            $this->require($n>0 && $this->money($l->tax_amount)===0 && $this->money($l->gross_amount)===$n &&
                $l->tax_code_id!==null && (float)$l->tax_rate===0.0);
            $code=$this->reverseChargeCode($company,(int)$l->tax_code_id,'input');
            $no=(int)$l->line_no;$codes[$no]=$code;
            $source[]=['lineNo'=>$no,'baseCents'=>$n,'ratePermille'=>$code['ratePermille'],'deductionBps'=>$code['deductionBps']];
        }
        $projection=SyntheticReverseChargeProjection::project(['reference'=>$row->invoice_number,
            'supplierReference'=>'SYN-PART-'.$m[1],'supplierCountry'=>$party->country_code,'kind'=>$kind,
            'invoiceDate'=>$invoiceDate,'taxDate'=>$taxDate,'currency'=>'EUR','lines'=>$source]);
        $base=$projection['baseCents'];
        $this->require($base===$this->money($row->net_amount) && $this->money($row->tax_amount)===0 &&
            $base===$this->money($row->gross_amount));
        $expectedIn=[];$expectedOut=[];
        foreach ($projection['lines'] as $line) {
            $code=$codes[$line['lineNo']];$cid=$code['id'];$rate=$code['ratePermille'];
            $expectedIn[$cid]=($expectedIn[$cid]??0)+$line['deductibleVatCents'];
            $expectedOut[$rate]=($expectedOut[$rate]??0)+$line['outputVatCents'];
        }
        $raw=DB::table('journal_entries')->where('journal_id',$journal->id)->limit(203)->get(['debit','credit']);
        $this->require($raw->count()>=2 && $raw->count()<=202);
        foreach ($raw as $l) {$this->money($l->debit);$this->money($l->credit);}
        $ledger=LedgerPostingGuard::journalEntries($company,(int)$journal->id);
        $this->require(count($ledger)===$raw->count());
        $in=[];$out=[];$expense=0;$payable=0;$journalLines=[];
        foreach ($ledger as $l) {
            $a=DB::table('accounts')->where('company_id',$company)->where('id',$l->account_id)->first();
            $this->require($a!==null && (bool)preg_match('/^[0-9]{3,8}$/D',$a->code) && $a->name==='Synthetic account '.$a->code);
            $d=$this->money($l->debit);$c=$this->money($l->credit);$code=null;
            switch ($a->type) {
                case 'synthetic_expense':
                    $this->require($c===0 && $l->tax_code_id===null);$expense+=$d;break;
                case 'synthetic_payable':
                    $this->require($d===0 && $l->tax_code_id===null && (int)$l->partner_id===(int)$party->id);$payable+=$c;break;
                case 'synthetic_vat_input':
                    $this->require($c===0 && $l->tax_code_id!==null);
                    $code=$this->reverseChargeCode($company,(int)$l->tax_code_id,'input');
                    $in[$code['id']]=($in[$code['id']]??0)+$d;break;
                case 'synthetic_vat_output':
                    $this->require($d===0 && $l->tax_code_id!==null);
                    $code=$this->reverseChargeCode($company,(int)$l->tax_code_id,'output');
                    $out[$code['ratePermille']]=($out[$code['ratePermille']]??0)+$c;break;
                default: $this->require(false);
            }
            $journalLines[]=['lineNo'=>(int)$l->line_no,'accountId'=>(int)$a->id,'accountCode'=>$a->code,'role'=>$a->type,
                'debitCents'=>$d,'creditCents'=>$c,'taxCode'=>$code];
        }
        $this->require($payable===$base && $expense===$base+$projection['nonDeductibleVatCents']);
        foreach ([[$expectedIn,$in],[$expectedOut,$out]] as [$expected,$actual]) {
            $expected=array_filter($expected,fn($v)=>$v!==0);ksort($expected);ksort($actual);
            $this->require($expected===$actual);
        }
        return ['invoiceId'=>$id,'partnerId'=>(int)$party->id,'journalId'=>(int)$journal->id,'journalNumber'=>$journal->number,
            'fiscalYearId'=>(int)$year->id,'accountingPeriodId'=>(int)$period->id,'sourceTaxCodes'=>$codes,
            'journalLines'=>$journalLines,'projection'=>$projection];
    }

    /** Aggregate absolute source magnitudes by exact tax code and ledger account. */
    private function creditCapacity(array $row): array
    {
        $cap=[];
        foreach ($row['sourceLines'] as $line) {
            $key='tax:'.$line['taxCode']['id'];
            foreach (['baseCents','vatCents','recognizedVatCents','nonDeductibleCents'] as $field)
                $cap[$key][$field]=($cap[$key][$field]??0)+abs($line[$field]);
        }
        foreach ($row['journalLines'] as $line) {
            $key='account:'.$line['accountId'].':'.($line['taxCode']['id']??0);
            $cap[$key]['amountCents']=($cap[$key]['amountCents']??0)+$line['debitCents']+$line['creditCents'];
        }
        ksort($cap);
        return $cap;
    }

    /** Validate all corrections of one source, not just the caller's selected documents. */
    private function creditHistory(int $company,string $direction,int $originalId): array
    {
        $out=$direction==='output';$table=$out?'issued_invoices':'incoming_invoices';
        $column=$out?'number':'invoice_number';$prefix=$out?'SYN-VAT-OUT-':'SYN-VAT-IN-';
        $source=DB::table($table)->where('company_id',$company)->where('id',$originalId)->first();
        $this->require($source!==null && (bool)preg_match('/^'.$prefix.'[0-9]{1,12}$/D',(string)$source->$column));
        $date=$this->date($source->issue_date);$seen=[];
        $original=$this->invoice($company,$direction,$originalId,$date,$date,$seen);
        $remaining=$this->creditCapacity($original);
        $credits=DB::table($table)->where('company_id',$company)->where($column,'like',$prefix.'CN-'.$originalId.'-%')
            ->orderBy('issue_date')->orderBy('id')->limit(101)->get(['id','issue_date']);
        $this->require($credits->count()<=100);
        $events=[];
        foreach ($credits as $row) {
            $d=$this->date($row->issue_date);
            $this->require($d>=$date);
            $credit=$this->invoice($company,$direction,(int)$row->id,$d,$d,$seen);
            $this->require($credit['documentKind']==='credit_note' && $credit['originalInvoiceId']===$originalId &&
                $credit['partnerId']===$original['partnerId']);
            foreach ($this->creditCapacity($credit) as $key=>$fields) foreach ($fields as $field=>$amount) {
                $this->require(isset($remaining[$key][$field]) && $amount<=$remaining[$key][$field]);
                $remaining[$key][$field]-=$amount;
            }
            foreach ($remaining as $key=>$fields) {
                if (str_starts_with($key,'tax:') && $fields['baseCents']===0)
                    $this->require($fields['vatCents']===0 && $fields['recognizedVatCents']===0 && $fields['nonDeductibleCents']===0);
            }
            $events[]=['invoiceId'=>$credit['invoiceId'],'date'=>$d,
                'snapshot'=>hash('sha256',json_encode($credit,JSON_THROW_ON_ERROR))];
        }
        return ['originalInvoiceId'=>$originalId,'direction'=>$direction,
            'originalSnapshot'=>hash('sha256',json_encode($original,JSON_THROW_ON_ERROR)),
            'credits'=>$events,'remainingCapacity'=>$remaining];
    }

    /** Discover all dated invoice sources in the isolated fixture; fail closed on unsupported records. */
    public function previewPeriod(int $company,int $actor,string $start,string $end): array
    {
        return $this->preview($company,$actor,$start,$end,[],[],true);
    }

    public function preview(int $company,int $actor,string $start,string $end,array $issued,array $received,bool $discover=false): array
    {
        $this->require(app()->environment('local','testing') && config('finai.synthetic_vat_register_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:');
        $this->date($start);$this->date($end);
        $first=new \DateTimeImmutable($start);
        $monthly=$first->modify('last day of this month')->format('Y-m-d')===$end;
        $quarterly=$discover && in_array((int)$first->format('n'),[1,4,7,10],true) &&
            $first->modify('+2 months')->modify('last day of this month')->format('Y-m-d')===$end;
        $this->require($start>='2025-07-01' && substr($start,8)==='01' && ($monthly || $quarterly) &&
            (!$discover || ($issued===[] && $received===[])));
        foreach ([$issued,$received] as $ids) {
            $this->require(array_is_list($ids) && count($ids)<=100 && count(array_unique($ids,SORT_REGULAR))===count($ids));
            foreach ($ids as $id) $this->require(is_int($id) && $id>0);
        }
        return DB::transaction(function() use($company,$actor,$start,$end,$issued,$received,$discover) {
            LedgerPostingGuard::requireWriter($company,$actor);
            foreach (['tax.read','tax.prepare'] as $permission) {
                $this->require(DB::table('company_user as m')->join('roles as r','r.id','=','m.role_id')
                    ->join('users as u','u.id','=','m.user_id')->join('permission_role as pr','pr.role_id','=','m.role_id')
                    ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                    ->where('m.user_id',$actor)->where('m.status','active')->where('p.key',$permission)
                    ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
            }
            if ($discover) {
                // All dated invoices, including unsupported statuses, must be accounted for or block.
                // Undated finalized records are also blockers, rather than silently omitted.
                foreach (['issued_invoices','incoming_invoices'] as $table) {
                    $ids=DB::table($table)->where('company_id',$company)->where(function($q) use($company,$start,$end,$table) {
                        $q->where(function($q) use($table,$start,$end) {
                            $q->whereBetween('issue_date',[$start,$end]);
                            if ($table==='incoming_invoices') $q->where('source_type','!=','synthetic_rc_qa');
                        })->orWhereBetween('service_date',[$start,$end])
                            ->orWhereIn('journal_id',DB::table('journals')->where('company_id',$company)
                                ->whereBetween('posting_date',[$start,$end])->select('id'))
                            ->orWhere(function($q) {
                                $q->whereIn('status',['issued','posted','sent','paid','reversed','cancelled'])
                                    ->where(fn($q)=>$q->whereNull('issue_date')->orWhereNull('service_date'));
                            });
                    })->orderBy('id')->limit(101)->pluck('id')->map(fn($id)=>(int)$id)->all();
                    $this->require(count($ids)<=100);
                    if ($table==='issued_invoices') $issued=$ids; else $received=$ids;
                }
            }
            $rows=['output'=>[],'input'=>[]];$totals=[];$seen=[];$creditHistories=[];$reverseRows=[];$euRows=[];
            foreach (['output'=>$issued,'input'=>$received] as $direction=>$ids) {
                sort($ids,SORT_NUMERIC);$base=0;$vat=0;$recognized=0;$byRate=[];
                foreach ([50,95,220] as $r) $byRate[$r]=['baseCents'=>0,'vatCents'=>0,'recognizedVatCents'=>0,'nonDeductibleCents'=>0];
                foreach ($ids as $id) {
                    if ($direction==='output' && DB::table('issued_invoices')->where('company_id',$company)
                        ->where('id',$id)->where(fn($q)=>$q->where('number','like','SYN-EU-%')
                            ->orWhereIn('external_ref',['SYN-EU-GOODS','SYN-EU-SERVICES']))->exists()) {
                        $euRows[]=$this->euSupply($company,$id,$start,$end,$seen);
                        continue;
                    }
                    if ($direction==='input' && DB::table('incoming_invoices')->where('company_id',$company)
                        ->where('id',$id)->where('source_type','synthetic_rc_qa')->exists()) {
                        $reverseRows[]=$this->reverseChargeInvoice($company,$id,$start,$end,$seen);
                        continue;
                    }
                    $r=$this->invoice($company,$direction,$id,$start,$end,$seen);$rows[$direction][]=$r;
                    $originalId=$r['originalInvoiceId']??$id;
                    $historyKey=$direction.':'.$originalId;
                    if (!isset($creditHistories[$historyKey])) $creditHistories[$historyKey]=$this->creditHistory($company,$direction,$originalId);
                    $base+=$r['baseCents'];$vat+=$r['vatCents'];$recognized+=$r['recognizedVatCents'];
                    foreach ($r['byRate'] as $rate=>$b) {
                        foreach ($b as $key=>$value) $byRate[$rate][$key]+=$value;
                    }
                }
                $totals[$direction]=['baseCents'=>$base,'vatCents'=>$vat,'recognizedVatCents'=>$recognized,
                    'nonDeductibleCents'=>$vat-$recognized,'byRate'=>$byRate];
            }
            $ledgerScope=[];
            if ($discover) {
                // Independently find journals with VAT markers, tax codes or synthetic VAT accounts.
                // Do not filter by posted state: draft, reversed or unknown evidence must block.
                $journals=DB::table('journals as j')->where('j.company_id',$company)->whereBetween('j.posting_date',[$start,$end])
                    ->where(function($q) {
                        $q->where('j.number','like','SYN-VAT-J-%')->orWhere('j.description','Synthetic isolated VAT journal')
                            ->orWhereExists(function($q) {
                                $q->selectRaw('1')->from('journal_entries as e')->leftJoin('accounts as a','a.id','=','e.account_id')
                                    ->whereColumn('e.journal_id','j.id')->where(fn($q)=>$q->whereNotNull('e.tax_code_id')
                                        ->orWhereIn('a.type',['synthetic_vat_output','synthetic_vat_input']));
                            });
                    })->orderBy('j.id')->limit(201)->pluck('j.id')->map(fn($id)=>(int)$id)->all();
                $this->require(count($journals)<=200);
                $covered=array_merge(array_column($rows['output'],'journalId'),array_column($rows['input'],'journalId'),array_column($reverseRows,'journalId'),array_column($euRows,'journalId'));
                sort($covered,SORT_NUMERIC);
                $this->require($journals===$covered);
                $ledgerScope=['invoiceCounts'=>['output'=>count($issued),'input'=>count($received)],
                    'journalIds'=>$journals,'fixtureScopeReconciled'=>true];
            }
            $reverseTotals=['baseCents'=>0,'outputVatCents'=>0,'deductibleVatCents'=>0,'nonDeductibleVatCents'=>0];
            $reverseGroups=[];
            foreach ($reverseRows as $r) {
                $p=$r['projection'];$k=$p['kind'].':'.$p['supplierCountry'];
                $reverseGroups[$k]??=array_fill_keys(array_keys($reverseTotals),0);
                foreach ($reverseTotals as $field=>$unused) {
                    $reverseTotals[$field]+=$p[$field];$reverseGroups[$k][$field]+=$p[$field];
                }
            }
            ksort($reverseGroups);
            $outputVat=$totals['output']['recognizedVatCents']+$reverseTotals['outputVatCents'];
            $inputVat=$totals['input']['recognizedVatCents']+$reverseTotals['deductibleVatCents'];
            $net=$outputVat-$inputVat;
            $body=['companyId'=>$company,'start'=>$start,'end'=>$end,'currency'=>'EUR','registers'=>$rows,'totals'=>$totals,
                'netVatCents'=>$net,'payableCents'=>max(0,$net),'excessDeductionCents'=>max(0,-$net),
                'explicitScopeOnly'=>!$discover,'completeReturn'=>false,'syntheticOnly'=>true,'submissionAllowed'=>false];
            ksort($creditHistories);
            $body['creditHistories']=array_values($creditHistories);
            if ($reverseRows!==[]) {
                $body['reverseCharge']=['rows'=>$reverseRows,'totals'=>$reverseTotals,'byKindAndCountry'=>$reverseGroups];
                $body['combinedVat']=['outputVatCents'=>$outputVat,'deductibleVatCents'=>$inputVat,
                    'nonDeductibleVatCents'=>$totals['input']['nonDeductibleCents']+$reverseTotals['nonDeductibleVatCents']];
                // Domestic input/output rows remain separate, reverse-charge source appears exactly once.
            }
            if ($euRows!==[]) {
                $body['euOutbound']=['rows'=>$euRows,'rpoControl'=>$this->rpoControl($euRows,$discover)];
            }
            if ($discover) $body+=['fixturePeriodScope'=>$ledgerScope,'periodType'=>(substr($start,0,7)===substr($end,0,7)?'month':'quarter')];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }
}
