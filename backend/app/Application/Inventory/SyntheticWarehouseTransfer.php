<?php

namespace App\Application\Inventory;

use App\Domain\Documents\DocumentApprovalPolicy;
use Illuminate\Support\Facades\DB;

/** Application-only, synthetic stock inspection and non-posting transfer simulation. */
final class SyntheticWarehouseTransfer
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Synthetic inventory action refused.');
    }
    private function guard(int $company,int $actor,string $permission): void
    {
        $this->require(app()->environment('local','testing') &&
            config('finai.synthetic_warehouse_transfer_enabled',false));
        $this->require(DB::table('company_user as m')->join('companies as c','c.id','=','m.company_id')
            ->join('users as u','u.id','=','m.user_id')->join('roles as r','r.id','=','m.role_id')
            ->join('permission_role as pr','pr.role_id','=','r.id')->join('permissions as p','p.id','=','pr.permission_id')
            ->where('m.company_id',$company)->where('m.user_id',$actor)->where('m.status','active')
            ->where('c.active',true)->where('u.active',true)->whereNotNull('u.email_verified_at')
            ->where('p.key',$permission)->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])
                ->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
    }
    private function transaction(int $company,int $actor,string $permission,callable $fn): mixed
    {
        $this->require(app()->environment('local','testing') &&
            config('finai.synthetic_warehouse_transfer_enabled',false));
        return DB::transaction(function() use($company,$actor,$permission,$fn) {
            $this->require(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first()!==null);
            $this->guard($company,$actor,$permission);
            return $fn();
        },1);
    }
    /** Exact integer units of 0.0001; reject out-of-pilot precision or magnitude. */
    private function units(mixed $value): int
    {
        $s=(string)$value;
        $this->require((bool)preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,4})?$/D',$s));
        [$whole,$fraction]=array_pad(explode('.',$s,2),2,'');
        return (int)$whole*10000+(int)str_pad($fraction,4,'0');
    }
    private function product(int $company,int $product): object
    {
        $row=DB::table('products')->where('id',$product)->where('company_id',$company)
            ->where('active',true)->where('track_inventory',true)->where('currency','EUR')->lockForUpdate()->first();
        $this->require($row!==null && (bool)preg_match('/^SYN-STOCK-[0-9]{1,12}$/D',$row->sku) &&
            $row->name==='Synthetic inventory product' && $row->barcode===null && $row->description===null);
        return $row;
    }
    private function location(int $company,int $warehouse,int $location): array
    {
        $w=DB::table('warehouses')->where('id',$warehouse)->where('company_id',$company)->where('active',true)->lockForUpdate()->first();
        $l=DB::table('warehouse_locations')->where('id',$location)->where('warehouse_id',$warehouse)->where('active',true)->lockForUpdate()->first();
        $this->require($w!==null && $l!==null && (bool)preg_match('/^SYN-WH-[0-9]{1,12}$/D',$w->code) &&
            (bool)preg_match('/^SYN-LOC-[0-9]{1,12}$/D',$l->code) && $w->address===null);
        return ['warehouseId'=>$warehouse,'locationId'=>$location,'warehouseCode'=>$w->code,'locationCode'=>$l->code];
    }
    private function availabilityLocked(int $company,int $product): array
    {
        $p=$this->product($company,$product);
        $rows=DB::table('inventory_balances')->where('product_id',$product)->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($rows->count()<=100);
        $locations=[];$total=['onHand'=>0,'reserved'=>0,'available'=>0,'incoming'=>0];
        foreach ($rows as $b) {
            $this->require((int)$b->company_id===$company);
            $l=$this->location($company,(int)$b->warehouse_id,(int)$b->warehouse_location_id);
            $amounts=['onHand'=>$this->units($b->on_hand),'reserved'=>$this->units($b->reserved),
                'available'=>$this->units($b->available),'incoming'=>$this->units($b->incoming)];
            $this->require($amounts['onHand']-$amounts['reserved']===$amounts['available']);
            foreach ($amounts as $key=>$v) $total[$key]+=$v;
            $locations[]=$l+$amounts;
        }
        return ['companyId'=>$company,'productId'=>$product,'sku'=>$p->sku,'scale'=>10000,
            'syntheticOnly'=>true,'locations'=>$locations,'totals'=>$total];
    }
    public function availability(int $company,int $actor,int $product): array
    {
        return $this->transaction($company,$actor,'inventory.read',fn()=>$this->availabilityLocked($company,$product));
    }
    private function previewLocked(int $company,int $product,int $fromWarehouse,int $fromLocation,int $toWarehouse,int $toLocation,int $quantity,string $reference): array
    {
        $this->require($quantity>0 && $quantity<=1000000000 && (bool)preg_match('/^SYN-TR-[0-9]{1,12}$/D',$reference) &&
            ($fromWarehouse!==$toWarehouse || $fromLocation!==$toLocation));
        $view=$this->availabilityLocked($company,$product);
        $from=$this->location($company,$fromWarehouse,$fromLocation);$to=$this->location($company,$toWarehouse,$toLocation);
        $empty=['onHand'=>0,'reserved'=>0,'available'=>0,'incoming'=>0];
        $from+=$empty;$to+=$empty;
        foreach ($view['locations'] as $l) {
            if ($l['warehouseId']===$fromWarehouse && $l['locationId']===$fromLocation) $from=$l;
            if ($l['warehouseId']===$toWarehouse && $l['locationId']===$toLocation) $to=$l;
        }
        $this->require($quantity<=$from['available']);
        $policy=DocumentApprovalPolicy::forCompany($company);
        $plan=['companyId'=>$company,'productId'=>$product,'reference'=>$reference,'scale'=>10000,'quantity'=>$quantity,
            'from'=>$from,'to'=>$to,'projectedFromAvailable'=>$from['available']-$quantity,
            'projectedToAvailable'=>$to['available']+$quantity,'policyVersion'=>$policy['version'],
            'requiresApproval'=>DocumentApprovalPolicy::requiresApproval('stock_transfer',$policy['defaultMode'],$policy['overrides']),
            'syntheticOnly'=>true,'posted'=>false];
        return $plan+['snapshot'=>hash('sha256',json_encode([$plan,$policy],JSON_THROW_ON_ERROR))];
    }
    public function preview(int $company,int $actor,int $product,int $fw,int $fl,int $tw,int $tl,int $quantity,string $reference,bool $asApprover=false): array
    {
        return $this->transaction($company,$actor,$asApprover?'inventory.approve':'inventory.write',
            fn()=>$this->previewLocked($company,$product,$fw,$fl,$tw,$tl,$quantity,$reference));
    }
    private function prior(int $company,string $reference,string $event): ?object
    {
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_stock_transfer')
            ->where('entity_id',$reference)->where('event_type',$event)->orderByDesc('id')->limit(2)->get();
        $this->require($rows->count()<=1);
        return $rows->first();
    }
    private function record(int $company,int $actor,string $reference,string $event,array $plan): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_stock_transfer',
            'entity_id'=>$reference,'event_type'=>$event,'metadata'=>json_encode($plan,JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }
    public function approve(int $company,int $actor,int $product,int $fw,int $fl,int $tw,int $tl,int $quantity,string $reference,string $expected): void
    {
        $this->transaction($company,$actor,'inventory.approve',function() use($company,$actor,$product,$fw,$fl,$tw,$tl,$quantity,$reference,$expected) {
            $p=$this->previewLocked($company,$product,$fw,$fl,$tw,$tl,$quantity,$reference);
            $this->require($p['requiresApproval'] && hash_equals($p['snapshot'],$expected) &&
                !$this->prior($company,$reference,'synthetic_inventory.transfer_simulated'));
            $old=$this->prior($company,$reference,'synthetic_inventory.transfer_approved');
            if ($old) {
                $this->require((int)$old->actor_user_id===$actor && json_decode($old->metadata,true,16,JSON_THROW_ON_ERROR)===$p);
                return;
            }
            $this->record($company,$actor,$reference,'synthetic_inventory.transfer_approved',$p);
        });
    }
    public function simulate(int $company,int $actor,int $product,int $fw,int $fl,int $tw,int $tl,int $quantity,string $reference,string $expected): array
    {
        return $this->transaction($company,$actor,'inventory.write',function() use($company,$actor,$product,$fw,$fl,$tw,$tl,$quantity,$reference,$expected) {
            $p=$this->previewLocked($company,$product,$fw,$fl,$tw,$tl,$quantity,$reference);
            $this->require(hash_equals($p['snapshot'],$expected));
            $approval=$this->prior($company,$reference,'synthetic_inventory.transfer_approved');
            // A reference with approval history cannot be repurposed after a policy change.
            if ($approval!==null) $this->require(json_decode($approval->metadata,true,16,JSON_THROW_ON_ERROR)===$p);
            if ($p['requiresApproval']) {
                $this->require($approval!==null && json_decode($approval->metadata,true,16,JSON_THROW_ON_ERROR)===$p);
                $this->guard($company,(int)$approval->actor_user_id,'inventory.approve');
            }
            $old=$this->prior($company,$reference,'synthetic_inventory.transfer_simulated');
            if ($old) $this->require((int)$old->actor_user_id===$actor && json_decode($old->metadata,true,16,JSON_THROW_ON_ERROR)===$p);
            else $this->record($company,$actor,$reference,'synthetic_inventory.transfer_simulated',$p);
            return $p+['status'=>'simulated','stockChanged'=>false];
        });
    }
}
