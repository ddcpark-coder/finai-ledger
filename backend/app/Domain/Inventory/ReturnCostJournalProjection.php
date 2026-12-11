<?php

namespace App\Domain\Inventory;

/**
 * Single-return semantic cost journal preview. The original COGS posting
 * and account mapping are not proven; never use as a posting instruction.
 */
final class ReturnCostJournalProjection
{
    public static function project(int $originalCostValue,bool $compensated): array
    {
        if ($originalCostValue<0 || $originalCostValue>9007199254740991) {
            throw new \DomainException('Unsupported return cost projection.');
        }
        // EUR * 10^8; half-up to integer cents without float arithmetic.
        $cents=intdiv($originalCostValue,1000000)+($originalCostValue%1000000>=500000?1:0);
        $residual=$originalCostValue-$cents*1000000;
        $receipt=$cents===0?[]:[
            ['role'=>'inventory_stock','debitCents'=>$cents,'creditCents'=>0],
            ['role'=>'cost_of_goods_sold','debitCents'=>0,'creditCents'=>$cents],
        ];
        $inverse=$compensated?array_map(fn($l)=>['role'=>$l['role'],
            'debitCents'=>$l['creditCents'],'creditCents'=>$l['debitCents']],$receipt):[];
        return ['valueScale'=>100000000,'originalCostValue'=>$originalCostValue,
            'receiptCents'=>$cents,'receiptRoundingResidualValue'=>$residual,
            'receiptLines'=>$receipt,'compensationLines'=>$inverse,
            'netStockIncreaseCents'=>$compensated?0:$cents,
            'netRoundingResidualValue'=>$compensated?0:$residual,
            'compensated'=>$compensated,'explicitSingleReturnOnly'=>true,
            'originalCostPostingVerified'=>false,'accountMappingVerified'=>false,
            'syntheticOnly'=>true,'postingAllowed'=>false];
    }
}
