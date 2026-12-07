<?php

namespace Tests\Feature;

use App\Domain\Accounting\SyntheticReverseChargeProjection as Projection;
use DomainException;
use PHPUnit\Framework\TestCase;

final class SyntheticReverseChargeProjectionTest extends TestCase
{
    private function source(string $ref='SYN-RC-1',string $kind='eu_goods_acquisition',string $country='DE'): array
    {
        return ['reference'=>$ref,'supplierReference'=>'SYN-PART-1','supplierCountry'=>$country,
            'kind'=>$kind,'invoiceDate'=>'2026-10-28','taxDate'=>'2026-11-02','currency'=>'EUR','lines'=>[
                ['lineNo'=>1,'baseCents'=>10000,'ratePermille'=>220,'deductionBps'=>10000],
                ['lineNo'=>2,'baseCents'=>10000,'ratePermille'=>95,'deductionBps'=>5000],
                ['lineNo'=>3,'baseCents'=>10000,'ratePermille'=>50,'deductionBps'=>0],
            ]];
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Invalid fixture accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    public function test_mixed_rates_and_deduction_balance(): void
    {
        $source=$this->source();$r=Projection::project($source);
        $this->assertSame(30000,$r['supplierPayableCents']);
        $this->assertSame(3650,$r['outputVatCents']);
        $this->assertSame(2675,$r['deductibleVatCents']);
        $this->assertSame(975,$r['nonDeductibleVatCents']);
        $this->assertSame(975,$r['netVatCents']);
        $this->assertSame(33650,$r['totalDebitCents']);
        $this->assertSame(33650,$r['totalCreditCents']);
        $this->assertSame(30975,$r['journalRoles'][0]['debitCents']);
        $this->assertSame(30000,$r['journalRoles'][1]['creditCents']);
        $this->assertFalse($r['postingAllowed']);$this->assertFalse($r['submissionAllowed']);
        $source['lines']=array_reverse($source['lines']);
        $this->assertSame($r,Projection::project($source));
        $source['lines']=[['lineNo'=>1,'baseCents'=>10,'ratePermille'=>50,'deductionBps'=>5000]];
        $tiny=Projection::project($source);
        $this->assertSame(1,$tiny['outputVatCents']);
        $this->assertSame(1,$tiny['deductibleVatCents']);
    }

    public function test_period_and_classification_are_declared_not_inferred(): void
    {
        $a=$this->source();
        $b=$this->source('SYN-RC-2','eu_services_received','EL');
        $b['lines']=[['lineNo'=>1,'baseCents'=>20000,'ratePermille'=>220,'deductionBps'=>10000]];
        $c=$this->source('SYN-RC-3','domestic_reverse_charge','SI');
        $c['lines']=[['lineNo'=>1,'baseCents'=>10000,'ratePermille'=>220,'deductionBps'=>0]];
        $p=Projection::period([$a,$b,$c],'2026-11-01','2026-11-30');
        $this->assertSame(60000,$p['totals']['baseCents']);
        $this->assertSame(10250,$p['totals']['outputVatCents']);
        $this->assertSame(7075,$p['totals']['deductibleVatCents']);
        $this->assertSame(3175,$p['netVatCents']);
        $this->assertSame(4400,$p['byKindAndCountry']['eu_services_received:GR']['outputVatCents']);
        $this->assertSame(2200,$p['byKindAndCountry']['domestic_reverse_charge:SI']['nonDeductibleVatCents']);
        $this->assertFalse($p['completeReturn']);
        $this->assertSame($p,Projection::period([$c,$a,$b],'2026-11-01','2026-11-30'));
        $this->assertSame('quarter',Projection::period([$a],'2026-10-01','2026-12-31')['periodType']);
        $this->denied(fn()=>Projection::period([$a,$a],'2026-11-01','2026-11-30'));
        $this->denied(fn()=>Projection::period([$a],'2026-10-01','2026-10-31'));
        $this->denied(fn()=>Projection::period([$a],'2026-11-01','2027-01-31'));
        foreach ([
            ['supplierCountry'=>'SI'],['supplierCountry'=>'US'],['supplierCountry'=>'GB'],
            ['currency'=>'USD'],['reference'=>'REAL-1'],['supplierReference'=>'DE123456789'],
            ['kind'=>'unknown'],['taxDate'=>'2026-02-30'],['invoiceDate'=>'2026-13-01'],
        ] as $change) $this->denied(fn()=>Projection::project(array_replace($a,$change)));
        foreach ([['baseCents'=>-100],['baseCents'=>1.5],['ratePermille'=>0],['deductionBps'=>10001]] as $change) {
            $bad=$a;$bad['lines'][0]=array_replace($bad['lines'][0],$change);
            $this->denied(fn()=>Projection::project($bad));
        }
        $bad=$a;$bad['lines'][1]['lineNo']=1;
        $this->denied(fn()=>Projection::project($bad));
        $this->denied(fn()=>Projection::project($a+['realData'=>true]));
    }
}
