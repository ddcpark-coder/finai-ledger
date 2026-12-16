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

    private static function finishedLot(string $document, int $index): string
    {
        $label = preg_match('/^[A-Za-z0-9_-]{1,59}$/D',$document)
            ? $document : substr(hash('sha256',$document),0,59);
        return "FG_{$label}_{$index}";
    }

    public function finish(int $companyId, int $actorId, string $document, string $sku,
        int $units, int $material, int $labor, int $overhead, int $external): array
    {
        $charges = compact('labor','overhead','external');
        if (! preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $document)
            || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $sku)
            || $units < 1 || $units > 10000 || min($charges) < 0 || max($charges) > 1000000000
            || $material < 1 || $material > 9007199254740991 - array_sum($charges)) {
            throw new DomainException('Invalid completion.');
        }
        $total = $material + array_sum($charges);
        if ($total < $units) {
            throw new DomainException('Sub-cent unit cost.');
        }

        return DB::transaction(function () use ($companyId,$actorId,$document,$sku,
            $units,$material,$charges,$total) {
            $this->reconcile($companyId, $actorId);
            $this->requireOpen($companyId);
            CompanyWorkflowAccess::requirePermission($companyId,$actorId,'orders.write');
            $docs = DB::table('sp01_movements')->where('company_id',$companyId);
            $issued = 0;
            foreach ((clone $docs)->where('kind','issue')->lockForUpdate()->get() as $row) {
                if (preg_match('/^WIP:'.preg_quote($document,'/').':[1-9][0-9]*$/D',$row->source)) {
                    $issued += (int) $row->cost_cents;
                }
            }
            if ($issued !== $material) {
                throw new DomainException('Work in progress mismatch.');
            }

            $post = function ($source,$kind,$lot,$qty,$amount,$debit,$credit)
                use ($docs,$companyId,$actorId,$sku) {
                if ((clone $docs)->where('source',$source)->lockForUpdate()->first()) {
                    throw new DomainException('Duplicate production source.');
                }
                $id = ['company_id'=>$companyId,'actor_id'=>$actorId,'source'=>$source];
                DB::table('sp01_movements')->insert($id + [
                    'sku'=>$sku,'lot'=>$lot,'quantity'=>$qty,'cost_cents'=>$amount,
                    'total_cents'=>$amount,'kind'=>$kind,'status'=>'posted','created_at'=>now(),
                ]);
                DB::table('sp01_journal')->insert($id + [
                    'debit'=>$debit,'credit'=>$credit,'amount_cents'=>$amount,'posted_at'=>now(),
                ]);
            };
            foreach ($charges as $name=>$amount) {
                if ($amount > 0) {
                    $post("COST:$document:$name",$name,$document,1,$amount,'wip',$name);
                }
            }
            $base = intdiv($total,$units);
            $extra = $total % $units;
            $lots = [];
            foreach ([1=>$units-$extra,2=>$extra] as $index=>$qty) {
                if (!$qty) {
                    continue;
                }
                $source = "FG:$document:$index";
                $lot = self::finishedLot($document,$index);
                $unit = $base + $index - 1;
                if (DB::table('sp01_lots')->where('company_id',$companyId)->where('sku',$sku)
                    ->where('lot',$lot)->lockForUpdate()->first()) {
                    throw new DomainException('Finished lot already exists.');
                }
                $post($source,'finish',$lot,$qty,$unit*$qty,'inventory','wip');
                DB::table('sp01_lots')->insert(['company_id'=>$companyId,'sku'=>$sku,
                    'lot'=>$lot,'on_hand'=>$qty,'unit_cost'=>$unit]);
                $lots[] = ['lot'=>$lot,'source'=>$source,'quantity'=>$qty,'unit_cents'=>$unit];
            }
            $this->reconcile($companyId,$actorId);
            return ['lots'=>$lots,'total_cents'=>$total,'base_unit_cents'=>$base,'extra_cent_units'=>$extra];
        });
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
            if (!$reserve) {
                $this->requireOpen($company);
            }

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

            if (($reserve || $issue) && (clone $docs)->where('kind','finish')
                ->where('sku',$sku)->where('lot',$lot)->exists() &&
                DB::table('sp01_serials')->where('company_id',$company)->where('lot',$lot)->exists()) {
                throw new DomainException('Serialized stock requires individual tracking.');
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
                    $origin = (clone $docs)->whereIn('kind', ['receipt','finish'])->where('status', 'posted')
                        ->where('sku', $sku)->where('lot', $lot)->lockForUpdate()->first();
                    if (! $origin || $origin->quantity < $stock->on_hand || $stock->reserved < 0
                        || $stock->unit_cost < 1 || $stock->unit_cost > 9007199254740991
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
            $balances = $pairs = $reversed = $wip = $outputs = $charged = [];
            foreach ($docs as $doc) {
                $key = $doc->sku.'|'.$doc->lot;
                $qty = (int) $doc->quantity;
                $cost = (int) $doc->cost_cents;
                $total = (int) $doc->total_cents;
                $check($qty > 0 && $qty <= 1000000 && $cost > 0 && $total > 0);
                $check(($doc->kind === 'return') === ($doc->original !== null));
                if (in_array($doc->kind, ['labor','overhead','external'], true)) {
                    $check($doc->source === 'COST:'.$doc->lot.':'.$doc->kind
                        && $doc->status === 'posted' && $qty === 1 && $cost === $total
                        && $cost <= 1000000000 && isset($wip[$doc->lot]) && !isset($outputs[$doc->lot]));
                    $wip[$doc->lot] += $cost;
                    $charged[$doc->lot] = true;
                    $pairs[$doc->source]['wip'] = [$doc->kind,$cost];
                    continue;
                }
                if ($doc->kind === 'finish') {
                    $check($doc->status === 'posted'
                        && !isset($balances[$key]) && $cost === $total && $cost % $qty === 0
                        && $cost <= 9007199254740991
                        && preg_match('/^FG:(.+):([12])$/D',$doc->source,$parts) === 1);
                    $ref = $parts[1];
                    $check($doc->lot === self::finishedLot($ref,(int)$parts[2]));
                    $unit = intdiv($cost,$qty);
                    $check(isset($wip[$ref]) && $wip[$ref] >= $cost);
                    if ($parts[2] === '1') {
                        $check(!isset($outputs[$ref]));
                        $outputs[$ref] = [$doc->sku,$unit];
                    } else {
                        $check(($outputs[$ref] ?? null) === [$doc->sku,$unit-1]);
                    }
                    $wip[$ref] -= $cost;
                    $balances[$key] = [$qty,0,$unit];
                    $pairs[$doc->source]['inventory'] = ['wip',$cost];
                    continue;
                }
                if ($doc->kind === 'receipt') {
                    $receipts[$key]=true;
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
                    if (preg_match('/^WIP:(.+):[1-9][0-9]*$/D',$doc->source,$parts)) {
                        $ref = $parts[1];
                        $check(!isset($outputs[$ref]));
                        $wip[$ref] = ($wip[$ref] ?? 0) + $cost;
                    }
                } elseif ($doc->kind === 'supplier_return') {
                    $check(isset($receipts[$key]) && $doc->status==='posted' && $cost===$total
                        && str_starts_with($doc->source,'SR:'));
                    $balances[$key][0]-=$qty;
                    $pairs[$doc->source]=['payable'=>['inventory',$cost]];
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
            foreach ($outputs + $charged as $ref => $_) {
                $check($wip[$ref] === 0);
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

    private function requireOpen(int $company): void
    {
        if (DB::getSchemaBuilder()->hasTable('sp01_closed_periods') &&
            FinanceBook::closed($company,now()->format('Y-m'))) {
            throw new DomainException('Closed posting period.');
        }
    }
}
