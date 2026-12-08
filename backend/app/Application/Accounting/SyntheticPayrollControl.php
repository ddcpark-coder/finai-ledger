<?php

declare(strict_types=1);

namespace App\Application\Accounting;

use DateTimeImmutable;
use DomainException;

/**
 * Pure synthetic monthly time/absence/gross-control arithmetic.
 * No authentication, persistence, legal rates, journal or payment operation.
 */
final class SyntheticPayrollControl
{
    private function require(bool $valid): void
    {
        if (!$valid) {
            throw new DomainException('Invalid synthetic payroll evidence.');
        }
    }

    private function integer(mixed $value, int $min, int $max): int
    {
        $this->require(is_int($value) && $value >= $min && $value <= $max);
        return $value;
    }

    private function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('/\ASYN-[A-Z0-9-]{1,48}\z/D', $value) === 1;
    }

    public function preview(string $company, string $employee, string $month, array $days,
        int $hourlyCents, int $overtimeFactorBps): array
    {
        $this->require($this->reference($company) && $this->reference($employee));
        $this->require(preg_match('/\A20[0-9]{2}-(0[1-9]|1[0-2])\z/D', $month) === 1);
        $start = new DateTimeImmutable($month.'-01');
        $count = (int) $start->format('t');
        $this->require(array_is_list($days) && count($days) === $count);
        $this->integer($hourlyCents, 1, 100000);
        $this->integer($overtimeFactorBps, 10000, 30000);

        $keys = ['scheduledMinutes','regularMinutes','paidAbsenceMinutes','unpaidAbsenceMinutes','overtimeMinutes'];
        $totals = array_fill_keys($keys, 0);
        $normalized = [];
        foreach ($days as $day) {
            $this->require(is_array($day) && count($day) === 8 &&
                ($day['company'] ?? null) === $company && ($day['employee'] ?? null) === $employee);
            $date = $day['date'] ?? null;
            $this->require(is_string($date) && preg_match('/\A'.preg_quote($month,'/').'-[0-9]{2}\z/D', $date) === 1);
            $n = (int) substr($date, -2);
            $this->require($n >= 1 && $n <= $count && !isset($normalized[$date]));
            $row = ['company'=>$company,'employee'=>$employee,'date'=>$date];
            foreach ($keys as $key) {
                $row[$key] = $this->integer($day[$key] ?? null, 0, 1440);
                $totals[$key] += $row[$key];
            }
            $this->require($row['regularMinutes'] + $row['paidAbsenceMinutes'] +
                $row['unpaidAbsenceMinutes'] === $row['scheduledMinutes'] &&
                $row['scheduledMinutes'] + $row['overtimeMinutes'] <= 1440);
            $normalized[$date] = $row;
        }
        ksort($normalized, SORT_STRING);
        // Round half up once per monthly component, not per daily row.
        $base = intdiv(($totals['regularMinutes'] + $totals['paidAbsenceMinutes']) * $hourlyCents + 30, 60);
        $overtime = intdiv($totals['overtimeMinutes'] * $hourlyCents * $overtimeFactorBps + 300000, 600000);
        $body = [
            'company'=>$company,'employee'=>$employee,'month'=>$month,
            'hourlyCents'=>$hourlyCents,'overtimeFactorBps'=>$overtimeFactorBps,
            'days'=>array_values($normalized),'totals'=>$totals,
            'baseCents'=>$base,'overtimeCents'=>$overtime,'illustrativeGrossCents'=>$base+$overtime,
            'syntheticOnly'=>true,'statutoryCalculation'=>false,'postingAllowed'=>false,'paymentAllowed'=>false,
        ];
        return $body + ['snapshot'=>hash('sha256', json_encode($body, JSON_THROW_ON_ERROR))];
    }
}
