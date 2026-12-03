<?php

namespace App\Domain\Production;

/** Bounded, non-booking UTC calendar over the existing daily capacity validator. */
final class CapacityCalendar
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid synthetic capacity calendar.');
    }

    /**
     * Days contain date, machines, centers, operations.
     * Each resource contains code and 1–8 disjoint shifts; each operation fits one shift
     * on both resources. Dates need not be consecutive. No overnight operation.
     */
    public static function project(array $days): array
    {
        self::require(array_is_list($days) && count($days)>=1 && count($days)<=31);
        $seen=[];$dates=[];$results=[];$totals=[];
        foreach ($days as $day) {
            self::require(is_array($day) && count($day)===4 && is_string($day['date']??null) &&
                !isset($dates[$day['date']]) && is_array($day['machines']??null) &&
                is_array($day['centers']??null) && is_array($day['operations']??null));
            $dates[$day['date']]=true;
            $shifts=[];$envelopes=[];
            foreach (['machines','centers'] as $kind) {
                $rows=$day[$kind];
                self::require(array_is_list($rows) && count($rows)>=1 && count($rows)<=100);
                $envelopes[$kind]=[];
                foreach ($rows as $row) {
                    self::require(is_array($row) && count($row)===2 && is_string($row['code']??null) &&
                        !isset($shifts[$row['code']]) && is_array($row['shifts']??null) &&
                        array_is_list($row['shifts']) && count($row['shifts'])>=1 && count($row['shifts'])<=8);
                    $slots=$row['shifts'];
                    foreach ($slots as $slot)
                        self::require(is_array($slot) && count($slot)===2 && is_int($slot['start']??null) &&
                            is_int($slot['end']??null) && $slot['start']>=0 && $slot['start']<$slot['end'] && $slot['end']<=1440);
                    usort($slots,fn($a,$b)=>$a['start']<=>$b['start']);
                    $last=-1;
                    foreach ($slots as $slot) {
                        self::require($slot['start']>=$last);$last=$slot['end'];
                    }
                    $shifts[$row['code']]=$slots;
                    $envelopes[$kind][]=['code'=>$row['code'],'start'=>$slots[0]['start'],'end'=>$last];
                }
            }
            $p=CapacitySchedule::project($day['date'],$envelopes['machines'],$envelopes['centers'],$day['operations']);
            foreach ($p['operations'] as $op) {
                self::require(!isset($seen[$op['reference']]));
                $seen[$op['reference']]=true;
                foreach ([$op['machine'],$op['center']] as $code) {
                    $fits=false;
                    foreach ($shifts[$code] as $slot)
                        if ($op['start']>=$slot['start'] && $op['end']<=$slot['end']) $fits=true;
                    self::require($fits);
                }
            }
            foreach ($p['resources'] as &$resource) {
                $code=$resource['code'];$capacity=0;$free=[];
                foreach ($shifts[$code] as $slot) {
                    $capacity+=$slot['end']-$slot['start'];
                    foreach ($resource['freeIntervals'] as $interval) {
                        $start=max($slot['start'],$interval['start']);$end=min($slot['end'],$interval['end']);
                        if ($start<$end) $free[]=['start'=>$start,'end'=>$end];
                    }
                }
                $busy=$resource['busyMinutes'];
                $resource['shifts']=$shifts[$code];
                $resource['capacityMinutes']=$capacity;
                $resource['freeMinutes']=$capacity-$busy;
                $resource['freeIntervals']=$free;
                $resource['utilizationBasisPoints']=self::utilization($busy,$capacity);
                $totals[$code]??=['code'=>$code,'kind'=>$resource['kind'],'capacityMinutes'=>0,'busyMinutes'=>0];
                $totals[$code]['capacityMinutes']+=$capacity;
                $totals[$code]['busyMinutes']+=$busy;
            }
            unset($resource);
            $results[]=$p;
        }
        usort($results,fn($a,$b)=>strcmp($a['date'],$b['date']));
        ksort($totals);
        foreach ($totals as &$total) {
            $total['freeMinutes']=$total['capacityMinutes']-$total['busyMinutes'];
            $total['utilizationBasisPoints']=self::utilization($total['busyMinutes'],$total['capacityMinutes']);
        }
        unset($total);
        return ['timezone'=>'UTC','days'=>$results,'resources'=>array_values($totals),'syntheticOnly'=>true,'booked'=>false];
    }

    private static function utilization(int $busy,int $capacity): int
    {
        return intdiv($busy*10000+intdiv($capacity,2),$capacity);
    }
}
