<?php

declare(strict_types=1);

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Synthetic EUR subledger only. One receipt per lot, no tax or live GL writes. */
final class StockLedger
{
    public function receive(int $companyId, int $actorId, string $source, string $sku,
        string $lot, int $qty, int $unitCost): array
    {
        return $this->apply($companyId, $actorId, 'receipt', $source, $sku, $lot, $qty, $unitCost);
    }

    /** Issue unreserved material to production at the verified receipt cost. */
    public function issue(int $companyId, int $actorId, string $source, string $sku,
        string $lot, int $qty): array
    {
        return $this->apply($companyId, $actorId, 'issue', $source, $sku, $lot, $qty);
    }

    public function sell(int $companyId, int $actorId, string $source, string $sku,
        string $lot, int $qty, int $totalCents, bool $dual = false): array
    {
        return $this->apply($companyId, $actorId, $dual ? 'reserve' : 'sale',
            $source, $sku, $lot, $qty, $totalCents);
    }

    public function approve(int $companyId, int $actorId, string $source): array
    {
        return $this->apply($companyId, $actorId, 'approve', $source);
    }

    public function reverse(int $companyId, int $actorId, string $source, string $returnSource): array
    {
        return $this->apply($companyId, $actorId, 'return', $returnSource, original: $source);
    }

