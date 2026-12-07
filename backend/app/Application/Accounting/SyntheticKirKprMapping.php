<?php

namespace App\Application\Accounting;

use DomainException;

/** Monetary subset mapping only. No official header, document metadata or submission payload. */
final class SyntheticKirKprMapping
{
    private const LIMIT_CENTS=500_000_000_000;

    public function __construct(private readonly SyntheticVatReturnControl $control) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic KIR/KPR mapping.');
    }

    private function mapping(): array
    {
        $map=['eu.outbound.goods.base'=>['KIR','P10'],'eu.outbound.services.base'=>['KIR','P10']];
        foreach ([220,95,50] as $i=>$rate) {
            $map['domestic.output.base.'.$rate]=['KIR','P7'];
            $map['domestic.output.vat.'.$rate]=['KIR','P'.(14+$i)];
            $map['domestic.input.base.'.$rate]=['KPR','P8'];
            // Charged VAT is redundant: its split is mapped to deductible and non-deductible.
            $map['domestic.input.charged.'.$rate]=null;
            $map['domestic.input.deductible.'.$rate]=['KPR','P'.(18+$i)];
            $map['domestic.input.nonDeductible.'.$rate]=['KPR','P17'];
            foreach (['eu_goods_acquisition'=>[10,17+2*$i],
                'eu_services_received'=>[11,18+2*$i],
                'domestic_reverse_charge'=>[9,23+$i]] as $kind=>[$base,$output]) {
                $prefix='rc.'.$kind.'.';
                $map[$prefix.'base.'.$rate]=['KPR','P'.$base];
                $map[$prefix.'output.'.$rate]=['KIR','P'.$output];
                $map[$prefix.'deductible.'.$rate]=['KPR','P'.(18+$i)];
                $map[$prefix.'nonDeductible.'.$rate]=['KPR','P17'];
            }
        }
        return $map;
    }

    private function decimal(int $c): string
    {
        $this->require($c>-self::LIMIT_CENTS && $c<self::LIMIT_CENTS);
        $n=abs($c);
        return ($c<0?'-':'').intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
    }

    public function preview(int $company,int $actor,string $start,string $end): array
    {
        $r=$this->control->preview($company,$actor,$start,$end);
        $this->require($r['fixtureScopeReconciled']===true && $r['syntheticOnly']===true && $r['submissionAllowed']===false);
        $map=$this->mapping();
        $this->require(count($map)===count($r['fieldsCents']));
        $totals=['KIR'=>[],'KPR'=>[]];$expected=$totals;$rows=['KIR'=>[],'KPR'=>[]];
        foreach ($map as $field=>$target) {
            $this->require(array_key_exists($field,$r['fieldsCents']) && is_int($r['fieldsCents'][$field]));
            if ($target===null) continue;
            [$book,$p]=$target;
            $expected[$book][$p]=($expected[$book][$p]??0)+$r['fieldsCents'][$field];
            $totals[$book][$p]=0;
        }
        $sourceSums=[];$lineEvidence=[];
        foreach ($r['trace'] as $entry) {
            $field=$entry['field'];$amount=$entry['cents'];
            $this->require(array_key_exists($field,$map) && is_int($amount));
            $sourceSums[$field]=($sourceSums[$field]??0)+$amount;
            $id=$entry['direction'].':'.$entry['invoiceId'];
            $lineKey=$id.':'.$entry['journalId'].':'.$entry['lineNo'];
            $this->require(!isset($lineEvidence[$lineKey][$field]));
            $lineEvidence[$lineKey][$field]=$amount;
            $target=$map[$field];
            if ($target===null) continue;
            [$book,$p]=$target;
            $rows[$book][$id]??=['direction'=>$entry['direction'],'invoiceId'=>$entry['invoiceId'],
                'journalId'=>$entry['journalId'],'fieldsCents'=>[]];
            $row=&$rows[$book][$id];
            $this->require($row['journalId']===$entry['journalId']);
            $row['fieldsCents'][$p]=($row['fieldsCents'][$p]??0)+$amount;
            unset($row);
            $totals[$book][$p]+=$amount;
        }
        foreach ($r['fieldsCents'] as $key=>$value) $this->require(($sourceSums[$key]??0)===$value);
        // Verify the redundant charged-tax evidence per line before discarding it from the mapping.
        foreach ($lineEvidence as $fields) foreach ([220,95,50] as $rate) {
            $p='domestic.input.';
            if (array_key_exists($p.'charged.'.$rate,$fields)) {
                $this->require(isset($fields[$p.'deductible.'.$rate],$fields[$p.'nonDeductible.'.$rate]) &&
                    $fields[$p.'charged.'.$rate]===$fields[$p.'deductible.'.$rate]+$fields[$p.'nonDeductible.'.$rate]);
            }
        }
        foreach (['KIR','KPR'] as $book) {
            ksort($expected[$book]);ksort($totals[$book]);
            $this->require($totals[$book]===$expected[$book]);
            $rows[$book]=array_values($rows[$book]);
            usort($rows[$book],fn($a,$b)=>strcmp($a['direction'],$b['direction']) ?: $a['invoiceId']<=>$b['invoiceId']);
            foreach ($rows[$book] as $i=>&$row) {
                $row['sequence']=$i+1;ksort($row['fieldsCents']);$row['amountsEUR']=[];
                foreach ($row['fieldsCents'] as $p=>$c) $row['amountsEUR'][$p]=$this->decimal($c);
            }
            unset($row);
        }
        $output=0;
        foreach (range(14,25) as $p) $output+=$totals['KIR']['P'.$p];
        $input=$totals['KPR']['P18']+$totals['KPR']['P19']+$totals['KPR']['P20'];
        $this->require($output===$r['totals']['outputVatCents'] && $input===$r['totals']['deductibleVatCents'] &&
            $totals['KPR']['P17']===$r['totals']['nonDeductibleVatCents']);
        $body=['format'=>'FINAI-QA-KIR-KPR-MONETARY-1','companyId'=>$company,'start'=>$start,'end'=>$end,
            'controlSnapshot'=>$r['snapshot'],'registerSnapshot'=>$r['registerSnapshot'],'rows'=>$rows,'totalsCents'=>$totals,
            'netVatCents'=>$output-$input,'syntheticOnly'=>true,'monetarySubsetOnly'=>true,
            'officialSchemaValidated'=>false,'completeReturn'=>false,'submissionAllowed'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }

    public function exportQaJson(int $company,int $actor,string $start,string $end,string $expected): string
    {
        $r=$this->preview($company,$actor,$start,$end);
        $this->require(hash_equals($r['snapshot'],$expected));
        // Not the official top-level Glava/Lista_KIR/Lista_KPR structure. No taxpayer identity.
        return json_encode(['NOT_FOR_SUBMISSION'=>$r],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT);
    }
}
