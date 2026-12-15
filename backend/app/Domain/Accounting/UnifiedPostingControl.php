<?php
declare(strict_types=1);

namespace App\Domain\Accounting;

use DomainException;

/** Pure integer-cent control for a future common posting adapter.
 * Does not post, assign statutory accounts, or bypass existing ledger guards.
 */
final class UnifiedPostingControl
{
    private const LIMIT = 9007199254740991;

    public static function summarize(array $entries): array
    {
        if (!array_is_list($entries) || !$entries || count($entries)>10000) {
            throw new DomainException('Invalid posting batch.');
        }
        $accounts = $sources = [];
        $total = 0;
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new DomainException('Invalid posting.');
            }
            $source = $entry['source'] ?? null;
            $debit = $entry['debit'] ?? null;
            $credit = $entry['credit'] ?? null;
            $amount = $entry['amount_cents'] ?? null;
            foreach ([$source,$debit,$credit] as $code) {
                if (!is_string($code) || !preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/D',$code)) {
                    throw new DomainException('Invalid posting identifier.');
                }
            }
            if ($debit === $credit || !is_int($amount) || $amount<1 || $amount>self::LIMIT-$total) {
                throw new DomainException('Invalid posting amount.');
            }
            $key = $source.'|'.$debit.'|'.$credit;
            if (isset($sources[$key])) {
                throw new DomainException('Duplicate posting line.');
            }
            $sources[$key] = true;
            $total += $amount;
            $accounts[$debit] = ($accounts[$debit] ?? 0)+$amount;
            $accounts[$credit] = ($accounts[$credit] ?? 0)-$amount;
        }
        ksort($accounts);
        if (array_sum($accounts)!==0) {
            throw new DomainException('Unbalanced posting.');
        }
        return ['balances'=>$accounts,'debit_cents'=>$total,'credit_cents'=>$total,'lines'=>count($entries)];
    }
}
