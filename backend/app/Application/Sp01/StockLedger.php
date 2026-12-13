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
            } elseif ($previous || $qty < 1 || $qty > 1000000 || $amount < 1 || $amount > 1000000000) {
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
                $cost = $qty * (int) $stock->unit_cost;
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
                $pairs = $receipt ? [['inventory', 'payable', $amount]] :
                    [['receivable', 'revenue', $amount], ['cost_of_sales', 'inventory', $cost]];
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
}
