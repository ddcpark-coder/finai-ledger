<?php
namespace App\Application\Inventory;

/** Bounded four-decimal quantities, exact integer arithmetic for count/availability. */
final class StockCountQuantity
{
    public static function units(mixed $value): int
    {
        if (!is_numeric($value)) throw new \DomainException('Invalid stock quantity.');
        $n=(float)$value;
        if (!is_finite($n) || $n<0 || $n>1000000000 || abs($n-round($n,4))>0.00000001)
            throw new \DomainException('Unsupported stock quantity precision or range.');
        return (int)round($n*10000);
    }

    public static function decimal(int $units): string
    {
        $sign=$units<0?'-':'';
        $n=abs($units);
        $fraction=rtrim(str_pad((string)($n%10000),4,'0',STR_PAD_LEFT),'0');
        return $sign.intdiv($n,10000).($fraction===''?'':'.'.$fraction);
    }
}
