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
}
