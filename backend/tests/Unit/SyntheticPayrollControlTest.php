<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Accounting\SyntheticPayrollControl;
use DomainException;
use PHPUnit\Framework\TestCase;

final class SyntheticPayrollControlTest extends TestCase
{
    private function days(): array
    {
        $rows = [];
        for ($i=1; $i<=30; $i++) {
            $rows[] = ['company'=>'SYN-COMPANY-1','employee'=>'SYN-EMPLOYEE-1',
                'date'=>sprintf('2026-11-%02d',$i),'scheduledMinutes'=>0,
                'regularMinutes'=>0,'paidAbsenceMinutes'=>0,'unpaidAbsenceMinutes'=>0,'overtimeMinutes'=>0];
        }
        $rows[0] = array_replace($rows[0],['scheduledMinutes'=>480,'regularMinutes'=>360,
            'paidAbsenceMinutes'=>60,'unpaidAbsenceMinutes'=>60,'overtimeMinutes'=>90]);
        return $rows;
    }

    private function calculate(array $rows, int $rate=1000, int $factor=15000): array
    {
        return (new SyntheticPayrollControl())->preview('SYN-COMPANY-1','SYN-EMPLOYEE-1','2026-11',$rows,$rate,$factor);
    }

    public function test_exact_monthly_components_and_canonical_snapshot(): void
    {
        $rows = $this->days();
        $result = $this->calculate($rows);
        self::assertSame(7000,$result['baseCents']);
        self::assertSame(2250,$result['overtimeCents']);
        self::assertSame(9250,$result['illustrativeGrossCents']);
        self::assertSame(60,$result['totals']['unpaidAbsenceMinutes']);
        self::assertFalse($result['statutoryCalculation']);
        self::assertFalse($result['postingAllowed']);
        self::assertFalse($result['paymentAllowed']);
        self::assertSame($result['snapshot'],$this->calculate(array_reverse($rows))['snapshot']);
        self::assertNotSame($result['snapshot'],$this->calculate($rows,1001)['snapshot']);
    }

    public function test_half_cent_rounding(): void
    {
        $rows = $this->days();
        $rows[0] = array_replace($rows[0],['scheduledMinutes'=>1,'regularMinutes'=>1,
            'paidAbsenceMinutes'=>0,'unpaidAbsenceMinutes'=>0,'overtimeMinutes'=>1]);
        $result = $this->calculate($rows,30,10000);
        self::assertSame(1,$result['baseCents']);
        self::assertSame(1,$result['overtimeCents']);
    }

    public function test_invalid_or_incomplete_evidence_is_rejected(): void
    {
        $original = $this->days();
        $cases = [array_slice($original,1)];
        foreach ([
            ['company'=>'SYN-OTHER'],['employee'=>'SYN-OTHER'],['date'=>'2026-11-31'],
            ['date'=>'2026-11-02'],['regularMinutes'=>361],['overtimeMinutes'=>1000],
            ['paidAbsenceMinutes'=>-1],['regularMinutes'=>'360'],['unexpected'=>1],
        ] as $change) {
            $copy=$original;
            $copy[0]=array_replace($copy[0],$change);
            $cases[]=$copy;
        }
        foreach ($cases as $rows) {
            try {
                $this->calculate($rows);
                self::fail('Invalid evidence accepted.');
            } catch (DomainException) {
                self::assertTrue(true);
            }
        }
        foreach ([[0,15000],[1000,9999],[1000,30001]] as [$rate,$factor]) {
            try {
                $this->calculate($original,$rate,$factor);
                self::fail('Invalid declared rate accepted.');
            } catch (DomainException) {
                self::assertTrue(true);
            }
        }
    }
}
