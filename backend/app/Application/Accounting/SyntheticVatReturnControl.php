<?php

namespace App\Application\Accounting;

use DomainException;

/** Internal controls only. Never emits official DDV-O fields or an eDavki payload. */
final class SyntheticVatReturnControl
{
    private const VERSION='FINAI-QA-VAT-CONTROL-1';

    public function __construct(private readonly SyntheticVatRegister $register) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid synthetic VAT control evidence.');
    }

    private function add(array &$fields,array &$trace,string $field,int $amount,string $direction,int $id,int $journal,int $line): void
    {
        $fields[$field]=($fields[$field]??0)+$amount;
        $trace[]=['field'=>$field,'cents'=>$amount,'direction'=>$direction,'invoiceId'=>$id,'journalId'=>$journal,'lineNo'=>$line];
    }

    public function preview(int $company,int $actor,string $start,string $end): array
    {
        // Mandatory scoped, authorized, reconciled source; never accept caller-supplied evidence.
        $r=$this->register->previewPeriod($company,$actor,$start,$end);
        $this->require($r['fixturePeriodScope']['fixtureScopeReconciled']===true);
        $fields=[];$trace=[];
        foreach ([50,95,220] as $rate) {
            foreach (['domestic.output.base','domestic.output.vat','domestic.input.base','domestic.input.charged',
                'domestic.input.deductible','domestic.input.nonDeductible'] as $prefix)
                $fields[$prefix.'.'.$rate]=0;
            foreach (['eu_goods_acquisition','eu_services_received','domestic_reverse_charge'] as $kind)
                foreach (['base','output','deductible','nonDeductible'] as $part)
                    $fields['rc.'.$kind.'.'.$part.'.'.$rate]=0;
        }
        $fields['eu.outbound.goods.base']=0;$fields['eu.outbound.services.base']=0;
        foreach ($r['registers'] as $direction=>$rows) foreach ($rows as $row) foreach ($row['sourceLines'] as $line) {
            $rate=$line['taxCode']['ratePermille'];$id=$row['invoiceId'];$j=$row['journalId'];$no=$line['lineNo'];
            $map=$direction==='output'?['base'=>'baseCents','vat'=>'recognizedVatCents']:
                ['base'=>'baseCents','charged'=>'vatCents','deductible'=>'recognizedVatCents','nonDeductible'=>'nonDeductibleCents'];
            foreach ($map as $part=>$key) $this->add($fields,$trace,'domestic.'.$direction.'.'.$part.'.'.$rate,$line[$key],$direction,$id,$j,$no);
        }
        foreach ($r['reverseCharge']['rows']??[] as $row) {
            $p=$row['projection'];
            foreach ($p['lines'] as $line) foreach (['base'=>'baseCents','output'=>'outputVatCents',
                'deductible'=>'deductibleVatCents','nonDeductible'=>'nonDeductibleVatCents'] as $part=>$key)
                $this->add($fields,$trace,'rc.'.$p['kind'].'.'.$part.'.'.$line['ratePermille'],$line[$key],
                    'input',$row['invoiceId'],$row['journalId'],$line['lineNo']);
        }
        foreach ($r['euOutbound']['rows']??[] as $row) foreach ($row['sourceLines'] as $line)
            $this->add($fields,$trace,'eu.outbound.'.$row['kind'].'.base',$line['baseCents'],
                'output',$row['invoiceId'],$row['journalId'],$line['lineNo']);
        $output=0;$input=0;$non=0;$rcBase=0;$domOut=0;$domIn=0;$charged=0;
        foreach ([50,95,220] as $rate) {
            $domOut+=$fields['domestic.output.base.'.$rate];$domIn+=$fields['domestic.input.base.'.$rate];
            $output+=$fields['domestic.output.vat.'.$rate];$charged+=$fields['domestic.input.charged.'.$rate];
            $input+=$fields['domestic.input.deductible.'.$rate];$non+=$fields['domestic.input.nonDeductible.'.$rate];
            foreach (['eu_goods_acquisition','eu_services_received','domestic_reverse_charge'] as $kind) {
                $p='rc.'.$kind.'.';
                $rcBase+=$fields[$p.'base.'.$rate];$output+=$fields[$p.'output.'.$rate];
                $input+=$fields[$p.'deductible.'.$rate];$non+=$fields[$p.'nonDeductible.'.$rate];
            }
        }
        $rc=$r['reverseCharge']['totals']??['baseCents'=>0,'outputVatCents'=>0,'deductibleVatCents'=>0,'nonDeductibleVatCents'=>0];
        $rpo=$r['euOutbound']['rpoControl']['totals']??['goodsCents'=>0,'servicesCents'=>0];
        $this->require($domOut===$r['totals']['output']['baseCents'] && $domIn===$r['totals']['input']['baseCents'] &&
            $charged===$r['totals']['input']['vatCents'] && $rcBase===$rc['baseCents'] &&
            $output===$r['totals']['output']['recognizedVatCents']+$rc['outputVatCents'] &&
            $input===$r['totals']['input']['recognizedVatCents']+$rc['deductibleVatCents'] &&
            $non===$r['totals']['input']['nonDeductibleCents']+$rc['nonDeductibleVatCents'] &&
            $output-$input===$r['netVatCents'] &&
            $fields['eu.outbound.goods.base']===$rpo['goodsCents'] && $fields['eu.outbound.services.base']===$rpo['servicesCents']);
        ksort($fields);
        $body=['format'=>self::VERSION,'companyId'=>$company,'start'=>$start,'end'=>$end,'currency'=>'EUR',
            'registerSnapshot'=>$r['snapshot'],'fieldsCents'=>$fields,'trace'=>$trace,
            'totals'=>['outputVatCents'=>$output,'deductibleVatCents'=>$input,'nonDeductibleVatCents'=>$non,
                'netVatCents'=>$output-$input,'payableCents'=>max(0,$output-$input),'excessDeductionCents'=>max(0,$input-$output)],
            'fixtureScopeReconciled'=>true,'syntheticOnly'=>true,'officialFormat'=>false,'completeReturn'=>false,'submissionAllowed'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }

    /** Compare a separate internal draft against a fresh source, never approve or persist it. */
    public function compare(int $company,int $actor,string $start,string $end,string $expected,array $draft): array
    {
        $r=$this->preview($company,$actor,$start,$end);
        $this->require(hash_equals($r['snapshot'],$expected));
        $fields=$r['fieldsCents'];$this->require(count($draft)===count($fields));
        $differences=[];
        foreach ($fields as $key=>$value) {
            $this->require(array_key_exists($key,$draft) && is_int($draft[$key]) &&
                $draft[$key]>=-100_000_000_000_000_000 && $draft[$key]<=100_000_000_000_000_000);
            if ($draft[$key]!==$value) $differences[]=['field'=>$key,'draftCents'=>$draft[$key],
                'registerCents'=>$value,'differenceCents'=>$draft[$key]-$value];
        }
        return ['snapshot'=>$r['snapshot'],'matched'=>$differences===[],'differences'=>$differences,
            'syntheticOnly'=>true,'submissionAllowed'=>false];
    }

    /** Non-importable QA CSV; only controlled keys and integers, no real identifiers. */
    public function exportControlCsv(int $company,int $actor,string $start,string $end,string $expected): string
    {
        $r=$this->preview($company,$actor,$start,$end);
        $this->require(hash_equals($r['snapshot'],$expected));
        $csv="FINAI-QA-ONLY,field,cents,register_snapshot,control_snapshot\n";
        foreach ($r['fieldsCents'] as $key=>$value)
            $csv.='NOT_FOR_SUBMISSION,'.$key.','.$value.','.$r['registerSnapshot'].','.$r['snapshot']."\n";
        return $csv;
    }
}