    private function apply(int $company, int $actor, string $action, string $source,
        ?string $sku = null, ?string $lot = null, int $qty = 0, int $amount = 0,
        ?string $original = null): array
    {
        if (! app()->environment('local', 'testing') ||
            ! config('finai.synthetic_commerce_staging_enabled', false)) {
            throw new DomainException('Synthetic ledger disabled.');
        }
        foreach ([$source, $sku, $lot, $original] as $key) {
            if ($key !== null && ! preg_match('/^[A-Za-z0-9._:-]{1,96}$/D', $key)) {
                throw new DomainException('Invalid stock identifier.');
            }
        }

        return DB::transaction(function () use ($company, $actor, $action, $source,
            $sku, $lot, $qty, $amount, $original) {
            CompanyWorkflowAccess::requirePermission($company, $actor, 'orders.write');
            // Serialize even first receipts where no lot row exists yet.
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $docs = DB::table('sp01_movements')->where('company_id', $company);
            $previous = (clone $docs)->where('source', $original ?? $source)->lockForUpdate()->first();
            $approval = $action === 'approve';
            $return = $action === 'return';
            $receipt = $action === 'receipt';
            $issue = $action === 'issue';
            $reserve = $action === 'reserve';

            if ($approval || $return) {
                if (! $previous || $previous->source !== ($original ?? $source)
                    || $previous->kind !== 'sale'
                    || $previous->status !== ($approval ? 'reserved' : 'posted')
                    || ($approval && (int) $previous->actor_id === $actor)
                    || ($return && (clone $docs)->where('source', $source)->lockForUpdate()->first())) {
                    throw new DomainException('Invalid sale transition.');
                }
                $sku = $previous->sku;
                $lot = $previous->lot;
                $qty = (int) $previous->quantity;
                $amount = (int) $previous->total_cents;
            } elseif ($previous || $qty < 1 || $qty > 1000000
                || (! $issue && ($amount < 1 || $amount > 1000000000))) {
                throw new DomainException('Duplicate source or invalid quantity/amount.');
            }

            $lots = DB::table('sp01_lots')->where('company_id', $company)
                ->where('sku', $sku)->where('lot', $lot);
            $stock = $lots->lockForUpdate()->first();
            $identity = ['company_id' => $company, 'actor_id' => $actor, 'source' => $source];
            if ($receipt) {
                if ($stock) {
                    throw new DomainException('Lot already received.');
                }
                DB::table('sp01_lots')->insert([
                    'company_id' => $company, 'sku' => $sku, 'lot' => $lot,
                    'on_hand' => $qty, 'unit_cost' => $amount,
                ]);
                $amount *= $qty;
                $cost = $amount;
            } else {
                if (! $stock || $stock->sku !== $sku || $stock->lot !== $lot
                    || ($approval && $stock->reserved < $qty)
                    || (! $return && ! $approval && $stock->on_hand - $stock->reserved < $qty)) {
                    throw new DomainException('Insufficient available stock.');
                }
                if ($issue) {
                    $origin = (clone $docs)->where('kind', 'receipt')->where('status', 'posted')
                        ->where('sku', $sku)->where('lot', $lot)->lockForUpdate()->first();
                    if (! $origin || $origin->quantity < $stock->on_hand || $stock->reserved < 0
                        || $stock->unit_cost < 1 || $stock->unit_cost > 1000000000
                        || (int) $origin->cost_cents !== (int) $origin->total_cents
                        || (int) $origin->cost_cents !== $origin->quantity * $stock->unit_cost) {
                        throw new DomainException('Invalid material receipt valuation.');
                    }
                }
                $cost = $qty * (int) $stock->unit_cost;
                if ($issue) {
                    $amount = $cost;
                }
                if (($return || $approval) && $cost !== (int) $previous->cost_cents) {
                    throw new DomainException('Lot valuation mismatch.');
                }
                $lots->update([
                    'on_hand' => $stock->on_hand + ($return ? $qty : ($reserve ? 0 : -$qty)),
                    'reserved' => $stock->reserved + ($reserve ? $qty : ($approval ? -$qty : 0)),
                ]);
            }

            if ($approval || $return) {
                (clone $docs)->where('id', $previous->id)
                    ->update(['status' => $approval ? 'posted' : 'reversed']);
            }
            if (! $approval) {
                DB::table('sp01_movements')->insert($identity + [
                    'original' => $original, 'sku' => $sku, 'lot' => $lot,
                    'quantity' => $qty, 'total_cents' => $amount, 'cost_cents' => $cost,
                    'kind' => $reserve ? 'sale' : $action,
                    'status' => $reserve ? 'reserved' : 'posted', 'created_at' => now(),
                ]);
            }
            if (! $reserve) {
                $pairs = match ($action) {
                    'receipt' => [['inventory', 'payable', $amount]],
                    'issue' => [['wip', 'inventory', $cost]],
                    default => [['receivable', 'revenue', $amount], ['cost_of_sales', 'inventory', $cost]],
                };
                foreach ($pairs as [$debit, $credit, $value]) {
                    DB::table('sp01_journal')->insert($identity + [
                        'debit' => $return ? $credit : $debit,
                        'credit' => $return ? $debit : $credit,
                        'amount_cents' => $value, 'posted_at' => now(),
                    ]);
                }
            }

            return (array) $docs->where('source', $source)->lockForUpdate()->first();
        });
    }

    public function reserveBatch(int $companyId, int $actorId, array $lines): array
    {
        return $this->batch($lines, function ($line) use ($companyId, $actorId) {
            if (! is_array($line) || ! is_string($line['source'] ?? null)
                || ! is_string($line['sku'] ?? null) || ! is_string($line['lot'] ?? null)
                || ! is_int($line['quantity'] ?? null) || ! is_int($line['total_cents'] ?? null)) {
                throw new DomainException('Invalid reservation line.');
            }
            return $this->sell($companyId, $actorId, $line['source'], $line['sku'],
                $line['lot'], $line['quantity'], $line['total_cents'], true);
        });
    }

    public function approveBatch(int $companyId, int $actorId, array $sources): array
    {
        return $this->batch($sources, function ($source) use ($companyId, $actorId) {
            if (! is_string($source)) {
                throw new DomainException('Invalid approval source.');
            }
            return $this->approve($companyId, $actorId, $source);
        });
    }

    private function batch(array $lines, callable $process): array
    {
        if (! array_is_list($lines) || ! $lines || count($lines) > 100) {
            throw new DomainException('Expected one to 100 lines.');
        }
        return DB::transaction(fn () => array_map($process, $lines));
    }

