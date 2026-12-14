<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SerialTrace
{
    /** Trace the manufactured unit back to its issue and input receipts. */
    public function find(int $company, int $actor, string $serial): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled', false)) {
            throw new DomainException('Trace disabled.');
        }
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        return DB::transaction(function () use ($company,$actor,$serial) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            $key = strtoupper($serial);
            $row = DB::table('sp01_serials')->where('company_id',$company)
                ->where('serial_key',$key)->first();
            if (!$row || $row->serial_key !== $key) {
                throw new DomainException('Unknown serial.');
            }
            $document = $row->document;
            $order = app(ProductionOrder::class)->run($company,$actor,compact('document'),'sp01.order');
            $issue = app(WorkDocument::class)->run($company,$actor,compact('document'),'sp01.workDocument');
            $index = array_search($key,array_map('strtoupper',$order['serials']),true);
            if ($index === false || $order['status'] !== 'finished' || $issue['kind'] !== 'issue') {
                throw new DomainException('Order mismatch.');
            }
            foreach ($order['stock']['lots'] as $lot) {
                if ($index >= $lot['quantity']) {
                    $index -= $lot['quantity'];
                    continue;
                }
                if ($lot['lot'] !== $row->lot) {
                    break;
                }
                return ['serial'=>$key,'document'=>$document,'sku'=>$order['sku'],
                    'lot'=>$row->lot,'unit_cents'=>$lot['unit_cents'],'receipt'=>$lot['source'],
                    'partner'=>$order['partner'] ?? null,'history'=>$order['history'],
                    'materials'=>$issue['lines'],'plan_digest'=>$issue['plan_digest']]
                    + $this->history($company,$key,$order['sku'],$row->lot,$lot['unit_cents']);
            }
            throw new DomainException('Serial lot mismatch.');
        });
    }

    /** Movement order is processing order, even if a return arrived before its source. */
    private function history(int $company, string $key, string $sku, string $lot, int $unitCost): array
    {
        $sales = [];
        $active = null;
        $net = $cost = 0;
        if (Schema::hasColumn('sp01_events','movement_id')) {
            $events = DB::table('sp01_events as e')
                ->leftJoin('sp01_movements as m',function ($join) {
                    $join->on('m.id','=','e.movement_id')->on('m.company_id','=','e.company_id');
                })->where('e.company_id',$company)->where('e.serial',$key)
                ->where('e.status','processed')->orderBy('e.movement_id')
                ->get(['e.*','m.lot as stock_lot','m.sku as stock_sku','m.kind','m.original',
                    'm.source','m.quantity as stock_qty','m.cost_cents','m.total_cents']);
            foreach ($events as $e) {
                $return = $e->channel === 'rma';
                $sign = $return ? -1 : 1;
                if ($e->serial !== $key || $e->sku !== $sku || $e->stock_sku !== $sku ||
                    $e->stock_lot !== $lot || $e->source !== 'SP01:'.$e->event_key ||
                    (int)$e->quantity !== 1 || (int)$e->stock_qty !== 1 ||
                    (int)$e->cost_cents !== $unitCost || (int)$e->serial_cost !== $sign * $unitCost ||
                    (int)$e->total_cents !== (int)$e->unit_cents ||
                    ($return && ($active === null || $active !== $e->source_key ||
                        $e->kind !== 'return' || $e->original !== 'SP01:'.$active)) ||
                    (!$return && ($active !== null || $e->kind !== 'sale' || $e->lot !== $lot ||
                        !in_array($e->channel,['commerce','pos'],true)))) {
                    throw new DomainException('Broken serial lineage.');
                }
                $active = $return ? null : $e->event_key;
                $signed = $sign * (int)$e->unit_cents;
                $basis = $sign * $unitCost;
                $net += $signed;
                $cost += $basis;
                $sales[] = ['event_key'=>$e->event_key,'channel'=>$e->channel,'source_key'=>$e->source_key,
                    'signed_cents'=>$signed,'cost_cents'=>$basis,'margin_cents'=>$signed-$basis];
            }
        }
        return ['sales'=>$sales,'active_sale'=>$active,'availability'=>$active === null ? 'available' : 'sold',
            'net_cents'=>$net,'cost_cents'=>$cost,'margin_cents'=>$net-$cost];
    }
}
