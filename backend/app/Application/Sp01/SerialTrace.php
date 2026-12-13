<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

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
                    'materials'=>$issue['lines'],'plan_digest'=>$issue['plan_digest']];
            }
            throw new DomainException('Serial lot mismatch.');
        });
    }
}