    /** Rebuild lot balances and expected posting pairs from movements, without repairs. */
    public function reconcile(int $companyId, int $actorId): array
    {
        if (! app()->environment('local', 'testing') ||
            ! config('finai.synthetic_commerce_staging_enabled', false)) {
            throw new DomainException('Synthetic ledger disabled.');
        }
        CompanyWorkflowAccess::requirePermission($companyId, $actorId, 'orders.read');
        return DB::transaction(function () use ($companyId) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            $read = fn ($table) => DB::table($table)->where('company_id', $companyId)
                ->orderBy('id')->lockForUpdate()->get();
            $check = static function (bool $valid): void {
                if (! $valid) {
                    throw new DomainException('Stock ledger reconciliation failed.');
                }
            };
            $lots = $read('sp01_lots');
            $docs = $read('sp01_movements');
            $entries = $read('sp01_journal');
            $balances = $pairs = $reversed = [];
            foreach ($docs as $doc) {
                $key = $doc->sku.'|'.$doc->lot;
                $qty = (int) $doc->quantity;
                $cost = (int) $doc->cost_cents;
                $total = (int) $doc->total_cents;
                $check($qty > 0 && $qty <= 1000000 && $cost > 0 && $total > 0);
                $check(($doc->kind === 'return') === ($doc->original !== null));
                if ($doc->kind === 'receipt') {
                    $check(! isset($balances[$key]) && $cost === $total && $cost % $qty === 0
                        && $doc->status === 'posted' && intdiv($cost, $qty) <= 1000000000);
                    $balances[$key] = [$qty, 0, intdiv($cost, $qty)];
                    $pairs[$doc->source]['inventory'] = ['payable', $cost];
                    continue;
                }
                $check(isset($balances[$key]) && $cost === $qty * $balances[$key][2]
                    && ($doc->kind === 'issue' || $total <= 1000000000));
                if ($doc->kind === 'issue') {
                    $check($doc->status === 'posted' && $cost === $total);
                    $balances[$key][0] -= $qty;
                    $pairs[$doc->source] = ['wip' => ['inventory', $cost]];
                } elseif ($doc->kind === 'sale') {
                    $check(in_array($doc->status, ['posted', 'reserved', 'reversed'], true));
                    if ($doc->status === 'reserved') {
                        $balances[$key][1] += $qty;
                    } else {
                        $balances[$key][0] -= $qty;
                        $pairs[$doc->source] = ['receivable' => ['revenue', $total],
                            'cost_of_sales' => ['inventory', $cost]];
                        if ($doc->status === 'reversed') {
                            $reversed[$doc->source] = [$key, $qty, $total];
                        }
                    }
                } else {
                    $check($doc->kind === 'return' && $doc->status === 'posted'
                        && ($reversed[$doc->original] ?? null) === [$key, $qty, $total]);
                    unset($reversed[$doc->original]);
                    $balances[$key][0] += $qty;
                    $pairs[$doc->source] = ['revenue' => ['receivable', $total],
                        'inventory' => ['cost_of_sales', $cost]];
                }
                $check($balances[$key][0] >= $balances[$key][1]);
            }
            foreach ($lots as $lot) {
                $key = $lot->sku.'|'.$lot->lot;
                $check(($balances[$key] ?? null) === [(int) $lot->on_hand,
                    (int) $lot->reserved, (int) $lot->unit_cost]);
                unset($balances[$key]);
            }
            foreach ($entries as $entry) {
                $check(($pairs[$entry->source][$entry->debit] ?? null)
                    === [$entry->credit, (int) $entry->amount_cents]);
                unset($pairs[$entry->source][$entry->debit]);
                if (! $pairs[$entry->source]) {
                    unset($pairs[$entry->source]);
                }
            }
            $check(! $balances && ! $pairs && ! $reversed);
            return ['lots' => $lots->count(), 'movements' => $docs->count(),
                'entries' => $entries->count()];
        });
    }
}
