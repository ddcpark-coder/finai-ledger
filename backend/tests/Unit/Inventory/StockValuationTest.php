<?php

namespace Tests\Unit\Inventory;

use App\Domain\Inventory\StockValuation;
use PHPUnit\Framework\TestCase;

final class StockValuationTest extends TestCase
{
    public function test_weighted_receipt_and_transfer_preserve_value(): void
    {
        $opening=StockValuation::opening(100000,100000);
        $receipt=StockValuation::receipt($opening['quantity'],$opening['value'],50000,160000);
        $this->assertSame(['quantity'=>150000,'value'=>18000000000,'averageCost'=>120000],$receipt['after']);
        $transfer=StockValuation::transfer(150000,18000000000,20000,1600000000,40000);
        $this->assertSame(['quantity'=>110000,'value'=>13200000000,'averageCost'=>120000],$transfer['fromAfter']);
        $this->assertSame(['quantity'=>60000,'value'=>6400000000,'averageCost'=>106667],$transfer['toAfter']);
        $this->assertSame(4800000000,$transfer['transferredValue']);
        $this->assertSame(19600000000,$transfer['totalValueBefore']);
        $this->assertSame($transfer['totalValueBefore'],$transfer['totalValueAfter']);
    }

    public function test_rounding_residual_and_large_integer_values(): void
    {
        $first=StockValuation::issue(3,10,1);
        $this->assertSame(3,$first['issuedValue']);
        $second=StockValuation::issue($first['after']['quantity'],$first['after']['value'],1);
        $third=StockValuation::issue($second['after']['quantity'],$second['after']['value'],1);
        $this->assertSame(10,$first['issuedValue']+$second['issuedValue']+$third['issuedValue']);
        $this->assertSame(['quantity'=>0,'value'=>0,'averageCost'=>null],$third['after']);
        $large=StockValuation::issue(1000000000,99999999999999999,999999999);
        $this->assertSame(99999999999999999,$large['issuedValue']+$large['after']['value']);
        $this->assertSame(1,$large['after']['quantity']);
    }

    public function test_invalid_inputs_are_rejected(): void
    {
        foreach ([
            fn()=>StockValuation::opening(1,null),
            fn()=>StockValuation::opening(-1,1),
            fn()=>StockValuation::opening(1,100000001),
            fn()=>StockValuation::state(0,1),
            fn()=>StockValuation::issue(1,1,2),
            fn()=>StockValuation::receipt(1000000000,0,1,0),
            fn()=>StockValuation::transfer(5,20,1000000000,0,1),
        ] as $action) {
            try {$action();$this->fail('Invalid valuation accepted.');}
            catch (\DomainException) {$this->assertTrue(true);}
        }
    }
}
