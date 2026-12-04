<?php

namespace App\Domain\Production;

final class ResourceCatalog
{
    private static function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid synthetic resource catalog.');
    }

    /** Fixed synthetic identifiers; no arbitrary names or real asset data. */
    public static function normalize(array $centers,array $machines): array
    {
        self::require(array_is_list($centers) && count($centers)>=1 && count($centers)<=100 &&
            array_is_list($machines) && count($machines)>=1 && count($machines)<=100);
        $c=[];$m=[];
        foreach ($centers as $row) {
            self::require(is_array($row) && count($row)===2 && is_string($row['code']??null) &&
                (bool)preg_match('/^SYN-WC-[0-9]{1,8}$/D',$row['code']) &&
                is_bool($row['active']??null) && !isset($c[$row['code']]));
            $c[$row['code']]=['code'=>$row['code'],'active'=>$row['active']];
        }
        foreach ($machines as $row) {
            self::require(is_array($row) && (count($row)===3 || (count($row)===4 && array_key_exists('rateCentsPerMinute',$row))) && is_string($row['code']??null) &&
                (bool)preg_match('/^SYN-M-[0-9]{1,8}$/D',$row['code']) &&
                is_string($row['center']??null) && isset($c[$row['center']]) &&
                is_bool($row['active']??null) && !isset($m[$row['code']]) &&
                (!$row['active'] || $c[$row['center']]['active']));
            $m[$row['code']]=['code'=>$row['code'],'center'=>$row['center'],'active'=>$row['active']];
            if (array_key_exists('rateCentsPerMinute',$row)) {
                self::require(is_int($row['rateCentsPerMinute']) && $row['rateCentsPerMinute']>=0 &&
                    $row['rateCentsPerMinute']<=100000);
                $m[$row['code']]['rateCentsPerMinute']=$row['rateCentsPerMinute'];
            }
        }
        ksort($c);ksort($m);
        return ['centers'=>$c,'machines'=>$m];
    }

    public static function validateCalendar(array $catalog,array $calendar): void
    {
        foreach ($calendar['days'] as $day) {
            foreach ($day['resources'] as $r) {
                $code=$r['code'];
                $entry=$r['kind']==='machine'?($catalog['machines'][$code]??null):($catalog['centers'][$code]??null);
                self::require($entry!==null && $entry['active']===true);
            }
            foreach ($day['operations'] as $op)
                self::require(($catalog['machines'][$op['machine']]['center']??null)===$op['center']);
        }
    }
}
