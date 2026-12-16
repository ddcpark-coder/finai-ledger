<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class WorkDocument
{
    public function run(int $company, int $actor, array $input, string $action): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled', false) ||
            !in_array($action,['sp01.purchase','sp01.issue','sp01.workDocument'],true)) {
            throw new DomainException('Work documents disabled.');
        }
        $read = $action === 'sp01.workDocument';
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        if (!$read) {
            CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
        }
        $document = $input['document'];
        $labor = $input['labor_cents'] ?? 0;
        $overhead = $input['overhead_cents'] ?? 0;
        foreach ([$labor,$overhead] as $value) {
            if (!is_int($value) || $value < 0 || $value > 1000000000) {
                throw new DomainException('Invalid costing.');
            }
        }
        return DB::transaction(function () use ($company,$actor,$document,$action,$read,$labor,$overhead) {
            $review = app(MaterialPlan::class)->run($company,$actor,compact('document'),'sp01.reviewPlan');
            $plan = $review['plan'];
            $saved = DB::table('sp01_work_documents')->where('company_id',$company)
                ->where('document',$document)->lockForUpdate()->first();
            $kind = $action === 'sp01.purchase' ? 'purchase' : 'issue';
            if ($saved) {
                if (!hash_equals($saved->digest,hash('sha256',$saved->snapshot))) {
                    throw new DomainException('Damaged work document.');
                }
                $old = json_decode($saved->snapshot,true,32,JSON_THROW_ON_ERROR);
                if ($old['company'] !== $company || $old['document'] !== $document ||
                    $old['actor'] !== (int)$saved->actor_id || $old['plan_digest'] !== $plan['digest'] ||
                    (!$read && ($old['kind'] !== $kind || $old['labor'] !== $labor || $old['overhead'] !== $overhead))) {
                    throw new DomainException('Work document conflict.');
                }
                return $old;
            }
            if ($read || $review['changed'] || $plan['complete'] !== ($kind === 'issue')) {
                throw new DomainException('Review material coverage first.');
            }
            $lines = [];
            $material = 0;
            foreach ($plan['items'] as $item) {
                $sku = $item['sku'];
                if ($kind === 'purchase') {
                    if ($item['shortage'] > 0) {
                        $lines[] = ['sku'=>$sku,'quantity'=>$item['shortage']];
                    }
                    continue;
                }
                foreach ($item['lots'] as $lot) {
                    $source = 'WIP:'.$document.':'.(count($lines)+1);
                    $move = app(StockLedger::class)->issue($company,$actor,$source,$sku,
                        $lot['lot'],$lot['quantity']);
                    $amount = $lot['quantity'] * $lot['unit_cents'];
                    if ((int)$move['cost_cents'] !== $amount) {
                        throw new DomainException('Issue cost mismatch.');
                    }
                    $material += $amount;
                    $lines[] = $lot + ['sku'=>$sku,'movement'=>$source,'amount_cents'=>$amount];
                }
            }
            $result = compact('company','actor','document','kind','lines','labor','overhead') +
                ['plan_digest'=>$plan['digest'],'material_cents'=>$material,'units'=>$plan['units']];
            if ($kind === 'issue') {
                $total = $material + $labor + $overhead;
                if ($material !== $plan['cost_cents'] || $total > 9007199254740991) {
                    throw new DomainException('Cost control failed.');
                }
                app(StockLedger::class)->reconcile($company,$actor);
                $result += ['total_cents'=>$total,'base_unit_cents'=>intdiv($total,$plan['units']),
                    'extra_cent_units'=>$total % $plan['units']];
            }
            $body = json_encode($result,JSON_THROW_ON_ERROR);
            DB::table('sp01_work_documents')->insert(['company_id'=>$company,'actor_id'=>$actor,
                'document'=>$document,'snapshot'=>$body,'digest'=>hash('sha256',$body),'created_at'=>now()]);
            return $result;
        });
    }
}
