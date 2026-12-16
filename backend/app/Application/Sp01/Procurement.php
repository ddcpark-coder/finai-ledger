<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class Procurement
{
    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new DomainException('Invalid procurement request, conflict or inconsistent evidence.');
        }
    }

    private function identifier(mixed $value): string
    {
        $this->check(is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$value));
        return $value;
    }

    private function decode(object $row): array
    {
        $this->check(hash_equals($row->digest,hash('sha256',$row->snapshot)));
        $data = json_decode($row->snapshot,true,16,JSON_THROW_ON_ERROR);
        $this->check($data['company'] === (int)$row->company_id && $data['actor'] === (int)$row->actor_id
            && $data['category'] === $row->category && $data['reference'] === $row->reference
            && $data['document'] === $row->document);
        return $data['payload'];
    }

    /** Create once or validate the immutable business fields on replay. */
    private function record(int $company,int $actor,string $category,string $reference,
        ?string $document,?array $payload): array
    {
        $row = DB::table('sp01_procurement')->where('company_id',$company)
            ->where(compact('category','reference'))->lockForUpdate()->first();
        if ($row) {
            $old = $this->decode($row);
            $this->check($reference === $row->reference && $document === $row->document &&
                ($payload === null || $payload === $old));
            return [$old,false];
        }
        $this->check($payload !== null);
        $snapshot = json_encode(compact('company','actor','category','reference','document','payload'),JSON_THROW_ON_ERROR);
        DB::table('sp01_procurement')->insert(compact('category','reference','document','snapshot') + [
            'company_id'=>$company,'actor_id'=>$actor,'digest'=>hash('sha256',$snapshot),'created_at'=>now(),
        ]);
        return [$payload,true];
    }

    public function partner(int $company,int $actor,string $partner): array
    {
        $this->check(app()->environment('local','testing') &&
            config('finai.synthetic_commerce_staging_enabled',false));
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        return $this->record($company,$actor,'partner',$this->identifier($partner),null,null)[0];
    }

    public function run(int $company,int $actor,array $input,string $action): array
    {
        $this->check(app()->environment('local','testing') &&
            config('finai.synthetic_commerce_staging_enabled',false) &&
            in_array($action,['sp01.partner','sp01.purchaseOrder','sp01.goodsReceipt','sp01.procurement'],true));
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        if ($action !== 'sp01.procurement') {
            CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
        }
        return DB::transaction(function () use ($company,$actor,$input,$action) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            if ($action === 'sp01.partner') {
                $partner = $this->identifier($input['partner'] ?? null);
                $kind = $input['kind'] ?? null;
                $this->check(in_array($kind,['supplier','subcontractor'],true));
                return $this->record($company,$actor,'partner',$partner,null,compact('partner','kind'))[0];
            }
            $document = $this->identifier($input['document'] ?? null);
            $work = app(WorkDocument::class)->run($company,$actor,compact('document'),'sp01.workDocument');
            $this->check($work['kind'] === 'purchase' && !empty($work['lines']));
            $digest = hash('sha256',json_encode($work,JSON_THROW_ON_ERROR));
            $payload = null;
            if ($action === 'sp01.purchaseOrder') {
                $partner = $this->identifier($input['partner'] ?? null);
                $payload = compact('partner','digest');
            }
            [$order] = $this->record($company,$actor,'order',$document,$document,$payload);
            $this->check($order['digest'] === $digest);
            $partner = $order['partner'];
            [$supplier] = $this->record($company,$actor,'partner',$partner,null,null);
            $this->check($supplier['partner'] === $partner && $supplier['kind'] === 'supplier');
            $lines = [];
            foreach ($work['lines'] as $line) {
                $lines[$line['sku']] = $line + ['received'=>0,'remaining'=>$line['quantity']];
            }
            if ($action === 'sp01.goodsReceipt') {
                $receipt = $this->identifier($input['receipt'] ?? null);
                $sku = $this->identifier($input['sku'] ?? null);
                $lot = $this->identifier($input['lot'] ?? null);
                $quantity = $input['quantity'] ?? null;
                $unit_cents = $input['unit_cents'] ?? null;
                $this->check(isset($lines[$sku]) && is_int($quantity) && $quantity > 0 && $quantity <= 1000000
                    && is_int($unit_cents) && $unit_cents > 0 && $unit_cents <= 1000000000);
                $source = 'GR:'.$receipt;
                $payload=compact('receipt','sku','lot','quantity','unit_cents','source');
                if (array_key_exists('serial',$input)) {
                    $this->check($quantity===1);
                    $serial=$this->identifier($input['serial']);
                    $this->record($company,$actor,'in_serial',strtoupper($serial),$document,compact('receipt','serial'));
                    $payload['serial']=$serial;
                }
                [, $new] = $this->record($company,$actor,'receipt',$receipt,$document,$payload);
                if ($new) {
                    app(StockLedger::class)->receive($company,$actor,$source,$sku,$lot,$quantity,$unit_cents);
                }
            }

            // Recompute coverage inside the same transaction. Overdelivery rolls back lot and journal too.
            $receipts = [];
            $total = 0;
            $rows = DB::table('sp01_procurement')->where('company_id',$company)->where('category','receipt')
                ->where('document',$document)->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $row) {
                $r = $this->decode($row);
                if (isset($r['serial'])) {
                    $this->check($this->record($company,$actor,'in_serial',strtoupper($r['serial']),$document,null)[0]
                        === ['receipt'=>$r['receipt'],'serial'=>$r['serial']]);
                }
                $sku = $r['sku'];
                $qty = $r['quantity'];
                $amount = $qty*$r['unit_cents'];
                $this->check($row->document === $document && isset($lines[$sku]) &&
                    $qty <= $lines[$sku]['remaining'] && $amount <= 9007199254740991 - $total);
                $movement = DB::table('sp01_movements')->where('company_id',$company)
                    ->where('source',$r['source'])->lockForUpdate()->first();
                $this->check($movement && $movement->kind === 'receipt' && $movement->sku === $sku
                    && $movement->source === 'GR:'.$row->reference && $movement->lot === $r['lot']
                    && (int)$movement->actor_id === (int)$row->actor_id
                    && (int)$movement->quantity === $qty && (int)$movement->cost_cents === $amount);
                $lines[$sku]['remaining'] -= $qty;
                $lines[$sku]['received'] += $qty;
                $total += $amount;
                $receipts[] = $r;
            }
            $status = !$receipts ? 'open' : (max(array_column($lines,'remaining')) ? 'partial' : 'received');
            return $supplier + compact('document','status','receipts') +
                ['lines'=>array_values($lines),'total_cents'=>$total];
        });
    }
}
