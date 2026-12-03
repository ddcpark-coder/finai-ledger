<?php

namespace Tests\Unit\Production;

use App\Domain\Production\CapacitySchedule;
use PHPUnit\Framework\TestCase;

final class CapacityScheduleTest extends TestCase
{
    private function machines(): array
    {
        return [['code'=>'SYN-M-1','start'=>480,'end'=>960],['code'=>'SYN-M-2','start'=>480,'end'=>960]];
    }
    private function centers(): array
    {
        return [['code'=>'SYN-WC-1','start'=>480,'end'=>960],['code'=>'SYN-WC-2','start'=>480,'end'=>960]];
    }
    private function op(string $ref,string $order,string $machine,string $center,int $start,int $end): array
    {
        return ['reference'=>'SYN-OP-'.$ref,'order'=>'SYN-VAL-WO-'.$order,'machine'=>'SYN-M-'.$machine,
            'center'=>'SYN-WC-'.$center,'start'=>$start,'end'=>$end];
    }
    public function test_capacity_load_and_free_intervals(): void
    {
        $a=$this->op('1','1','1','1',480,600);
        $b=$this->op('2','2','1','1',660,780);
        $c=$this->op('3','3','2','2',480,540);
        $p=CapacitySchedule::project('2026-12-03',$this->machines(),$this->centers(),[$b,$c,$a]);
        $this->assertSame(['SYN-OP-1','SYN-OP-3','SYN-OP-2'],array_column($p['operations'],'reference'));
        $m=$p['resources'][0];
        $this->assertSame('SYN-M-1',$m['code']);
        $this->assertSame(240,$m['busyMinutes']);
        $this->assertSame(240,$m['freeMinutes']);
        $this->assertSame(5000,$m['utilizationBasisPoints']);
        $this->assertSame([['start'=>600,'end'=>660],['start'=>780,'end'=>960]],$m['freeIntervals']);
        $this->assertFalse($p['booked']);
    }
    public function test_overlap_shift_boundary_duplicate_and_invalid_date_denied(): void
    {
        $a=$this->op('1','1','1','1',480,600);
        foreach ([
            $this->op('2','2','1','2',540,660),
            $this->op('2','2','2','1',540,660),
            $this->op('2','1','2','2',540,660),
            $this->op('2','2','2','2',450,500),
            $this->op('1','2','2','2',600,660),
        ] as $b) {
            try {CapacitySchedule::project('2026-12-03',$this->machines(),$this->centers(),[$a,$b]);$this->fail('Invalid schedule accepted');}
            catch (\DomainException) {$this->assertTrue(true);}
        }
        $p=CapacitySchedule::project('2026-12-03',$this->machines(),$this->centers(),[$a,$this->op('2','1','1','1',600,660)]);
        $this->assertSame(180,$p['resources'][0]['busyMinutes']);
        $this->expectException(\DomainException::class);
        CapacitySchedule::project('2026-02-30',$this->machines(),$this->centers(),[]);
    }
    public function test_calendar_aggregates_multiple_shifts_and_days_without_counting_breaks(): void
    {
        $resource=fn($code)=>['code'=>$code,'shifts'=>[['start'=>780,'end'=>960],['start'=>480,'end'=>720]]];
        $day=['date'=>'2026-12-03','machines'=>[$resource('SYN-M-1')],'centers'=>[$resource('SYN-WC-1')],
            'operations'=>[$this->op('1','1','1','1',480,600),$this->op('2','2','1','1',780,840)]];
        $second=$day;$second['date']='2026-12-04';$second['operations']=[$this->op('3','1','1','1',600,720)];
        $p=\App\Domain\Production\CapacityCalendar::project([$second,$day]);
        $this->assertSame(['2026-12-03','2026-12-04'],array_column($p['days'],'date'));
        $m=$p['days'][0]['resources'][0];
        $this->assertSame(420,$m['capacityMinutes']);
        $this->assertSame(180,$m['busyMinutes']);
        $this->assertSame([['start'=>600,'end'=>720],['start'=>840,'end'=>960]],$m['freeIntervals']);
        $this->assertSame(840,$p['resources'][0]['capacityMinutes']);
        $this->assertSame(300,$p['resources'][0]['busyMinutes']);
        $this->assertSame(3571,$p['resources'][0]['utilizationBasisPoints']);
        $this->assertFalse($p['booked']);
    }

    public function test_calendar_rejects_break_crossing_duplicate_dates_references_and_shifts(): void
    {
        $day=['date'=>'2026-12-03','machines'=>[['code'=>'SYN-M-1','shifts'=>[['start'=>480,'end'=>720],['start'=>780,'end'=>960]]]],
            'centers'=>[['code'=>'SYN-WC-1','shifts'=>[['start'=>480,'end'=>960]]]],
            'operations'=>[$this->op('1','1','1','1',480,600)]];
        $cross=$day;$cross['operations']=[$this->op('2','1','1','1',700,800)];
        $repeat=$day;$repeat['date']='2026-12-04';
        $overlap=$day;$overlap['machines'][0]['shifts'][1]['start']=700;
        foreach ([[$cross],[$day,$day],[$day,$repeat],[$overlap]] as $days) {
            try {\App\Domain\Production\CapacityCalendar::project($days);$this->fail('Invalid calendar accepted');}
            catch (\DomainException) {$this->assertTrue(true);}
        }
    }
}
