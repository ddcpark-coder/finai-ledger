<?php

namespace App\Domain\Accounting;

use DomainException;

/** Declared fictional rates, not a currency feed, a statutory valuation or an actual posting. */
final class SyntheticFxProjection
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid synthetic FX projection.');
    }

    private static function date(string $s): void
    {
        self::require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
    }

    /** 1,000,000 rate units means EUR 1 per unit of foreign currency. Both have two minor digits. */
    public static function project(string $reference,string $currency,string $direction,int $foreignCents,
        int $originalRateMicros,int $carryingCents,int $closingRateMicros,int $settlementRateMicros,
        string $originDate,string $closingDate,string $settlementDate): array
    {
        self::require((bool)preg_match('/^SYN-FX-[1-9][0-9]{0,11}$/D',$reference) &&
            in_array($currency,['USD','GBP','CHF'],true) && in_array($direction,['receivable','payable'],true) &&
            $foreignCents>0 && $foreignCents<=10_000_000_000);
        foreach ([$originalRateMicros,$closingRateMicros,$settlementRateMicros] as $rate)
            self::require($rate>=1 && $rate<=10_000_000);
        foreach ([$originDate,$closingDate,$settlementDate] as $date) self::date($date);
        self::require($originDate<=$closingDate && $closingDate<$settlementDate);
        $value=fn(int $rate): int=>intdiv($foreignCents*$rate+500_000,1_000_000);
        $original=$value($originalRateMicros);$closing=$value($closingRateMicros);$settled=$value($settlementRateMicros);
        self::require($original>0 && $closing>0 && $settled>0 && $original===$carryingCents);
        $sign=$direction==='receivable'?1:-1;
        $unrealized=$sign*($closing-$original);$subsequent=$sign*($settled-$closing);
        $total=$sign*($settled-$original);
        $role=$direction==='receivable'?'receivable':'payable';
        $line=fn(string $role,int $net): array=>['role'=>$role,'debitCents'=>max(0,$net),'creditCents'=>max(0,-$net)];
        $adjustment=$unrealized===0?[]:[
            $line($role,$unrealized),$line($unrealized>0?'fx_gain':'fx_loss',-$unrealized)
        ];
        $payment=[$line('bank',$sign*$settled),$line($role,-$sign*$closing)];
        if ($subsequent!==0) $payment[]=$line($subsequent>0?'fx_gain':'fx_loss',-$subsequent);
        foreach ([$adjustment,$payment] as $lines)
            self::require(array_sum(array_column($lines,'debitCents'))===array_sum(array_column($lines,'creditCents')));
        self::require($unrealized+$subsequent===$total);
        $body=['reference'=>$reference,'currency'=>$currency,'direction'=>$direction,'foreignCents'=>$foreignCents,
            'originDate'=>$originDate,'closingDate'=>$closingDate,'settlementDate'=>$settlementDate,
            'declaredRatesMicros'=>['original'=>$originalRateMicros,'closing'=>$closingRateMicros,'settlement'=>$settlementRateMicros],
            'originalEurCents'=>$original,'closingEurCents'=>$closing,'settlementEurCents'=>$settled,
            'closingGainLossCents'=>$unrealized,'settlementGainLossCents'=>$subsequent,'totalGainLossCents'=>$total,
            'closingProposal'=>$adjustment,'settlementProposal'=>$payment,
            'assumesClosingAdjustmentApplied'=>true,'syntheticOnly'=>true,'ratesVerified'=>false,'postingAllowed'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }
}
