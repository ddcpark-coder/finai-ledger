<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class ProductionOrder
{
    private function code(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value)) {
            throw new DomainException('Invalid production identifier.');
        }
        return $value;
    }

    public function run(int $company, int $actor, array $input, string $action): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled', false) ||
            !in_array($action, ['sp01.startOrder','sp01.inspectOrder','sp01.finishOrder','sp01.order'], true)) {
            throw new DomainException('Production demo disabled.');
        }
        $document = $this->code($input['document'] ?? null);
        return DB::transaction(function () use ($company,$actor,$input,$action,$document) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            if ($action !== 'sp01.order') {
                CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
            }
            // Also checks orders.read, plan integrity, tenant and ledger continuity.
            $issue = app(WorkDocument::class)->run($company,$actor,compact('document'),'sp01.workDocument');
            if ($issue['kind'] !== 'issue') {
                throw new DomainException('Material issue required.');
            }
            $identity = ['company_id'=>$company,'document'=>$document];
            $orders = DB::table('sp01_production_orders')->where($identity);
            $row = (clone $orders)->lockForUpdate()->first();
            $issueDigest = hash('sha256',json_encode($issue,JSON_THROW_ON_ERROR));
            $reference = null;
            $state = null;
            if ($row) {
                if (!hash_equals($row->digest,hash('sha256',$row->snapshot))) {
                    throw new DomainException('Order integrity failure.');
                }
                $state = json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                if ($state['document'] !== $document || $state['company'] !== $company ||
                    $state['issue_digest'] !== $issueDigest) {
                    throw new DomainException('Production context changed.');
                }
                if ($state['status'] === 'finished') {
                    $actual = DB::table('sp01_serials')->where($identity)->orderBy('id')
                        ->lockForUpdate()->get(['serial_key','lot'])->map(fn ($r) => (array)$r)->all();
                    if ($actual !== $this->serialRows($state)) {
                        throw new DomainException('Serial trace mismatch.');
                    }
                }
            } elseif ($action !== 'sp01.startOrder') {
                throw new DomainException('Missing production order.');
            }

            if ($action === 'sp01.order') {
                return $state;
            }
            if ($action === 'sp01.startOrder') {
                $sku = $this->code($input['sku'] ?? null);
                $partner = isset($input['partner']) ? $this->code($input['partner']) : null;
                $external = $input['external_cents'] ?? 0;
                if (!is_int($external) || $external < 0 || $external > 1000000000 ||
                    ($external > 0 && $partner === null) ||
                    $issue['total_cents'] > 9007199254740991 - $external) {
                    throw new DomainException('Invalid subcontract cost.');
                }
                if ($state) {
                    if ($state['sku'] !== $sku || $state['partner'] !== $partner ||
                        $state['external_cents'] !== $external) {
                        throw new DomainException('Order conflict.');
                    }
                    return $state;
                }
                if ($partner !== null && app(Procurement::class)->partner($company,$actor,$partner)['kind'] !== 'subcontractor') {
                    throw new DomainException('Registered subcontractor required.');
                }
                $state = compact('company','document','sku','partner') + [
                    'issue_digest'=>$issueDigest,'units'=>$issue['units'],'material_cents'=>$issue['material_cents'],
                    'labor_cents'=>$issue['labor'],'overhead_cents'=>$issue['overhead'],
                    'external_cents'=>$external,'total_cents'=>$issue['total_cents']+$external,
                    'serials'=>[],'stock'=>null,'history'=>[],
                ];
                $status = 'started';
            } elseif ($action === 'sp01.inspectOrder') {
                $reference = $this->code($input['reference'] ?? null);
                $status = $input['decision'] ?? null;
                if (!in_array($status,['hold','pass'],true) ||
                    $actor === $state['history'][0]['actor'] || $actor === $issue['actor']) {
                    throw new DomainException('Independent inspection required.');
                }
                foreach ($state['history'] as $entry) {
                    if ($entry['reference'] === $reference) {
                        if ($entry['actor'] !== $actor || $entry['status'] !== $status) {
                            throw new DomainException('Inspection conflict.');
                        }
                        return $state;
                    }
                }
                if ($state['status'] !== 'started' && !($state['status'] === 'hold' && $status === 'pass')) {
                    throw new DomainException('Invalid inspection transition.');
                }
            } else {
                $serials = $input['serials'] ?? null;
                if ($state['status'] === 'finished' && $state['serials'] === $serials) {
                    return $state;
                }
                if ($state['status'] !== 'pass' || !is_array($serials) ||
                    !array_is_list($serials) || count($serials) !== $state['units']) {
                    throw new DomainException('Inspection or serial count mismatch.');
                }
                $keys = array_map(fn ($value) => strtoupper($this->code($value)), $serials);
                if (count(array_unique($keys)) !== count($keys)) {
                    throw new DomainException('Duplicate serial.');
                }
                foreach (array_chunk($keys, 400) as $chunk) {
                    if (DB::table('sp01_serials')->where('company_id',$company)
                        ->whereIn('serial_key',$chunk)->lockForUpdate()->first()) {
                        throw new DomainException('Serial in use.');
                    }
                }
                $ledger = app(StockLedger::class);
                $state['stock'] = $ledger->finish($company,$actor,$document,$state['sku'],$state['units'],
                    $state['material_cents'],$state['labor_cents'],$state['overhead_cents'],$state['external_cents']);
                $state['serials'] = $serials;
                foreach (array_chunk($this->serialRows($state), 200) as $batch) {
                    DB::table('sp01_serials')->insert(array_map(fn ($r) => $identity + $r, $batch));
                }
                $status = 'finished';
            }
            $state['status'] = $status;
            $state['history'][] = compact('status','actor','reference') + ['at'=>now()->toIso8601String()];
            $snapshot = json_encode($state,JSON_THROW_ON_ERROR);
            $values = ['snapshot'=>$snapshot,'digest'=>hash('sha256',$snapshot),'updated_at'=>now()];
            if ($row) {
                $orders->update($values);
            } else {
                DB::table('sp01_production_orders')->insert($identity + $values + ['created_at'=>now()]);
            }
            return $state;
        });
    }

    /** Assign serials to actual valuation lots in the order returned by the ledger. */
    private function serialRows(array $state): array
    {
        $rows = [];
        $cost = 0;
        foreach ($state['stock']['lots'] as $lot) {
            if ($lot['quantity'] < 1 || $lot['quantity'] > $state['units'] - count($rows)) {
                throw new DomainException('Invalid finished lot.');
            }
            $cost += $lot['quantity'] * $lot['unit_cents'];
            for ($i=0; $i<$lot['quantity']; $i++) {
                $rows[] = ['serial_key'=>strtoupper($state['serials'][count($rows)]),'lot'=>$lot['lot']];
            }
        }
        if (count($rows) !== $state['units'] || $cost !== $state['total_cents'] ||
            $cost !== $state['stock']['total_cents']) {
            throw new DomainException('Finished lot reconciliation failed.');
        }
        return $rows;
    }
}
