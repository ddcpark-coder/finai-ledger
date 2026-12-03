<?php

namespace App\Domain\Production;

/** Input is the verified bounded CapacityCalendar projection, not raw user data. */
final class CapacityDashboard
{
    public static function project(array $calendar): array
    {
        $totals=['machine'=>['capacityMinutes'=>0,'busyMinutes'=>0,'resourceCount'=>0],
            'center'=>['capacityMinutes'=>0,'busyMinutes'=>0,'resourceCount'=>0]];
        foreach ($calendar['resources'] as $resource) {
            $kind=$resource['kind'];
            $totals[$kind]['capacityMinutes']+=$resource['capacityMinutes'];
            $totals[$kind]['busyMinutes']+=$resource['busyMinutes'];
            $totals[$kind]['resourceCount']++;
        }
        foreach ($totals as &$total) {
            $cap=$total['capacityMinutes'];$busy=$total['busyMinutes'];
            $total['freeMinutes']=$cap-$busy;
            $total['utilizationBasisPoints']=$cap===0?null:intdiv($busy*10000+intdiv($cap,2),$cap);
        }
        unset($total);
        $rows=[];$count=0;
        foreach ($calendar['days'] as $day) {
            $count+=count($day['operations']);
            foreach ($day['resources'] as $resource) {
                if ($resource['kind']!=='machine') continue;
                $ops=array_values(array_filter($day['operations'],fn($op)=>$op['machine']===$resource['code']));
                $rows[]=['date'=>$day['date'],'machine'=>$resource['code'],'shifts'=>$resource['shifts'],
                    'operations'=>$ops,'utilizationBasisPoints'=>$resource['utilizationBasisPoints']];
            }
        }
        return ['timezone'=>'UTC','days'=>count($calendar['days']),'operationCount'=>$count,
            'totals'=>$totals,'ganttRows'=>$rows,'plannedOnly'=>true];
    }
}
