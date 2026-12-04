<?php

declare(strict_types=1);

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Bounded QA-only import and QA confirmation evidence; never creates a payment, allocation, or journal. */
final class SyntheticBankStatementImport
{
    /** @param list<array{transactionId:string,bookedOn:string,amountCents:int,reference?:string}> $rows */
    public function import(int $company, int $actor, string $account, array $rows): array
    {
        $this->requireEnabledWriter($company, $actor);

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
                $reference = array_key_exists('reference', $row) ? $this->syntheticReference($row['reference']) : null;
                $identity = ['company_id' => $company, 'account_ref' => $account, 'transaction_ref' => $row['transactionId']];
                $existing = DB::table('qa_bank_transactions')->where($identity)->first();
                if ($existing === null) {
                    DB::table('qa_bank_transactions')->insert($identity + [
                        'booked_on' => $row['bookedOn'],
                        'amount_cents' => $row['amountCents'],
                        'item_reference' => $reference,
                    ]);
                    $result['inserted']++;
                    continue;
                }
                if ($existing->booked_on !== $row['bookedOn'] || (int) $existing->amount_cents !== $row['amountCents']
                    || $existing->item_reference !== $reference) {
                    throw new DomainException('Conflicting synthetic bank transaction identity.');
                }
                $result['duplicates']++;
            }
            return $result;
        });
    }

    /** Return one possible partial or full receipt match; never reserve, allocate, or post. */
    public function suggest(int $company, int $actor, string $account, string $transaction, string $asOf): ?array
    {
        $this->requireEnabledWriter($company, $actor);
        if (! config('finai.synthetic_open_item_settlement_enabled', false)
            || ! preg_match('/^SYN-BANK-[1-9][0-9]{0,11}$/D', $account)
            || ! preg_match('/^SYN-TXN-[1-9][0-9]{0,11}$/D', $transaction) || ! $this->validDate($asOf)) {
            throw new DomainException('Synthetic bank suggestion is unavailable.');
        }

        return DB::transaction(function () use ($company, $actor, $account, $transaction, $asOf): ?array {
            $row = DB::table('qa_bank_transactions')->where([
                'company_id' => $company, 'account_ref' => $account, 'transaction_ref' => $transaction,
            ])->first();
            // The import fixture is EUR-only. This slice suggests positive receipts only.
            if ($row === null || (int) $row->amount_cents <= 0 || $row->item_reference === null || $row->booked_on > $asOf
                || DB::table('qa_bank_confirmations')->where('bank_transaction_id', $row->id)->exists()) {
                return null;
            }

            // Existing synthetic open items require a canonical SYN-OI reference.
            // Find at most two eligible identities; do not break ties with an amount heuristic.
            $ids = DB::table('open_items as i')->join('accounts as a', 'a.id', '=', 'i.account_id')
                ->where('i.company_id', $company)->where('a.company_id', $company)
                ->where('i.currency', 'EUR')->where('i.status', 'open')
                ->where('a.type', 'synthetic_receivable')->where('a.active', true)
                ->where('a.postable', true)->where('a.requires_open_item', true)
                ->where('i.reference', $row->item_reference)->orderBy('i.id')->limit(2)->pluck('i.id');
            if ($ids->count() !== 1) {
                return null;
            }

            try {
                $item = app(SyntheticOpenItemSettlement::class)->ageing($company, $actor, [(int) $ids[0]], $asOf)['rows'][0];
            } catch (DomainException) {
                // Incompatible source, effective date, or synthetic allocation history.
                return null;
            }
            $amount = (int) $row->amount_cents;
            if ($item['direction'] !== 'receivable' || $amount > $item['remainingCents']) {
                return null;
            }

            $proposal = [
                'companyId' => $company,
                'actorId' => $actor,
                'account' => $account,
                'asOf' => $asOf,
                'transactionId' => $transaction,
                'bookedOn' => $row->booked_on,
                'openItemId' => $item['id'],
                'reference' => $item['reference'],
                'currency' => 'EUR',
                'amountCents' => $amount,
                'openBalanceCents' => $item['remainingCents'],
                'projectedRemainingCents' => $item['remainingCents'] - $amount,
            ];
            return $proposal + ['snapshot' => hash('sha256', json_encode($proposal, JSON_THROW_ON_ERROR))];
        });
    }

    /** Explicit confirmation stores evidence only, not a reservation or financial record. */
    public function confirm(int $company, int $actor, string $account, string $transaction, string $asOf, string $snapshot): array
    {
        $this->requireEnabledWriter($company, $actor);
        if (! config('finai.synthetic_open_item_settlement_enabled', false)
            || ! preg_match('/^[a-f0-9]{64}$/D', $snapshot) || ! $this->validDate($asOf)) {
            throw new DomainException('Invalid synthetic confirmation.');
        }

        return DB::transaction(function () use ($company, $actor, $account, $transaction, $asOf, $snapshot): array {
            $row = DB::table('qa_bank_transactions')->where([
                'company_id' => $company, 'account_ref' => $account, 'transaction_ref' => $transaction,
            ])->first();
            if ($row === null) {
                throw new DomainException('Synthetic confirmation transaction unavailable.');
            }

            $existing = DB::table('qa_bank_confirmations')->where('bank_transaction_id', $row->id)->first();
            if ($existing !== null) {
                if ((int) $existing->actor_id !== $actor || $existing->as_of !== $asOf
                    || ! hash_equals($existing->snapshot, $snapshot)) {
                    throw new DomainException('Synthetic transaction already has distinct confirmation evidence.');
                }
                return ['confirmationId' => (int) $existing->id, 'replayed' => true, 'posted' => false];
            }

            $proposal = $this->suggest($company, $actor, $account, $transaction, $asOf);
            if ($proposal === null || ! hash_equals($proposal['snapshot'], $snapshot)) {
                throw new DomainException('Synthetic bank proposal is no longer valid.');
            }

            $now = now();
            $confirmationId = DB::table('qa_bank_confirmations')->insertGetId([
                'bank_transaction_id' => $row->id, 'actor_id' => $actor, 'as_of' => $asOf,
                'snapshot' => $snapshot, 'evidence' => json_encode($proposal, JSON_THROW_ON_ERROR), 'created_at' => $now,
            ]);
            DB::table('audit_logs')->insert([
                'company_id' => $company, 'actor_user_id' => $actor,
                'event_type' => 'synthetic_bank.confirmation_recorded', 'entity_type' => 'qa_bank_confirmation',
                'entity_id' => (string) $confirmationId, 'metadata' => json_encode(['snapshot' => $snapshot], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);

            return ['confirmationId' => (int) $confirmationId, 'replayed' => false, 'posted' => false];
        });
    }

    /** Scoped list of synthetic receipts/outflows not financially settled by this QA slice. */
    public function unassigned(int $company, int $actor, string $account, string $asOf, int $afterId = 0): array
    {
        $this->requireEnabledWriter($company, $actor);
        if (! config('finai.synthetic_open_item_settlement_enabled', false)
            || ! preg_match('/^SYN-BANK-[1-9][0-9]{0,11}$/D', $account) || ! $this->validDate($asOf) || $afterId < 0) {
            throw new DomainException('Synthetic bank unassigned list is unavailable.');
        }

        return DB::transaction(function () use ($company, $actor, $account, $asOf, $afterId): array {
            $scope = DB::table('qa_bank_transactions as t')->where('t.company_id', $company)
                ->where('t.account_ref', $account)->where('t.booked_on', '<=', $asOf);
            $total = (clone $scope)->selectRaw('COUNT(*) AS row_count,
                COALESCE(SUM(CASE WHEN t.amount_cents > 0 THEN t.amount_cents ELSE 0 END), 0) AS incoming_cents,
                COALESCE(SUM(CASE WHEN t.amount_cents < 0 THEN -t.amount_cents ELSE 0 END), 0) AS outgoing_cents')->first();
            $page = $scope->leftJoin('qa_bank_confirmations as c', 'c.bank_transaction_id', '=', 't.id')
                ->where('t.id', '>', $afterId)->orderBy('t.id')->limit(101)
                ->get(['t.id', 't.transaction_ref', 't.booked_on', 't.amount_cents', 'c.id as confirmation_id']);
            $rows = [];
            $last = null;
            foreach ($page->take(100) as $row) {
                $last = (int) $row->id;
                $proposal = $row->confirmation_id === null
                    ? $this->suggest($company, $actor, $account, $row->transaction_ref, $asOf) : null;
                $amount = (int) $row->amount_cents;
                $rows[] = [
                    'transactionId' => $row->transaction_ref,
                    'bookedOn' => $row->booked_on,
                    'direction' => $amount > 0 ? 'incoming' : 'outgoing',
                    'signedAmountCents' => $amount,
                    'financialStatus' => 'unassigned',
                    'reviewState' => $row->confirmation_id !== null ? 'confirmed_evidence'
                        : ($proposal !== null ? 'proposal_available' : 'no_proposal'),
                    'proposedOpenItemId' => $proposal['openItemId'] ?? null,
                ];
            }

            return [
                'currency' => 'EUR',
                'rows' => $rows,
                'nextAfterId' => $page->count() > 100 ? $last : null,
                'summary' => [
                    'unassignedCount' => (int) $total->row_count,
                    'incomingCents' => (int) $total->incoming_cents,
                    'outgoingCents' => (int) $total->outgoing_cents,
                    'netCents' => (int) $total->incoming_cents - (int) $total->outgoing_cents,
                ],
            ];
        });
    }

    private function requireEnabledWriter(int $company, int $actor): void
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
    }

    private function syntheticReference(mixed $raw): string
    {
        if (! is_string($raw) || strlen($raw) > 40) {
            throw new DomainException('Invalid synthetic open item reference.');
        }
        $normalized = strtoupper(trim($raw));
        if (! preg_match('/^SYN-OI-[0-9]{1,12}$/D', $normalized)) {
            throw new DomainException('Invalid synthetic open item reference.');
        }
        return $normalized;
    }

    private function validRow(mixed $row): bool
    {
        if (! is_array($row) || array_diff_key($row, array_flip(['transactionId', 'bookedOn', 'amountCents', 'reference'])) !== []
            || ! is_string($row['transactionId'] ?? null) || ! preg_match('/^SYN-TXN-[1-9][0-9]{0,11}$/D', $row['transactionId'])
            || ! is_string($row['bookedOn'] ?? null) || ! $this->validDate($row['bookedOn'])
            || ! is_int($row['amountCents'] ?? null) || $row['amountCents'] === 0
            || $row['amountCents'] < -1_000_000_000 || $row['amountCents'] > 1_000_000_000) {
            return false;
        }
        return true;
    }

    private function validDate(string $date): bool
    {
        if (! preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $date)) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        return checkdate($month, $day, $year);
    }
}
