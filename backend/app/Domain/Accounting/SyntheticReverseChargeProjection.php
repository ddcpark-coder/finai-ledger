<?php

namespace App\Domain\Accounting;

use DomainException;

/** Pure arithmetic for explicitly classified fixtures, not a tax eligibility or posting engine. */
final class SyntheticReverseChargeProjection
{
    private const EU_OTHER=['AT','BE','BG','CY','CZ','DE','DK','EE','EL','ES','FI','FR','GR','HR','HU',
        'IE','IT','LT','LU','LV','MT','NL','PL','PT','RO','SE','SK'];

    private static function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic reverse-charge fixture.');
    }

    private static function shape(array $row,array $keys): void
    {
        $actual=array_keys($row);sort($actual);sort($keys);
        self::require($actual===$keys);
    }

    private static function date(mixed $v): string
    {
        self::require(is_string($v) && (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$v) &&
            checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4)));
        return $v;
    }

    public static function project(array $source): array
    {
        self::shape($source,['reference','supplierReference','supplierCountry','kind','invoiceDate','taxDate','currency','lines']);
        self::require(is_string($source['reference']) && (bool)preg_match('/^SYN-RC-[1-9][0-9]{0,11}$/D',$source['reference']) &&
            is_string($source['supplierReference']) && (bool)preg_match('/^SYN-PART-[1-9][0-9]{0,11}$/D',$source['supplierReference']) &&
            $source['currency']==='EUR');
        $kind=$source['kind'];$country=$source['supplierCountry'];
        self::require(in_array($kind,['eu_goods_acquisition','eu_services_received','domestic_reverse_charge'],true) &&
            ($kind==='domestic_reverse_charge'?$country==='SI':in_array($country,self::EU_OTHER,true)));
        // Normalize the Greek VAT country marker to one ISO country key for this internal report.
        if ($country==='EL') $country='GR';
        $invoiceDate=self::date($source['invoiceDate']);$taxDate=self::date($source['taxDate']);
        // The declared tax date is fixture input; no legal tax-point determination is made.
        self::require($taxDate>='2025-07-01' && is_array($source['lines']) && array_is_list($source['lines']) &&
            count($source['lines'])>=1 && count($source['lines'])<=100);
        $seen=[];$lines=[];$base=0;$output=0;$deductible=0;$buckets=[];
        foreach ($source['lines'] as $line) {
            self::require(is_array($line));
            self::shape($line,['lineNo','baseCents','ratePermille','deductionBps']);
            $n=$line['baseCents'];$rate=$line['ratePermille'];$bps=$line['deductionBps'];$no=$line['lineNo'];
            self::require(is_int($no) && $no>=1 && $no<=100 && !isset($seen[$no]) &&
                is_int($n) && $n>=1 && $n<=10_000_000_000 && in_array($rate,[50,95,220],true) &&
                is_int($bps) && $bps>=0 && $bps<=10000);
            $seen[$no]=true;
            $tax=intdiv($n*$rate+500,1000);$input=intdiv($tax*$bps+5000,10000);
            $lines[]=['lineNo'=>$no,'baseCents'=>$n,'ratePermille'=>$rate,'deductionBps'=>$bps,
                'outputVatCents'=>$tax,'deductibleVatCents'=>$input,'nonDeductibleVatCents'=>$tax-$input];
            $buckets[$rate]??=['baseCents'=>0,'outputVatCents'=>0,'deductibleVatCents'=>0,'nonDeductibleVatCents'=>0];
            $buckets[$rate]['baseCents']+=$n;$buckets[$rate]['outputVatCents']+=$tax;
            $buckets[$rate]['deductibleVatCents']+=$input;$buckets[$rate]['nonDeductibleVatCents']+=$tax-$input;
            $base+=$n;$output+=$tax;$deductible+=$input;
        }
        usort($lines,fn($a,$b)=>$a['lineNo']<=>$b['lineNo']);ksort($buckets);
        $non=$output-$deductible;
        // Narrow expense fixture: the supplier's invoice is net of VAT. No actual accounts are selected.
        $journal=[
            ['role'=>'expense','debitCents'=>$base+$non,'creditCents'=>0],
            ['role'=>'supplier_payable','debitCents'=>0,'creditCents'=>$base],
        ];
        foreach ($buckets as $rate=>$b) {
            if ($b['deductibleVatCents']>0) $journal[]=['role'=>'input_vat','ratePermille'=>$rate,
                'debitCents'=>$b['deductibleVatCents'],'creditCents'=>0];
            if ($b['outputVatCents']>0) $journal[]=['role'=>'output_vat','ratePermille'=>$rate,
                'debitCents'=>0,'creditCents'=>$b['outputVatCents']];
        }
        $debit=array_sum(array_column($journal,'debitCents'));$credit=array_sum(array_column($journal,'creditCents'));
        self::require($debit===$credit && $debit===$base+$output);
        $body=['reference'=>$source['reference'],'supplierReference'=>$source['supplierReference'],'supplierCountry'=>$country,
            'kind'=>$kind,'invoiceDate'=>$invoiceDate,'taxDate'=>$taxDate,'currency'=>'EUR',
            'lines'=>$lines,'byRate'=>$buckets,'supplierPayableCents'=>$base,'baseCents'=>$base,
            'outputVatCents'=>$output,'deductibleVatCents'=>$deductible,'nonDeductibleVatCents'=>$non,
            'netVatCents'=>$non,'journalRoles'=>$journal,'totalDebitCents'=>$debit,'totalCreditCents'=>$credit,
            'syntheticOnly'=>true,'classificationDeclared'=>true,'postingAllowed'=>false,'submissionAllowed'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }

    /** The caller supplies explicit fixtures; this is not a complete period or official return. */
    public static function period(array $sources,string $start,string $end): array
    {
        self::date($start);self::date($end);$first=new \DateTimeImmutable($start);
        $month=$first->modify('last day of this month')->format('Y-m-d')===$end;
        $quarter=in_array((int)$first->format('n'),[1,4,7,10],true) &&
            $first->modify('+2 months')->modify('last day of this month')->format('Y-m-d')===$end;
        self::require($start>='2025-07-01' && substr($start,8)==='01' && ($month || $quarter) &&
            array_is_list($sources) && count($sources)<=100);
        $rows=[];$seen=[];$groups=[];$totals=['baseCents'=>0,'outputVatCents'=>0,'deductibleVatCents'=>0,'nonDeductibleVatCents'=>0];
        foreach ($sources as $source) {
            self::require(is_array($source));$r=self::project($source);
            self::require(!isset($seen[$r['reference']]) && $r['taxDate']>=$start && $r['taxDate']<=$end);
            $seen[$r['reference']]=true;$rows[]=$r;
            $key=$r['kind'].':'.$r['supplierCountry'];
            $groups[$key]??=array_fill_keys(array_keys($totals),0);
            foreach ($totals as $field=>$unused) {
                $totals[$field]+=$r[$field];$groups[$key][$field]+=$r[$field];
            }
        }
        usort($rows,fn($a,$b)=>strcmp($a['reference'],$b['reference']));ksort($groups);
        $body=['start'=>$start,'end'=>$end,'periodType'=>$month?'month':'quarter','currency'=>'EUR',
            'rows'=>$rows,'byKindAndCountry'=>$groups,'totals'=>$totals,
            'netVatCents'=>$totals['outputVatCents']-$totals['deductibleVatCents'],
            'syntheticOnly'=>true,'explicitScopeOnly'=>true,'completeReturn'=>false,
            'postingAllowed'=>false,'submissionAllowed'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }
}
