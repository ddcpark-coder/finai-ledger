<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class MaterialPlan
{
    /** A preview never consumes material. Saving requires an unchanged preview. */
    public function run(int $company, int $actor, array $input, string $action): array
    {
        if (!in_array($action, ['sp01.plan','sp01.savePlan','sp01.reviewPlan'], true) ||
            !app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled', false)) {
            throw new DomainException('Planning disabled.');
        }
        CompanyWorkflowAccess::requirePermission($company, $actor, 'orders.read');
        if ($action === 'sp01.savePlan') {
            CompanyWorkflowAccess::requirePermission($company, $actor, 'orders.write');
        }
        return DB::transaction(function () use ($company,$actor,$input,$action) {
            // Same company lock as receipts, reservations and sales.
            app(StockLedger::class)->reconcile($company, $actor);
            $document = $input['document'] ?? null;
            $plans = DB::table('sp01_plans')->where('company_id',$company);
            if ($document !== null) {
                $saved = $plans->where('document',$document)->lockForUpdate()->first();
                if ($saved) {
                    if ($saved->document !== $document ||
                        !hash_equals($saved->digest, hash('sha256',$saved->snapshot))) {
                        throw new DomainException('Plan integrity failure.');
                    }
                    $snapshot = json_decode($saved->snapshot,true,32,JSON_THROW_ON_ERROR);
                    if ($snapshot['company'] !== $company || $snapshot['document'] !== $document ||
                        $snapshot['actor'] !== (int)$saved->actor_id) {
                        throw new DomainException('Plan context changed.');
                    }
                    $original = $snapshot['plan'];
                    if ($action === 'sp01.savePlan' &&
                        ($input['digest'] !== $original['digest'] ||
                         $input['units'] !== $original['units'] || $input['lines'] !== $original['lines'])) {
                        throw new DomainException('Document conflict.');
                    }
                    $current = $this->calculate($company,$original['units'],$original['lines']);
                    return ['document'=>$document,'plan'=>$original,'current'=>$current,
                        'changed'=>$current['digest'] !== $original['digest']];
                }
                if ($action === 'sp01.reviewPlan') {
                    throw new DomainException('Unknown document.');
                }
            }
            $plan = $this->calculate($company,$input['units'],$input['lines']);
            if ($action === 'sp01.plan') {
                return $plan;
            }
            if ($document === null || !hash_equals($plan['digest'],$input['digest'])) {
                throw new DomainException('Refresh preview.');
            }
            $body = json_encode(compact('company','actor','document','plan'),JSON_THROW_ON_ERROR);
            DB::table('sp01_plans')->insert(['company_id'=>$company,'actor_id'=>$actor,
                'document'=>$document,'snapshot'=>$body,'digest'=>hash('sha256',$body),'created_at'=>now()]);
            return ['document'=>$document,'plan'=>$plan,'current'=>$plan,'changed'=>false];
        });
    }

    /** Assemblies are expanded, only leaves consume available lots. */
    private function expand(array $lines, int $units, array $parents, int &$nodes,
        array &$items, array &$edges): void
    {
        $max = 9007199254740991; // Exact integer across web, desktop and mobile.
        if (count($parents) >= 5 || !$lines || !array_is_list($lines) ||
            count($lines) > 100 - $nodes) {
            throw new DomainException('Invalid BOM structure.');
        }
        $nodes += count($lines);
        foreach ($lines as $line) {
            if (!is_array($line) || array_diff(array_keys($line), ['sku','per_unit','components'])) {
                throw new DomainException('Invalid BOM fields.');
            }
            $sku = $line['sku'] ?? null;
            $per = $line['per_unit'] ?? null;
            if (!is_string($sku) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$sku) ||
                !is_int($per) || $per < 1 || $per > 10000 || $units > intdiv($max, $per)) {
                throw new DomainException('Invalid BOM.');
            }
            if (in_array($sku, $parents, true)) {
                throw new DomainException('Circular BOM.');
            }
            foreach ($parents as $parent) {
                $edges[$parent][$sku] = true;
            }
            $required = $units * $per;
            if (array_key_exists('components', $line)) {
                if (!is_array($line['components'])) {
                    throw new DomainException('Invalid BOM components.');
                }
                $this->expand($line['components'], $required, [...$parents, $sku], $nodes, $items, $edges);
                continue;
            }
            $items[$sku] ??= ['sku'=>$sku,'required'=>0,'allocated'=>0,'cost_cents'=>0,'lots'=>[]];
            if ($items[$sku]['required'] > $max - $required) {
                throw new DomainException('Unsafe material quantity.');
            }
            $items[$sku]['required'] += $required;
        }
    }

    private function calculate(int $company, mixed $units, array $lines): array
    {
        if (!is_int($units) || $units < 1 || $units > 10000 ||
            !array_is_list($lines) || !$lines || count($lines)>30) {
            throw new DomainException('Invalid production batch.');
        }
        $items = [];
        $nodes = 0;
        $edges = [];
        $this->expand($lines, $units, [], $nodes, $items, $edges);
        // A cycle can also span separate branches, e.g. A -> B and B -> A.
        while ($edges) {
            $before = count($edges);
            foreach ($edges as $sku => $children) {
                if (!array_intersect_key($children, $edges)) {
                    unset($edges[$sku]);
                }
            }
            if (count($edges) === $before) {
                throw new DomainException('Circular BOM.');
            }
        }
        $stock = DB::table('sp01_lots as l')->join('sp01_movements as m',function ($join) {
            $join->on('m.company_id','=','l.company_id')->on('m.sku','=','l.sku')->on('m.lot','=','l.lot');
        })->where('l.company_id',$company)->whereIn('m.kind',['receipt','finish'])
          ->whereIn('l.sku',array_column($items,'sku'))->orderBy('m.id')
          ->lockForUpdate()->get(['l.*','m.source']);
        $total = 0;
        foreach ($stock as $lot) {
            if (!isset($items[$lot->sku])) {
                continue;
            }
            $row = &$items[$lot->sku];
            $take = min($row['required']-$row['allocated'], $lot->on_hand-$lot->reserved);
            if ($take > 0) {
                $unitCost = (int)$lot->unit_cost;
                if ($unitCost < 0 || ($unitCost > 0 &&
                    $take > intdiv(9007199254740991 - $total, $unitCost))) {
                    throw new DomainException('Unsafe client amount.');
                }
                $cost = $take * $unitCost;
                $total += $cost;
                $row['allocated'] += $take;
                $row['cost_cents'] += $cost;
                $row['lots'][] = ['lot'=>$lot->lot,'source'=>$lot->source,
                    'quantity'=>$take,'unit_cents'=>(int)$lot->unit_cost];
            }
            unset($row);
        }
        $complete = true;
        foreach ($items as $sku=>$item) {
            $items[$sku]['shortage'] = $item['required']-$item['allocated'];
            $complete = $complete && $item['required'] === $item['allocated'];
        }
        $plan = ['units'=>$units,'lines'=>$lines,'items'=>array_values($items),
            'complete'=>$complete,'cost_cents'=>$total];
        $plan['digest'] = hash('sha256',json_encode([$company,$plan],JSON_THROW_ON_ERROR));
        return $plan;
    }
}
