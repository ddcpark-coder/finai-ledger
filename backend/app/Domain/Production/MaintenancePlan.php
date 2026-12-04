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

    private static function noOverlap(array $a,array $b): void
    {
        self::require($a['date']!==$b['date'] || ($a['machine']!==$b['machine'] && $a['center']!==$b['center']) ||
            $a['end']<=$b['start'] || $a['start']>=$b['end']);
    }
}
