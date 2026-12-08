<?php

namespace Tests\Feature;

use App\Domain\Accounting\SyntheticFxProjection;
use DomainException;
use PHPUnit\Framework\TestCase;

final class SyntheticFxProjectionTest extends TestCase
{
    private function project(string $direction,int $closing=950000,int $settlement=920000,int $carrying=90000): array
    {
        return SyntheticFxProjection::project('SYN-FX-1','USD',$direction,100000,900000,$carrying,$closing,$settlement,
            '2026-11-01','2026-12-31','2027-01-15');
    }

    public function test_receivable_and_payable_revaluation_and_settlement(): void
    {
        $r=$this->project('receivable');
        $this->assertSame(95000,$r['closingEurCents']);
        $this->assertSame(92000,$r['settlementEurCents']);
        $this->assertSame(5000,$r['closingGainLossCents']);
        $this->assertSame(-3000,$r['settlementGainLossCents']);
        $this->assertSame(2000,$r['totalGainLossCents']);
        $this->assertSame([
            ['role'=>'receivable','debitCents'=>5000,'creditCents'=>0],
            ['role'=>'fx_gain','debitCents'=>0,'creditCents'=>5000],
        ],$r['closingProposal']);
        $this->assertSame([
            ['role'=>'bank','debitCents'=>92000,'creditCents'=>0],
            ['role'=>'receivable','debitCents'=>0,'creditCents'=>95000],
            ['role'=>'fx_loss','debitCents'=>3000,'creditCents'=>0],
        ],$r['settlementProposal']);
        $p=$this->project('payable');
        $this->assertSame(-5000,$p['closingGainLossCents']);
        $this->assertSame(3000,$p['settlementGainLossCents']);
        $this->assertSame(-2000,$p['totalGainLossCents']);
        $this->assertSame([
            ['role'=>'payable','debitCents'=>0,'creditCents'=>5000],
            ['role'=>'fx_loss','debitCents'=>5000,'creditCents'=>0],
        ],$p['closingProposal']);
        $this->assertSame([
            ['role'=>'bank','debitCents'=>0,'creditCents'=>92000],
            ['role'=>'payable','debitCents'=>95000,'creditCents'=>0],
            ['role'=>'fx_gain','debitCents'=>0,'creditCents'=>3000],
        ],$p['settlementProposal']);
        $this->assertSame($r,$this->project('receivable'));
        $this->assertFalse($r['ratesVerified']);
        $this->assertFalse($r['postingAllowed']);
        $zero=$this->project('payable',900000,900000);
        $this->assertSame([],$zero['closingProposal']);
        $this->assertCount(2,$zero['settlementProposal']);
        $this->assertSame(0,$zero['totalGainLossCents']);
        $tiny=SyntheticFxProjection::project('SYN-FX-2','CHF','receivable',1,500000,1,1500000,500000,
            '2026-11-01','2026-12-31','2027-01-01');
        $this->assertSame(2,$tiny['closingEurCents']);
        $this->assertSame(0,$tiny['totalGainLossCents']);
    }

    public function test_invalid_declared_evidence_is_rejected(): void
    {
        foreach ([
            fn()=>$this->project('other'),
            fn()=>$this->project('receivable',950000,920000,90001),
            fn()=>$this->project('receivable',0),
            fn()=>$this->project('payable',10000001),
            fn()=>SyntheticFxProjection::project('SYN-FX-1','EUR','receivable',100000,900000,90000,950000,920000,
                '2026-11-01','2026-12-31','2027-01-15'),
            fn()=>SyntheticFxProjection::project('SYN-FX-1','USD','receivable',100000,900000,90000,950000,920000,
                '2026-11-31','2026-12-31','2027-01-15'),
        ] as $invalid) {
            try {$invalid();$this->fail('Invalid FX evidence accepted.');}
            catch (DomainException) {$this->assertTrue(true);}
        }
    }
}
