<?php

namespace App\Domain\Production;

final class MaintenancePlan
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid or conflicting synthetic maintenance plan.');
    }

    /** Fixed UTC intervals, exclusive machine and center, no actual maintenance booking. */
    public static function normalize(array $entries,array $catalog): array
    {
        self::require(array_is_list($entries) && count($entries)<=200);
        $out=[];$seen=[];
        foreach ($entries as $e) {
            self::require(is_array($e) && count($e)===6 && is_string($e['reference']??null) &&
                (bool)preg_match('/^SYN-MT-[0-9]{1,12}$/D',$e['reference']) && !isset($seen[$e['reference']]) &&
                is_string($e['machine']??null) && is_string($e['date']??null) &&
                (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$e['date']) &&
                is_int($e['start']??null) && is_int($e['end']??null) && $e['start']>=0 &&
                $e['start']<$e['end'] && $e['end']<=1440 &&
                in_array($e['kind']??null,['inspection','preventive','repair'],true));
            $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$e['date'],new \DateTimeZone('UTC'));
            self::require($date!==false && $date->format('Y-m-d')===$e['date']);
            $m=$catalog['machines'][$e['machine']]??null;
            self::require($m!==null && $m['active']===true && ($catalog['centers'][$m['center']]['active']??false)===true);
            $row=['reference'=>$e['reference'],'machine'=>$e['machine'],'center'=>$m['center'],
                'date'=>$e['date'],'start'=>$e['start'],'end'=>$e['end'],'kind'=>$e['kind']];
            foreach ($out as $other) self::noOverlap($row,$other);
            $seen[$e['reference']]=true;$out[]=$row;
        }
        usort($out,fn($a,$b)=>[$a['date'],$a['start'],$a['reference']]<=>[$b['date'],$b['start'],$b['reference']]);
        return $out;
    }

    public static function validateCalendar(array $entries,array $calendar): void
    {
        foreach ($calendar['days'] as $day)
            foreach ($day['operations'] as $op)
                foreach ($entries as $entry) self::noOverlap($entry,$op+['date'=>$day['date']]);
    }

    /** Separate net-capacity projection; original gross calendar remains immutable. */
    public static function netCapacity(array $entries,array $calendar): array
    {
        self::validateCalendar($entries,$calendar);
        $days=[];$totals=[];
        foreach ($calendar['days'] as $day) {
            $resources=[];
            foreach ($day['resources'] as $r) {
                $code=$r['code'];$blocked=0;$free=$r['freeIntervals'];
                foreach ($entries as $e) {
                    if ($e['date']!==$day['date'] || !in_array($code,[$e['machine'],$e['center']],true)) continue;
                    $next=[];
                    foreach ($free as $slot) {
                        $start=max($slot['start'],$e['start']);$end=min($slot['end'],$e['end']);
                        if ($start>=$end) {$next[]=$slot;continue;}
                        $blocked+=$end-$start;
                        if ($slot['start']<$start) $next[]=['start'=>$slot['start'],'end'=>$start];
                        if ($end<$slot['end']) $next[]=['start'=>$end,'end'=>$slot['end']];
                    }
                    $free=$next;
                }
                $net=$r['capacityMinutes']-$blocked;$busy=$r['busyMinutes'];
                self::require($net>=$busy);
                $resources[]=['code'=>$code,'kind'=>$r['kind'],'grossMinutes'=>$r['capacityMinutes'],
                    'maintenanceMinutes'=>$blocked,'netMinutes'=>$net,'busyMinutes'=>$busy,'freeMinutes'=>$net-$busy,
                    'freeIntervals'=>$free,'utilizationBasisPoints'=>$net?intdiv($busy*10000+intdiv($net,2),$net):null];
                $totals[$code]??=['code'=>$code,'kind'=>$r['kind'],'grossMinutes'=>0,'maintenanceMinutes'=>0,'netMinutes'=>0,'busyMinutes'=>0];
                foreach (['grossMinutes'=>$r['capacityMinutes'],'maintenanceMinutes'=>$blocked,'netMinutes'=>$net,'busyMinutes'=>$busy] as $k=>$v)
                    $totals[$code][$k]+=$v;
            }
            $days[]=['date'=>$day['date'],'resources'=>$resources];
        }
        ksort($totals);
        foreach ($totals as &$r) {
            $r['freeMinutes']=$r['netMinutes']-$r['busyMinutes'];
            $r['utilizationBasisPoints']=$r['netMinutes']?intdiv($r['busyMinutes']*10000+intdiv($r['netMinutes'],2),$r['netMinutes']):null;
        }
        unset($r);
        return ['days'=>$days,'resources'=>array_values($totals),'syntheticOnly'=>true,'booked'=>false];
    }

    private static function noOverlap(array $a,array $b): void
    {
        self::require($a['date']!==$b['date'] || ($a['machine']!==$b['machine'] && $a['center']!==$b['center']) ||
            $a['end']<=$b['start'] || $a['start']>=$b['end']);
    }
}
