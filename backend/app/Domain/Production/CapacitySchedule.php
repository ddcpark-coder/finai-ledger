<?php

namespace App\Domain\Production;

/** Deterministic, single-day, single-shift synthetic capacity projection. */
final class CapacitySchedule
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid or overbooked capacity plan.');
    }

    /**
     * All times are integer minutes within one explicitly specified UTC day.
     * Each operation occupies both one machine and one work center exclusively.
     * No automatic scheduling, capacity reservation, or real production side effect.
     */
    public static function project(string $date,array $machines,array $centers,array $operations): array
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
        self::require($d!==false && $d->format('Y-m-d')===$date &&
            (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date) &&
            array_is_list($machines) && count($machines)>=1 && count($machines)<=100 &&
            array_is_list($centers) && count($centers)>=1 && count($centers)<=100 &&
            array_is_list($operations) && count($operations)<=200);
        $resources=[];
        foreach (['machine'=>$machines,'center'=>$centers] as $kind=>$rows) {
            foreach ($rows as $row) {
                self::require(is_array($row) && count($row)===3 && is_string($row['code']??null) &&
                    (bool)preg_match($kind==='machine'?'/^SYN-M-[0-9]{1,8}$/D':'/^SYN-WC-[0-9]{1,8}$/D',$row['code']) &&
                    is_int($row['start']??null) && is_int($row['end']??null) &&
                    $row['start']>=0 && $row['start']<$row['end'] && $row['end']<=1440 &&
                    !isset($resources[$row['code']]));
                $resources[$row['code']]=['kind'=>$kind,'start'=>$row['start'],'end'=>$row['end'],'intervals'=>[]];
            }
        }
        $seen=[];$orders=[];$schedule=[];
        foreach ($operations as $op) {
            self::require(is_array($op) && count($op)===6 && is_string($op['reference']??null) &&
                (bool)preg_match('/^SYN-OP-[0-9]{1,12}$/D',$op['reference']) && !isset($seen[$op['reference']]) &&
                is_string($op['order']??null) && (bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$op['order']) &&
                is_string($op['machine']??null) && is_string($op['center']??null) &&
                ($resources[$op['machine']]['kind']??null)==='machine' &&
                ($resources[$op['center']]['kind']??null)==='center' &&
                is_int($op['start']??null) && is_int($op['end']??null) && $op['start']>=0 &&
                $op['start']<$op['end'] && $op['end']<=1440);
            $seen[$op['reference']]=true;
            $interval=['reference'=>$op['reference'],'start'=>$op['start'],'end'=>$op['end']];
            foreach ([$op['machine'],$op['center']] as $code) {
                $resource=&$resources[$code];
                self::require($op['start']>=$resource['start'] && $op['end']<=$resource['end']);
                self::noOverlap($resource['intervals'],$interval);
                $resource['intervals'][]=$interval;
                unset($resource);
            }
            $orders[$op['order']]??=[];
            self::noOverlap($orders[$op['order']],$interval);
            $orders[$op['order']][]=$interval;
            $schedule[]=['reference'=>$op['reference'],'order'=>$op['order'],'machine'=>$op['machine'],
                'center'=>$op['center'],'start'=>$op['start'],'end'=>$op['end'],'minutes'=>$op['end']-$op['start']];
        }
        usort($schedule,fn($a,$b)=>[$a['start'],$a['reference']]<=>[$b['start'],$b['reference']]);
        ksort($resources);$loads=[];
        foreach ($resources as $code=>$r) {
            usort($r['intervals'],fn($a,$b)=>[$a['start'],$a['reference']]<=>[$b['start'],$b['reference']]);
            $busy=0;$cursor=$r['start'];$free=[];
            foreach ($r['intervals'] as $x) {
                if ($cursor<$x['start']) $free[]=['start'=>$cursor,'end'=>$x['start']];
                $busy+=$x['end']-$x['start'];$cursor=$x['end'];
            }
            if ($cursor<$r['end']) $free[]=['start'=>$cursor,'end'=>$r['end']];
            $capacity=$r['end']-$r['start'];
            $loads[]=['code'=>$code,'kind'=>$r['kind'],'capacityMinutes'=>$capacity,'busyMinutes'=>$busy,
                'freeMinutes'=>$capacity-$busy,'utilizationBasisPoints'=>intdiv($busy*10000+intdiv($capacity,2),$capacity),
                'freeIntervals'=>$free];
        }
        return ['date'=>$date,'timezone'=>'UTC','operations'=>$schedule,'resources'=>$loads,'syntheticOnly'=>true,'booked'=>false];
    }

    private static function noOverlap(array $existing,array $candidate): void
    {
        foreach ($existing as $x)
            self::require($candidate['end']<=$x['start'] || $candidate['start']>=$x['end']);
    }
}
