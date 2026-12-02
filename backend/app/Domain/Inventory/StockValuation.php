<?php

namespace App\Domain\Inventory;

/**
 * Exact bounded synthetic valuation arithmetic. Quantity and unit cost have
 * four decimal places; extended value has eight. Average cost is a projection,
 * never the authoritative stored value. No currency conversion or posting.
 */
final class StockValuation
{
    public const MAX_QUANTITY=1000000000;
    public const MAX_COST=100000000;
    private const MAX_VALUE=100000000000000000;

    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Unsupported stock valuation state.');
    }

    private static function roundRatio(int $n,int $d): int
    {
        return intdiv($n,$d)+(2*($n%$d)>=$d?1:0);
    }

    public static function state(int $quantity,int $value): array
    {
        self::require($quantity>=0 && $quantity<=self::MAX_QUANTITY && $value>=0 &&
            $value<=self::MAX_VALUE && $value<=$quantity*self::MAX_COST);
        return ['quantity'=>$quantity,'value'=>$value,'averageCost'=>$quantity===0?null:self::roundRatio($value,$quantity)];
    }

    public static function opening(int $quantity,?int $cost): array
    {
        self::require($quantity>=0 && $quantity<=self::MAX_QUANTITY &&
            ($cost===null?$quantity===0:($cost>=0 && $cost<=self::MAX_COST)));
        return self::state($quantity,$quantity*($cost??0));
    }

    public static function receipt(int $quantity,int $value,int $received,int $cost): array
    {
        self::state($quantity,$value);
        self::require($received>0 && $received<=self::MAX_QUANTITY && $cost>=0 && $cost<=self::MAX_COST);
        $after=self::state($quantity+$received,$value+$received*$cost);
        return ['after'=>$after,'receivedValue'=>$received*$cost];
    }

    public static function issue(int $quantity,int $value,int $issued): array
    {
        self::state($quantity,$value);
        self::require($issued>0 && $issued<=$quantity);
        // Decompose before multiplying: value * issued can overflow int64.
        // Remainder and quantity are both bounded by 1e9.
        $removed=intdiv($value,$quantity)*$issued+self::roundRatio(($value%$quantity)*$issued,$quantity);
        return ['after'=>self::state($quantity-$issued,$value-$removed),'issuedValue'=>$removed];
    }

    public static function transfer(int $fromQuantity,int $fromValue,int $toQuantity,int $toValue,int $quantity): array
    {
        self::state($toQuantity,$toValue);
        $out=self::issue($fromQuantity,$fromValue,$quantity);
        $in=self::state($toQuantity+$quantity,$toValue+$out['issuedValue']);
        self::require($out['after']['value']+$in['value']===$fromValue+$toValue);
        return ['fromAfter'=>$out['after'],'toAfter'=>$in,'transferredValue'=>$out['issuedValue'],
            'totalValueBefore'=>$fromValue+$toValue,'totalValueAfter'=>$out['after']['value']+$in['value']];
    }
}
