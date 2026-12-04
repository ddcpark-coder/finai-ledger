<?php

namespace App\Domain\Production;

/** Semantic accounts only: no actual account selection, journal insertion or posting. */
final class ProductionJournalProjection
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid synthetic production reconciliation.');
    }

    private static function cents(int $value): int
    {
        // Extended inventory value is EUR * 100,000,000; a cent is 1,000,000.
        self::require($value>=0 && $value<=intdiv(PHP_INT_MAX,2));
        return intdiv($value+500000,1000000);
    }

    public static function project(int $material,int $laborCents,int $overheadCents,int $total,int $received): array
    {
        self::require($laborCents>=0 && $laborCents<=40000000000 && $overheadCents>=0 && $overheadCents<=40000000000 &&
            $material>=0 && $total>=0 && $received>=0 && $received<=$total &&
            $material<=$total && $total-$material===($laborCents+$overheadCents)*1000000);
        $materialCents=self::cents($material);
        $totalCents=self::cents($total);$receivedCents=self::cents($received);
        self::require($totalCents===$materialCents+$laborCents+$overheadCents);
        $lines=[];
        foreach (['material_stock'=>$materialCents,'labor_absorption'=>$laborCents,'overhead_absorption'=>$overheadCents] as $role=>$amount) {
            if ($amount===0) continue;
            $lines[]=['role'=>'work_in_progress','debitCents'=>$amount,'creditCents'=>0];
            $lines[]=['role'=>$role,'debitCents'=>0,'creditCents'=>$amount];
        }
        if ($receivedCents>0) {
            $lines[]=['role'=>'finished_goods','debitCents'=>$receivedCents,'creditCents'=>0];
            $lines[]=['role'=>'work_in_progress','debitCents'=>0,'creditCents'=>$receivedCents];
        }
        $debit=array_sum(array_column($lines,'debitCents'));$credit=array_sum(array_column($lines,'creditCents'));
        self::require($debit===$credit);
        return ['valueScale'=>100000000,'materialValue'=>$material,'totalValue'=>$total,'receivedValue'=>$received,
            'wipValue'=>$total-$received,'materialCents'=>$materialCents,'laborCents'=>$laborCents,'overheadCents'=>$overheadCents,
            'totalCents'=>$totalCents,'receivedCents'=>$receivedCents,'wipCents'=>$totalCents-$receivedCents,
            'wipRoundingResidualValue'=>($total-$received)-($totalCents-$receivedCents)*1000000,
            'lines'=>$lines,'totalDebitCents'=>$debit,'totalCreditCents'=>$credit,
            'cumulativeOnly'=>true,'syntheticOnly'=>true,'postingAllowed'=>false];
    }
}
