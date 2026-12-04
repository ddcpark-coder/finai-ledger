<?php

namespace App\Domain\Production;

/** Synthetic semantic accounting events, not actual account mappings or postings. */
final class ProductionJournalEvents
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid synthetic production accounting event sequence.');
    }

    /** Source events must be ordered, immutable and verified by the application boundary. */
    public static function project(int $company,string $order,string $orderSnapshot,array $sources): array
    {
        self::require($company>0 && (bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$order) &&
            (bool)preg_match('/^[a-f0-9]{64}$/D',$orderSnapshot) && array_is_list($sources) && count($sources)<=140);
        $material=0;$labor=0;$overhead=0;$total=0;$received=0;
        $prior=ProductionJournalProjection::project(0,0,0,0,0);
        $seen=[];$events=[];$previous=null;
        foreach ($sources as $s) {
            self::require(is_string($s['reference']??null) && !isset($seen[$s['reference']]) &&
                is_string($s['snapshot']??null) && (bool)preg_match('/^[a-f0-9]{64}$/D',$s['snapshot']) &&
                in_array($s['kind']??null,['stage','completion','receipt'],true));
            foreach (['materialValue','laborCents','overheadCents','totalValue','receivedValue'] as $key)
                self::require(is_int($s[$key]??null) && $s[$key]>=0 && $s[$key]<=intdiv(PHP_INT_MAX,256));
            self::require($s['kind']==='receipt'?
                ($s['materialValue']===0 && $s['laborCents']===0 && $s['overheadCents']===0 && $s['totalValue']===0):
                $s['receivedValue']<=$total-$received+$s['totalValue']);
            $material+=$s['materialValue'];$labor+=$s['laborCents'];$overhead+=$s['overheadCents'];
            $total+=$s['totalValue'];$received+=$s['receivedValue'];
            $now=ProductionJournalProjection::project($material,$labor,$overhead,$total,$received);
            $lines=[];
            foreach (['material_stock'=>'materialCents','labor_absorption'=>'laborCents','overhead_absorption'=>'overheadCents'] as $role=>$key) {
                $c=$now[$key]-$prior[$key];self::require($c>=0);
                if ($c>0) {
                    $lines[]=['role'=>'work_in_progress','debitCents'=>$c,'creditCents'=>0];
                    $lines[]=['role'=>$role,'debitCents'=>0,'creditCents'=>$c];
                }
            }
            $c=$now['receivedCents']-$prior['receivedCents'];self::require($c>=0);
            if ($c>0) {
                $lines[]=['role'=>'finished_goods','debitCents'=>$c,'creditCents'=>0];
                $lines[]=['role'=>'work_in_progress','debitCents'=>0,'creditCents'=>$c];
            }
            $debit=array_sum(array_column($lines,'debitCents'));$credit=array_sum(array_column($lines,'creditCents'));
            self::require($debit===$credit);
            $body=['companyId'=>$company,'order'=>$order,'orderSnapshot'=>$orderSnapshot,
                'sourceReference'=>$s['reference'],'sourceSnapshot'=>$s['snapshot'],'kind'=>$s['kind'],
                'previousEvent'=>$previous,'lines'=>$lines,'debitCents'=>$debit,'creditCents'=>$credit,
                'wipCentsAfter'=>$now['wipCents'],'wipValueAfter'=>$now['wipValue'],
                'zeroCentEvent'=>$debit===0,'syntheticOnly'=>true,'postingAllowed'=>false];
            $previous=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));
            $events[]=$body+['eventId'=>$previous];$prior=$now;$seen[$s['reference']]=true;
        }
        return ['events'=>$events,'projection'=>$prior,'lastEvent'=>$previous,'syntheticOnly'=>true,'postingAllowed'=>false];
    }
}
