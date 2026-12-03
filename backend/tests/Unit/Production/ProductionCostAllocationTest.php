<?php

namespace Tests\Unit\Production;

use App\Domain\Production\ProductionCostAllocation;
use PHPUnit\Framework\TestCase;

final class ProductionCostAllocationTest extends TestCase
{
    public function test_normal_and_abnormal_scrap_and_receipt_residual(): void
    {
        $a=ProductionCostAllocation::project(100,3,1,1,0,1);
        $b=ProductionCostAllocation::project(100,3,1,1,1,2);
        $this->assertSame(25,$a['abnormalScrapValue']);
        $this->assertSame(75,$a['goodOutputValue']);
        $this->assertSame(25,$a['receiptValue']);
        $this->assertSame(50,$b['receiptValue']);
        $this->assertSame(0,$b['remainingOutputValue']);
        $first=ProductionCostAllocation::project(10,3,0,0,0,1);
        $second=ProductionCostAllocation::project(10,3,0,0,1,1);
        $third=ProductionCostAllocation::project(10,3,0,0,2,1);
        $this->assertSame([3,4,3],[$first['receiptValue'],$second['receiptValue'],$third['receiptValue']]);
        $this->assertFalse($third['posted']);$this->assertFalse($third['stockChanged']);
        $all=ProductionCostAllocation::project(100000000000000000,0,0,10000,0,0);
        $this->assertSame(100000000000000000,$all['abnormalScrapValue']);
        $this->assertSame(0,$all['goodOutputValue']);
        $max=ProductionCostAllocation::project(100000000000000000,9999,0,1,0,9999);
        $this->assertSame(100000000000000000,$max['receiptValue']+$max['abnormalScrapValue']);
    }

    public function test_invalid_completed_batch_or_receipt_is_denied(): void
    {
        foreach ([[10,0,1,0,0,0],[10,3,0,0,2,2],[-1,3,0,0,0,1],[10,0,0,0,0,0]] as $args) {
            try {ProductionCostAllocation::project(...$args);$this->fail('Invalid allocation accepted');}
            catch (\DomainException) {$this->assertTrue(true);}
        }
    }
}
