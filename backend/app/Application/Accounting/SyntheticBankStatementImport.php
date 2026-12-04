<?php

declare(strict_types=1);

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Bounded QA-only import. Never creates a payment, allocation, or journal. */
final class SyntheticBankStatementImport
{
    /** @param list<array{transactionId:string,bookedOn:string,amountCents:int}> $rows */
    public function import(int $company, int $actor, string $account, array $rows): array
    {
        if (! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('finai.synthetic_bank_statement_import_enabled') !== true
            || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new DomainException('Synthetic bank statement import is unavailable.');
        }

        LedgerPostingGuard::requireWriter($company, $actor);
        $privilegedWithoutMfa = DB::table('company_user as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')->where('m.company_id', $company)
            ->where('m.user_id', $actor)->whereIn('r.key', ['owner', 'admin'])
            ->whereNull('u.two_factor_confirmed_at')->exists();
        if ($privilegedWithoutMfa) {
            throw new DomainException('Synthetic bank statement import is unavailable.');
        }

        if (! preg_match('/^SYN-BANK-[1-9][0-9]{0,11}$/D', $account)
            || ! array_is_list($rows) || count($rows) < 1 || count($rows) > 100) {
            throw new DomainException('Invalid synthetic statement account or batch size.');
        }

        return DB::transaction(function () use ($company, $account, $rows): array {
            $result = ['inserted' => 0, 'duplicates' => 0];
            foreach ($rows as $row) {
                if (! $this->validRow($row)) {
                    throw new DomainException('Invalid synthetic bank transaction.');
                }
                $identity = ['company_id' => $company, 'account_ref' => $account, 'transaction_ref' => $row['transactionId']];
                $existing = DB::table('qa_bank_transactions')->where($identity)->first();
                if ($existing === null) {
                    DB::table('qa_bank_transactions')->insert($identity + [
                        'booked_on' => $row['bookedOn'],
                        'amount_cents' => $row['amountCents'],
                    ]);
                    $result['inserted']++;
                    continue;
                }
                if ($existing->booked_on !== $row['bookedOn'] || (int) $existing->amount_cents !== $row['amountCents']) {
                    throw new DomainException('Conflicting synthetic bank transaction identity.');
                }
                $result['duplicates']++;
            }
            return $result;
        });
    }

    private function validRow(mixed $row): bool
    {
        if (! is_array($row) || count($row) !== 3
            || ! is_string($row['transactionId'] ?? null) || ! preg_match('/^SYN-TXN-[1-9][0-9]{0,11}$/D', $row['transactionId'])
            || ! is_string($row['bookedOn'] ?? null) || ! preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $row['bookedOn'])
            || ! is_int($row['amountCents'] ?? null) || $row['amountCents'] === 0
            || $row['amountCents'] < -1_000_000_000 || $row['amountCents'] > 1_000_000_000) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $row['bookedOn']));
        return checkdate($month, $day, $year);
    }
}
