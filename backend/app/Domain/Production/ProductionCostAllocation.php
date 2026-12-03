<?php

namespace App\Domain\Production;

/** Explicit illustrative QA policy, not an authorized accounting treatment. */
final class ProductionCostAllocation
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Unsupported synthetic production cost allocation.');
    }

    /** Round a nonnegative proportion without multiplying the full value by units. */
    private static function share(int $value,int $units,int $total): int
    {
        $remainder=($value%$total)*$units;
        return intdiv($value,$total)*$units+intdiv($remainder,$total)
            +(2*($remainder%$total)>=$total?1:0);
    }

    /**
     * All value amounts are EUR scaled by 1e8. Whole units, completed batch only.
     * Illustrative policy: normal scrap absorbed in good output; abnormal scrap
     * allocated the equal-unit share of the combined good/abnormal count.
     * No posting, stock receipt or ongoing WIP settlement.
     */
    public static function project(int $totalValue,int $good,int $normalScrap,int $abnormalScrap,
        int $alreadyReceived,int $receive): array
    {
        self::require($totalValue>=0 && $totalValue<=100000000000000000 &&
            $good>=0 && $good<=10000 && $normalScrap>=0 && $normalScrap<=10000 &&
            $abnormalScrap>=0 && $abnormalScrap<=10000 && $good+$normalScrap+$abnormalScrap<=10000 &&
            $good+$abnormalScrap>0 && ($good>0 || $normalScrap===0) &&
            $alreadyReceived>=0 && $alreadyReceived<=$good && $receive>=0 && $receive<=$good-$alreadyReceived);
        $abnormal=self::share($totalValue,$abnormalScrap,$good+$abnormalScrap);
        $output=$totalValue-$abnormal;
        $before=$good===0?0:self::share($output,$alreadyReceived,$good);
        $after=$good===0?0:self::share($output,$alreadyReceived+$receive,$good);
        return ['totalValue'=>$totalValue,'goodOutputValue'=>$output,'abnormalScrapValue'=>$abnormal,
            'receiptValue'=>$after-$before,'receivedValueBefore'=>$before,'receivedValueAfter'=>$after,
            'remainingOutputValue'=>$output-$after,'remainingGoodUnits'=>$good-$alreadyReceived-$receive,
            'policy'=>'illustrative_equal_unit_abnormal_scrap_v1','syntheticOnly'=>true,'posted'=>false,'stockChanged'=>false];
    }
}
