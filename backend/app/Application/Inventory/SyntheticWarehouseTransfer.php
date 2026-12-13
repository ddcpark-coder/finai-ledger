<?php

namespace App\Application\Inventory;

use App\Domain\Documents\DocumentApprovalPolicy;
use App\Domain\Inventory\StockValuation;
use App\Application\Documents\SyntheticCommercialDocumentChain;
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
    /** Existing rounded average_cost is only an illustrative opening basis. */
    private function openingLocked(int $company,int $product,array $location): array
    {
        $row=DB::table('inventory_balances')->where('company_id',$company)->where('product_id',$product)
            ->where('warehouse_id',$location['warehouseId'])->where('warehouse_location_id',$location['locationId'])
            ->lockForUpdate()->first();
        $quantity=$row?$this->units($row->on_hand):0;
        $cost=$row && $row->average_cost!==null?$this->units($row->average_cost):null;
        return StockValuation::opening($quantity,$cost);
    }

    /** Separate read-only projection; not an approval snapshot or stock transaction. */
    public function valuationPreview(int $company,int $actor,int $product,int $fw,int $fl,int $tw,int $tl,int $quantity,string $reference): array
    {
        return $this->transaction($company,$actor,'inventory.write',function() use($company,$product,$fw,$fl,$tw,$tl,$quantity,$reference) {
            $plan=$this->previewLocked($company,$product,$fw,$fl,$tw,$tl,$quantity,$reference);
            $from=$this->openingLocked($company,$product,$plan['from']);
            $to=$this->openingLocked($company,$product,$plan['to']);
            $valuation=StockValuation::transfer($from['quantity'],$from['value'],$to['quantity'],$to['value'],$quantity);
            return ['companyId'=>$company,'productId'=>$product,'reference'=>$reference,
                'quantityScale'=>10000,'unitCostScale'=>10000,'valueScale'=>100000000,'currency'=>'EUR',
                'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false,'openingBasis'=>'rounded_average_cost',
                'fromBefore'=>$from,'toBefore'=>$to]+$valuation;
        });
    }

    public function receiptValuationPreview(int $company,int $actor,int $product,int $warehouse,int $location,int $quantity,int $cost): array
    {
        return $this->transaction($company,$actor,'inventory.write',function() use($company,$product,$warehouse,$location,$quantity,$cost) {
            $this->availabilityLocked($company,$product);
            $place=$this->location($company,$warehouse,$location);
            $before=$this->openingLocked($company,$product,$place);
            return ['companyId'=>$company,'productId'=>$product,'warehouseId'=>$warehouse,'locationId'=>$location,
                'quantityScale'=>10000,'unitCostScale'=>10000,'valueScale'=>100000000,'currency'=>'EUR',
                'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false,'openingBasis'=>'rounded_average_cost',
                'before'=>$before]+StockValuation::receipt($before['quantity'],$before['value'],$quantity,$cost);
        });
    }

    /** Separate persistent QA ledger. Never use hosted MariaDB or legacy stock tables for writes. */
    private function qaGuard(): void
    {
        $this->require(app()->environment('local','testing') &&
            config('finai.synthetic_persistent_valuation_enabled',false) &&
            DB::connection()->getDriverName()==='sqlite');
    }

    private function qaPosition(int $company,int $product,array $place): array
    {
        $row=DB::table('qa_valuation_positions')->where('company_id',$company)->where('product_id',$product)
            ->where('warehouse_id',$place['warehouseId'])->where('warehouse_location_id',$place['locationId'])
            ->lockForUpdate()->first();
        $this->require(!$row || (is_int($row->quantity) && is_int($row->value) && is_int($row->version)));
        $version=$row?(int)$row->version:0;
        $this->require($version>=0 && $version<2147483647 && (!$row || $version>0));
        return $place+StockValuation::state($row?(int)$row->quantity:0,$row?(int)$row->value:0)+['version'=>$version];
    }

    /** Reserved quantities are kept in immutable QA operation plans, not real inventory. */
    private function reservationPlan(object $row,int $company): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $input=$p['input']??null;
        $this->require(is_array($input) && ($input['reference']??null)===$row->reference &&
            ($input['source']['companyId']??null)===$company && ($input['source']['kind']??null)==='sales_order' &&
            is_int($input['source']['documentId']??null) &&
            $row->reference==='SYN-VAL-RS-'.$input['source']['documentId'] &&
            is_array($input['mapping']??null) && is_array($input['source']['items']??null) &&
            array_is_list($input['mapping']) && count($input['mapping'])===count($input['source']['items']) &&
            count($input['mapping'])>=1 && count($input['mapping'])<=100);
        $this->qaStored($row,$company,$input,$row->snapshot);
        $this->require(($p['syntheticOnly']??null)===true && ($p['stockChanged']??null)===false &&
            ($p['posted']??null)===false && is_int($row->applied_by) && $row->applied_by>0);
        $seen=[];
        foreach ($input['mapping'] as $i=>$m) {
            $q=$input['source']['items'][$i]['quantity']??null;
            $this->require(is_array($m) && count($m)===3 && is_int($m['product']??null) &&
                is_int($m['warehouse']??null) && is_int($m['location']??null) && min($m)>0 &&
                !isset($seen[$m['product']]) && is_int($q) && $q>=1 && $q<=10000);
            $seen[$m['product']]=true;
        }
        return $p;
    }

    private function qaReserved(int $company,int $product,array $place): int
    {
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)
            ->where('reference','like','SYN-VAL-RS-%')->where('status','reserved')->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($rows->count()<=100);
        $total=0;
        foreach ($rows as $row) {
            $input=$this->reservationPlan($row,$company)['input'];
            foreach ($input['mapping'] as $i=>$m) {
                if ($m['product']===$product && $m['warehouse']===$place['warehouseId'] && $m['location']===$place['locationId'])
                    $total+=$input['source']['items'][$i]['quantity']*10000;
            }
        }
        $production=DB::table('qa_valuation_operations')->where('company_id',$company)
            ->where('reference','like','SYN-VAL-WO-%')->where('status','production_reserved')
            ->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($production->count()<=100);
        foreach ($production as $row) {
            $plan=$this->productionStored($company,$row);
            $history=$this->productionStageHistory($company,$row,$plan);
            foreach ($plan['lines'] as $idx=>$line)
                if ($line['product']===$product && $line['position']['warehouseId']===$place['warehouseId'] &&
                    $line['position']['locationId']===$place['locationId']) $total+=max(0,$line['required']-$history['consumed'][$idx]);
        }
        return $total;
    }

    private function qaUnreserved(int $company,int $product,array $position): int
    {
        $reserved=$this->qaReserved($company,$product,$position);
        $this->require($reserved<=$position['quantity']);
        return $position['quantity']-$reserved;
    }

    public function qaAvailability(int $company,int $actor,int $product,int $warehouse,int $location): array
    {
        $this->qaGuard();
        return $this->transaction($company,$actor,'inventory.read',function() use($company,$product,$warehouse,$location) {
            $this->product($company,$product);
            $p=$this->qaPosition($company,$product,$this->location($company,$warehouse,$location));
            $available=$this->qaUnreserved($company,$product,$p);
            return ['companyId'=>$company,'productId'=>$product,'syntheticOnly'=>true,'scale'=>10000,
                'reserved'=>$p['quantity']-$available,'available'=>$available]+$p;
        });
    }

    /** Reserve all lines of an already released synthetic order; no stock/value movement. */
    public function qaOrderReservation(int $company,int $actor,int $order,array $mapping,string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require($order>0 && $order<=999999999999 && in_array($action,['preview','reserve'],true) &&
            ($action==='preview'?$expected===null:is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected)));
        return $this->transaction($company,$actor,'inventory.write',function() use($company,$actor,$order,$mapping,$action,$expected) {
            $source=app(SyntheticCommercialDocumentChain::class)->inventoryBatchSourceProof($company,$actor,'sales_order',$order);
            $this->require(array_is_list($mapping) && count($mapping)===count($source['items']));
            $canonical=[];$seen=[];
            foreach ($mapping as $m) {
                $this->require(is_array($m) && count($m)===3 && is_int($m['product']??null) && is_int($m['warehouse']??null) &&
                    is_int($m['location']??null) && min($m)>0 && !isset($seen[$m['product']]));
                $master=$this->product($company,$m['product']);
                $this->require(DB::table('units_of_measure')->where('company_id',$company)->where('id',$master->unit_of_measure_id)
                    ->where('code','SYN-KOS')->exists());
                $this->location($company,$m['warehouse'],$m['location']);
                $seen[$m['product']]=true;
                $canonical[]=['product'=>$m['product'],'warehouse'=>$m['warehouse'],'location'=>$m['location']];
            }
            $reference='SYN-VAL-RS-'.$order;
            $input=['reference'=>$reference,'source'=>$source,'mapping'=>$canonical];
            $old=$this->qaOperation($company,$reference);
            if ($old) {
                $this->require($action==='reserve' && $old->status==='reserved' && (int)$old->applied_by===$actor);
                return $this->qaStored($old,$company,$input,$expected)+['status'=>'reserved','replayed'=>true];
            }
            // This slice reserves the whole order before any delivery has been derived.
            $this->require(!DB::table('delivery_notes')->where('sales_order_id',$order)->exists());
            $this->require(DB::table('qa_valuation_operations')->where('company_id',$company)
                ->where('reference','like','SYN-VAL-RS-%')->where('status','reserved')->count()<100);
            $lines=[];
            foreach ($canonical as $i=>$m) {
                $p=$this->qaPosition($company,$m['product'],$this->location($company,$m['warehouse'],$m['location']));
                $q=$source['items'][$i]['quantity']*10000;
                $free=$this->qaUnreserved($company,$m['product'],$p);
                $this->require($q<=$free);
                $lines[]=['product'=>$m['product'],'before'=>$p,'quantity'=>$q,'availableBefore'=>$free,'availableAfter'=>$free-$q];
            }
            $plan=['companyId'=>$company,'input'=>$input,'lines'=>$lines,'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
            $plan['snapshot']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
            if ($action==='preview') return $plan;
            $this->require(hash_equals($plan['snapshot'],$expected));
            foreach ($lines as $l) $this->qaSavePosition($company,$l['product'],$l['before'],$l['before']);
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,'snapshot'=>$expected,
                'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),'status'=>'reserved','applied_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return $plan+['status'=>'reserved','replayed'=>false];
        });
    }

    /** Release the complete reservation. The original source may no longer be reviewable. */
    public function qaReleaseReservation(int $company,int $actor,int $order,string $expected): array
    {
        $this->qaGuard();
        $this->require($order>0 && $order<=999999999999 && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected));
        return $this->transaction($company,$actor,'inventory.write',function() use($company,$actor,$order,$expected) {
            $this->guard($company,$actor,'orders.read');
            $row=$this->qaOperation($company,'SYN-VAL-RS-'.$order);
            $this->require($row!==null && $row->status==='reserved' && $row->snapshot===$expected);
            $p=$this->reservationPlan($row,$company);
            foreach ($p['input']['mapping'] as $m) {
                $this->product($company,$m['product']);
                $pos=$this->qaPosition($company,$m['product'],$this->location($company,$m['warehouse'],$m['location']));
                $this->qaUnreserved($company,$m['product'],$pos);
                $this->qaSavePosition($company,$m['product'],$pos,$pos);
            }
            $this->require(DB::table('qa_valuation_operations')->where('id',$row->id)->where('status','reserved')->update(
                ['status'=>'released','updated_at'=>now()])===1);
            $this->qaAudit($company,$actor,$row->reference,'synthetic_inventory.reservation_released',$expected);
            return ['companyId'=>$company,'reference'=>$row->reference,'status'=>'released','syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        });
    }

    private function qaAudit(int $company,int $actor,string $reference,string $event,string $snapshot): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_valuation_qa',
            'entity_id'=>$reference,'event_type'=>$event,'metadata'=>json_encode(['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }

    /** Revoke a pending batch approval even when the original valuation snapshot is stale. */
    public function qaCancelBatchApproval(int $company,int $actor,string $reference,string $expected): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-B[PD]-[0-9]{1,12}-[0-9]{1,12}$/D',$reference) &&
            (bool)preg_match('/^[a-f0-9]{64}$/D',$expected));
        return $this->transaction($company,$actor,'inventory.approve',function() use($company,$actor,$reference,$expected) {
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && $row->status==='approved' && $row->applied_by===null && $row->snapshot===$expected);
            $plan=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);$input=$plan['input']??null;
            $this->require(is_array($input) && ($input['reference']??null)===$reference);
            $this->qaStored($row,$company,$input,$expected);
            $this->guard($company,$actor,str_starts_with($reference,'SYN-VAL-BP-')?'procurement.read':'orders.read');
            $this->require(DB::table('qa_valuation_operations')->where('id',$row->id)->where('status','approved')->update(
                ['status'=>'cancelled','updated_at'=>now()])===1);
            $this->qaAudit($company,$actor,$reference,'synthetic_inventory.batch_approval_cancelled',$expected);
            return ['companyId'=>$company,'reference'=>$reference,'status'=>'cancelled','syntheticOnly'=>true,'posted'=>false];
        });
    }

    private function qaInputs(int $product,string $kind,int $warehouse,int $location,int $quantity,?int $cost,
        ?int $targetWarehouse,?int $targetLocation,string $reference): array
    {
        $this->require(in_array($kind,['receipt','issue','transfer'],true) &&
            $product>0 && $warehouse>0 && $location>0 && $quantity>0 && $quantity<=StockValuation::MAX_QUANTITY &&
            (bool)preg_match('/^SYN-VAL-[0-9]{1,12}$/D',$reference));
        $this->require($kind==='receipt'?($cost!==null && $cost>=0 && $cost<=StockValuation::MAX_COST):$cost===null);
        $this->require($kind==='transfer'?($targetWarehouse!==null && $targetLocation!==null && $targetWarehouse>0 &&
            $targetLocation>0 && ($warehouse!==$targetWarehouse || $location!==$targetLocation)):
            ($targetWarehouse===null && $targetLocation===null));
        return compact('product','kind','warehouse','location','quantity','cost','targetWarehouse','targetLocation','reference');
    }

    private function qaPlan(int $company,array $input): array
    {
        $this->product($company,$input['product']);
        $from=$this->qaPosition($company,$input['product'],$this->location($company,$input['warehouse'],$input['location']));
        $to=null;$toAfter=null;
        if ($input['kind']!=='receipt') $this->require($input['quantity']<=$this->qaUnreserved($company,$input['product'],$from));
        if ($input['kind']==='receipt') {
            $result=StockValuation::receipt($from['quantity'],$from['value'],$input['quantity'],$input['cost']);
            $after=$result['after'];$movementValue=$result['receivedValue'];
        } elseif ($input['kind']==='issue') {
            $result=StockValuation::issue($from['quantity'],$from['value'],$input['quantity']);
            $after=$result['after'];$movementValue=$result['issuedValue'];
        } else {
            $to=$this->qaPosition($company,$input['product'],$this->location($company,$input['targetWarehouse'],$input['targetLocation']));
            $result=StockValuation::transfer($from['quantity'],$from['value'],$to['quantity'],$to['value'],$input['quantity']);
            $after=$result['fromAfter'];$toAfter=$result['toAfter'];$movementValue=$result['transferredValue'];
        }
        $policy=DocumentApprovalPolicy::forCompany($company);
        $documentType=match($input['kind']) {'receipt'=>'receipt_note','issue'=>'other_document','transfer'=>'stock_transfer'};
        $plan=['companyId'=>$company,'input'=>$input,'fromBefore'=>$from,'fromAfter'=>$after,'toBefore'=>$to,'toAfter'=>$toAfter,
            'movementValue'=>$movementValue,'policy'=>$policy,'documentType'=>$documentType,
            'requiresApproval'=>DocumentApprovalPolicy::requiresApproval($documentType,$policy['defaultMode'],$policy['overrides']),
            'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        return $plan+['snapshot'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))];
    }

    public function qaPreview(int $company,int $actor,int $product,string $kind,int $warehouse,int $location,int $quantity,
        ?int $cost,?int $targetWarehouse,?int $targetLocation,string $reference,bool $asApprover=false): array
    {
        $this->qaGuard();
        $input=$this->qaInputs($product,$kind,$warehouse,$location,$quantity,$cost,$targetWarehouse,$targetLocation,$reference);
        return $this->transaction($company,$actor,$asApprover?'inventory.approve':'inventory.write',
            fn()=>$this->qaPlan($company,$input));
    }

    private function qaOperation(int $company,string $reference): ?object
    {
        return DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference',$reference)->lockForUpdate()->first();
    }

    private function qaStored(object $row,int $company,array $input,string $expected): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && ($p['companyId']??null)===$company && ($p['input']??null)===$input &&
            ($p['snapshot']??null)===$expected && $row->snapshot===$expected);
        $body=$p;unset($body['snapshot']);
        $this->require(hash_equals($expected,hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))));
        return $p;
    }

    public function qaApprove(int $company,int $actor,int $product,string $kind,int $warehouse,int $location,int $quantity,
        ?int $cost,?int $targetWarehouse,?int $targetLocation,string $reference,string $expected): void
    {
        $this->qaGuard();
        $input=$this->qaInputs($product,$kind,$warehouse,$location,$quantity,$cost,$targetWarehouse,$targetLocation,$reference);
        $this->transaction($company,$actor,'inventory.approve',fn()=>$this->qaApproveLocked($company,$actor,$input,$expected));
    }

    private function qaApproveLocked(int $company,int $actor,array $input,string $expected): void
    {
            $reference=$input['reference'];
            $plan=$this->qaPlan($company,$input);
            $this->require($plan['requiresApproval'] && hash_equals($plan['snapshot'],$expected));
            $old=$this->qaOperation($company,$reference);
            if ($old) {
                $this->require($old->status==='approved' && (int)$old->approved_by===$actor &&
                    $this->qaStored($old,$company,$input,$expected)===$plan);
                return;
            }
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,'snapshot'=>$expected,
                'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),'approved_by'=>$actor,'status'=>'approved',
                'created_at'=>now(),'updated_at'=>now()]);
    }

    private function qaSavePosition(int $company,int $product,array $before,array $after): void
    {
        $key=['company_id'=>$company,'product_id'=>$product,'warehouse_id'=>$before['warehouseId'],
            'warehouse_location_id'=>$before['locationId']];
        $values=['quantity'=>$after['quantity'],'value'=>$after['value'],'version'=>$before['version']+1];
        if ($before['version']===0) DB::table('qa_valuation_positions')->insert($key+$values);
        else $this->require(DB::table('qa_valuation_positions')->where($key)->where('version',$before['version'])
            ->where('quantity',$before['quantity'])->where('value',$before['value'])->update($values)===1);
    }

    public function qaApply(int $company,int $actor,int $product,string $kind,int $warehouse,int $location,int $quantity,
        ?int $cost,?int $targetWarehouse,?int $targetLocation,string $reference,string $expected): array
    {
        $this->qaGuard();
        $input=$this->qaInputs($product,$kind,$warehouse,$location,$quantity,$cost,$targetWarehouse,$targetLocation,$reference);
        return $this->transaction($company,$actor,'inventory.write',fn()=>$this->qaApplyLocked($company,$actor,$input,$expected));
    }

    private function qaApplyLocked(int $company,int $actor,array $input,string $expected): array
    {
            $reference=$input['reference'];
            $old=$this->qaOperation($company,$reference);
            if ($old && $old->status==='applied') {
                $this->require((int)$old->applied_by===$actor);
                return $this->qaStored($old,$company,$input,$expected)+['status'=>'applied','qaLedgerChanged'=>false,'replayed'=>true];
            }
            $plan=$this->qaPlan($company,$input);
            $this->require(hash_equals($plan['snapshot'],$expected));
            if ($old) {
                $this->require($old->status==='approved' && $plan['requiresApproval'] &&
                    $this->qaStored($old,$company,$input,$expected)===$plan);
                $this->guard($company,(int)$old->approved_by,'inventory.approve');
                if (isset($input['source'])) {
                    $proof=$input['source'];
                    $this->require(app(SyntheticCommercialDocumentChain::class)->inventorySourceProof(
                        $company,(int)$old->approved_by,$proof['kind'],$proof['documentId'])===$proof);
                }
            } else $this->require(!$plan['requiresApproval']);
            $this->qaSavePosition($company,$input['product'],$plan['fromBefore'],$plan['fromAfter']);
            if ($plan['toBefore']!==null) $this->qaSavePosition($company,$input['product'],$plan['toBefore'],$plan['toAfter']);
            if ($old) $this->require(DB::table('qa_valuation_operations')->where('id',$old->id)->where('status','approved')
                ->update(['status'=>'applied','applied_by'=>$actor,'updated_at'=>now()])===1);
            else DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,
                'snapshot'=>$expected,'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),'status'=>'applied','applied_by'=>$actor,
                'created_at'=>now(),'updated_at'=>now()]);
            return $plan+['status'=>'applied','qaLedgerChanged'=>true,'replayed'=>false];
    }

    /**
     * Explicit single-line QA mapping. Commercial pilot lines deliberately have
     * no product ID. Never infer a real SKU or claim a receipt/reservation.
     * Reserved document references cannot be passed to standalone QA methods.
     */
    public function qaDocumentAction(int $company,int $actor,string $documentKind,int $documentId,int $product,
        int $warehouse,int $location,string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(in_array($documentKind,['purchase_order','delivery_note'],true) && $documentId>0 &&
            in_array($action,['preview','review','approve','apply'],true) &&
            (in_array($action,['preview','review'],true)?$expected===null:
                (is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        $permission=in_array($action,['review','approve'],true)?'inventory.approve':'inventory.write';
        return $this->transaction($company,$actor,$permission,function() use($company,$actor,$documentKind,$documentId,$product,$warehouse,$location,$action,$expected) {
            $this->require(!DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_trace_document')
                ->where('entity_id',$documentKind.'-'.$documentId)->exists());
            $source=app(SyntheticCommercialDocumentChain::class)->inventorySourceProof($company,$actor,$documentKind,$documentId);
            $prefix=($documentKind==='purchase_order'?'SYN-VAL-BP-':'SYN-VAL-BD-').$documentId.'-';
            $this->require(!DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')->exists());
            $master=$this->product($company,$product);
            $this->require(DB::table('units_of_measure')->where('company_id',$company)
                ->where('id',$master->unit_of_measure_id)->where('code','SYN-KOS')->exists());
            $item=$source['item'];
            $receipt=$documentKind==='purchase_order';
            // Quantity is whole units; price is net cents, not gross or tax.
            $quantity=$item['quantity']*10000;
            $cost=$receipt?$item['unitCents']*100:null;
            $input=$this->qaInputs($product,$receipt?'receipt':'issue',$warehouse,$location,$quantity,$cost,null,null,'SYN-VAL-1');
            $input['reference']=($receipt?'SYN-VAL-PO-':'SYN-VAL-DN-').$documentId;
            $input['source']=$source;
            $input['mapping']='explicit_single_line_synthetic';
            if ($action==='approve') {
                $this->qaApproveLocked($company,$actor,$input,$expected);
                return ['companyId'=>$company,'reference'=>$input['reference'],'status'=>'approved','syntheticOnly'=>true,'posted'=>false];
            }
            if ($action==='apply') return $this->qaApplyLocked($company,$actor,$input,$expected);
            // Once applied, a different mapping cannot generate a new usable plan.
            $old=$this->qaOperation($company,$input['reference']);
            if ($old) {
                $this->require($old->status==='approved');
                $plan=$this->qaPlan($company,$input);
                $this->require($this->qaStored($old,$company,$input,$plan['snapshot'])===$plan);
                return $plan;
            }
            return $this->qaPlan($company,$input);
        });
    }

    /** Separate batch reference namespace; old single-line operations cannot mix with batches. */
    private function batchContext(int $company,int $actor,string $kind,int $id,string $batch,array $mapping,array $quantities): array
    {
        $this->require(in_array($kind,['purchase_order','delivery_note'],true) && $id>0 && $id<=999999999999 &&
            (bool)preg_match('/^[0-9]{1,12}$/D',$batch));
        $this->require(!DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_trace_document')
            ->where('entity_id',$kind.'-'.$id)->exists());
        $source=app(SyntheticCommercialDocumentChain::class)->inventoryBatchSourceProof($company,$actor,$kind,$id);
        $receipt=$kind==='purchase_order';
        $prefix=($receipt?'SYN-VAL-BP-':'SYN-VAL-BD-').$id.'-';
        $reference=$prefix.$batch;
        $this->require(!$this->qaOperation($company,($receipt?'SYN-VAL-PO-':'SYN-VAL-DN-').$id));
        $items=$source['items'];$n=count($items);
        $this->require(array_is_list($mapping) && count($mapping)===$n && array_is_list($quantities) && count($quantities)===$n);
        $seen=[];$canonical=[];$any=false;
        foreach ($mapping as $i=>$m) {
            $this->require(is_array($m) && count($m)===3 && is_int($m['product']??null) && is_int($m['warehouse']??null) &&
                is_int($m['location']??null) && min($m)>0 && !isset($seen[$m['product']]));
            $master=$this->product($company,$m['product']);
            $this->require(DB::table('units_of_measure')->where('company_id',$company)->where('id',$master->unit_of_measure_id)
                ->where('code','SYN-KOS')->exists());
            $this->location($company,$m['warehouse'],$m['location']);
            $seen[$m['product']]=true;
            $canonical[]=['product'=>$m['product'],'warehouse'=>$m['warehouse'],'location'=>$m['location']];
            $q=$quantities[$i];
            $this->require(is_int($q) && $q>=0 && $q<=$items[$i]['quantity'] && ($receipt || $q===$items[$i]['quantity']));
            $any=$any||$q>0;
        }
        $this->require($any && (!isset($source['mrpMapping']) || $source['mrpMapping']===$canonical));
        $input=['reference'=>$reference,'source'=>$source,'mapping'=>$canonical,'quantities'=>$quantities];
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')
            ->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($rows->count()<=100);
        $received=array_fill(0,$n,0);$current=null;
        foreach ($rows as $row) {
            $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
            $previous=$p['input']??null;
            if ($row->status==='cancelled') {
                $this->require($row->reference!==$reference && is_array($previous) &&
                    ($previous['reference']??null)===$row->reference && $row->applied_by===null);
                $this->qaStored($row,$company,$previous,$row->snapshot);
                $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_valuation_qa')
                    ->where('entity_id',$row->reference)->where('event_type','synthetic_inventory.batch_approval_cancelled')->limit(2)->get();
                $this->require($events->count()===1 && json_decode($events->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['snapshot'=>$row->snapshot]);
                continue;
            }
            $this->require(is_array($previous) && ($previous['reference']??null)===$row->reference &&
                ($previous['source']??null)===$source && ($previous['mapping']??null)===$canonical &&
                is_array($previous['quantities']??null) && array_is_list($previous['quantities']) &&
                count($previous['quantities'])===$n);
            $this->qaStored($row,$company,$previous,$row->snapshot);
            $this->require(in_array($row->status,['approved','applied'],true));
            if ($row->reference===$reference) {
                $this->require($previous===$input);
                $current=$row;
                continue;
            }
            // Only one pending approved batch; never mix a whole delivery with another batch.
            $this->require($receipt && $row->status==='applied');
            foreach ($previous['quantities'] as $i=>$q) {
                $this->require(is_int($q) && $q>=0 && $q<=$items[$i]['quantity']);
                $received[$i]+=$q;
                $this->require($received[$i]<=$items[$i]['quantity']);
            }
        }
        $this->require($current!==null || $rows->count()<100);
        foreach ($quantities as $i=>$q) $this->require($q+$received[$i]<=$items[$i]['quantity']);
        return [$input,$received,$current];
    }

    private function batchPlan(int $company,array $input,array $received): array
    {
        $receipt=$input['source']['kind']==='purchase_order';$lines=[];$remaining=[];
        foreach ($input['mapping'] as $i=>$m) {
            $item=$input['source']['items'][$i];$q=$input['quantities'][$i];
            $remaining[]=$item['quantity']-$received[$i]-$q;
            if ($q===0) continue;
            $place=$this->location($company,$m['warehouse'],$m['location']);
            $before=$this->qaPosition($company,$m['product'],$place);
            if (!$receipt) $this->require($q*10000<=$this->qaUnreserved($company,$m['product'],$before));
            $movement=$receipt?StockValuation::receipt($before['quantity'],$before['value'],$q*10000,$item['unitCents']*100):
                StockValuation::issue($before['quantity'],$before['value'],$q*10000);
            $lines[]=['lineNo'=>$i+1,'product'=>$m['product'],'before'=>$before,'after'=>$movement['after'],
                'movementValue'=>$receipt?$movement['receivedValue']:$movement['issuedValue']];
        }
        $policy=DocumentApprovalPolicy::forCompany($company);
        $type=$receipt?'receipt_note':'other_document';
        $plan=['companyId'=>$company,'input'=>$input,'lines'=>$lines,'previouslyReceived'=>$received,'remaining'=>$remaining,
            'policy'=>$policy,'documentType'=>$type,'requiresApproval'=>DocumentApprovalPolicy::requiresApproval($type,$policy['defaultMode'],$policy['overrides']),
            'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        return $plan+['snapshot'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))];
    }

    public function qaDocumentBatch(int $company,int $actor,string $kind,int $id,string $batch,array $mapping,array $quantities,
        string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(in_array($action,['preview','review','approve','apply'],true) &&
            (in_array($action,['preview','review'],true)?$expected===null:
                (is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        $permission=in_array($action,['review','approve'],true)?'inventory.approve':'inventory.write';
        return $this->transaction($company,$actor,$permission,function() use($company,$actor,$kind,$id,$batch,$mapping,$quantities,$action,$expected) {
            [$input,$received,$old]=$this->batchContext($company,$actor,$kind,$id,$batch,$mapping,$quantities);
            if ($old && $old->status==='applied') {
                $this->require($action==='apply' && (int)$old->applied_by===$actor);
                return $this->qaStored($old,$company,$input,$expected)+['status'=>'applied','qaLedgerChanged'=>false,'replayed'=>true];
            }
            $plan=$this->batchPlan($company,$input,$received);
            if ($old) $this->require($old->status==='approved' && $this->qaStored($old,$company,$input,$plan['snapshot'])===$plan);
            if (in_array($action,['preview','review'],true)) return $plan;
            $this->require(hash_equals($plan['snapshot'],$expected));
            $record=['company_id'=>$company,'reference'=>$input['reference'],'snapshot'=>$expected,
                'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()];
            if ($action==='approve') {
                $this->require($plan['requiresApproval']);
                if ($old) $this->require((int)$old->approved_by===$actor);
                else DB::table('qa_valuation_operations')->insert($record+['status'=>'approved','approved_by'=>$actor]);
                return $plan+['status'=>'approved'];
            }
            if ($plan['requiresApproval']) {
                $this->require($old!==null);
                $this->guard($company,(int)$old->approved_by,'inventory.approve');
                $this->require(app(SyntheticCommercialDocumentChain::class)->inventoryBatchSourceProof(
                    $company,(int)$old->approved_by,$kind,$id)===$input['source']);
            } else $this->require($old===null);
            foreach ($plan['lines'] as $line)
                $this->qaSavePosition($company,$line['product'],$line['before'],$line['after']);
            if ($old) $this->require(DB::table('qa_valuation_operations')->where('id',$old->id)->where('status','approved')
                ->update(['status'=>'applied','applied_by'=>$actor,'updated_at'=>now()])===1);
            else DB::table('qa_valuation_operations')->insert($record+['status'=>'applied','applied_by'=>$actor]);
            return $plan+['status'=>'applied','qaLedgerChanged'=>true,'replayed'=>false];
        });
    }

    /** Immutable, one-level synthetic BOM versions. Quantities use the existing 1e4 scale. */
    public function qaDefineBom(int $company,int $actor,int $output,int $version,array $components): array
    {
        $this->qaGuard();
        $this->require($version>=1 && $version<=100 && array_is_list($components) &&
            count($components)>=1 && count($components)<=40);
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$output,$version,$components) {
            $this->guard($company,$actor,'inventory.read');
            $this->productionPiece($company,$output);
            $canonical=[];$seen=[];
            foreach ($components as $m) {
                $this->require(is_array($m) && count($m)===2 && is_int($m['product']??null) &&
                    is_int($m['perUnit']??null) && $m['product']!==$output && $m['perUnit']>0 &&
                    $m['perUnit']<=100000000 && !isset($seen[$m['product']]));
                $this->productionPiece($company,$m['product']);
                $seen[$m['product']]=true;
                $canonical[]=['product'=>$m['product'],'perUnit'=>$m['perUnit']];
            }
            $reference='SYN-VAL-BOM-'.$output.'-'.$version;
            $input=['reference'=>$reference,'output'=>$output,'version'=>$version,'components'=>$canonical];
            $old=$this->qaOperation($company,$reference);
            if ($old) {
                $this->require($old->status==='bom_defined' && (int)$old->applied_by===$actor);
                return $this->qaStored($old,$company,$input,$old->snapshot)+['replayed'=>true];
            }
            $this->require($version===1 || $this->qaOperation($company,'SYN-VAL-BOM-'.$output.'-'.($version-1))?->status==='bom_defined');
            $this->require(!$this->qaOperation($company,'SYN-VAL-BOM-'.$output.'-'.($version+1)));
            $plan=['companyId'=>$company,'input'=>$input,'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
            $plan['snapshot']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,'snapshot'=>$plan['snapshot'],
                'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),'status'=>'bom_defined','applied_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return $plan+['replayed'=>false];
        });
    }

    private function productionPiece(int $company,int $product): void
    {
        $master=$this->product($company,$product);
        $this->require(DB::table('units_of_measure')->where('company_id',$company)->where('id',$master->unit_of_measure_id)
            ->where('code','SYN-KOS')->exists());
    }

    private function productionPlan(int $company,int $output,int $version,int $units,int $warehouse,int $location,array $mapping,
        int $laborCents,int $overheadCents,string $reference): array
    {
        $this->productionPiece($company,$output);
        $this->location($company,$warehouse,$location);
        $bom=$this->qaOperation($company,'SYN-VAL-BOM-'.$output.'-'.$version);
        $this->require($bom!==null && $bom->status==='bom_defined' &&
            !$this->qaOperation($company,'SYN-VAL-BOM-'.$output.'-'.($version+1)));
        $data=json_decode($bom->plan,true,32,JSON_THROW_ON_ERROR);
        $input=$data['input']??null;
        $this->require(is_array($input) && ($input['reference']??null)===$bom->reference &&
            ($input['output']??null)===$output && ($input['version']??null)===$version &&
            is_array($input['components']??null) && array_is_list($input['components']) &&
            count($input['components'])>=1 && count($input['components'])<=40);
        $this->qaStored($bom,$company,$input,$bom->snapshot);
        $components=$input['components'];
        $this->require(array_is_list($mapping) && count($mapping)===count($components));
        $canonical=[];$lines=[];$total=0;$ready=true;$seen=[];
        foreach ($components as $i=>$c) {
            $m=$mapping[$i];
            $this->require(is_int($c['product']??null) && $c['product']!==$output && !isset($seen[$c['product']]) &&
                is_int($c['perUnit']??null) && $c['perUnit']>0 && $c['perUnit']<=100000000 &&
                is_array($m) && count($m)===2 && is_int($m['warehouse']??null) && is_int($m['location']??null));
            $seen[$c['product']]=true;
            $this->productionPiece($company,$c['product']);
            $place=$this->location($company,$m['warehouse'],$m['location']);
            $pos=$this->qaPosition($company,$c['product'],$place);
            $required=$c['perUnit']*$units;
            $this->require($required>0 && $required<=StockValuation::MAX_QUANTITY);
            $available=$this->qaUnreserved($company,$c['product'],$pos);
            $shortage=max(0,$required-$available);
            $value=$shortage===0?StockValuation::issue($pos['quantity'],$pos['value'],$required)['issuedValue']:null;
            if ($value===null) $ready=false;
            else $total+=$value;
            $canonical[]=['warehouse'=>$m['warehouse'],'location'=>$m['location']];
            $lines[]=['lineNo'=>$i+1,'product'=>$c['product'],'required'=>$required,'available'=>$available,
                'shortage'=>$shortage,'position'=>$pos,'materialValue'=>$value];
        }
        // 40 lines of <=1e17 value plus bounded labour/overhead stay within signed int64.
        $extra=($laborCents+$overheadCents)*1000000;
        $policy=DocumentApprovalPolicy::forCompany($company);
        $plan=['companyId'=>$company,'input'=>['reference'=>$reference,'output'=>$output,'version'=>$version,
            'units'=>$units,'warehouse'=>$warehouse,'location'=>$location,'mapping'=>$canonical,
            'laborCents'=>$laborCents,'overheadCents'=>$overheadCents,'bomSnapshot'=>$bom->snapshot],
            'lines'=>$lines,'ready'=>$ready,'materialValue'=>$ready?$total:null,'laborAndOverheadValue'=>$extra,
            'plannedTotalValue'=>$ready?$total+$extra:null,'valueScale'=>100000000,'quantityScale'=>10000,
            'policy'=>$policy,'requiresApproval'=>DocumentApprovalPolicy::requiresApproval('production_order',$policy['defaultMode'],$policy['overrides']),
            'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        return $plan+['snapshot'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))];
    }

    /**
     * Consolidate independent planned demands against one stock pool.
     * Single-level BOM only; no purchase order, capacity reservation or posting.
     * Existing work orders are deliberately excluded to avoid counting reservations twice.
     */
    public function qaMaterialRequirements(int $company,int $actor,array $demands): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && array_is_list($demands) &&
            count($demands)>=1 && count($demands)<=50);
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$demands) {
            $this->guard($company,$actor,'inventory.read');
            $seen=[];
            foreach ($demands as $d) {
                $this->require(is_array($d) && array_keys($d)===['reference','dueDate','output','version','units','warehouse','location','mapping'] &&
                    is_string($d['reference']) && preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$d['reference'])===1 &&
                    !isset($seen[$d['reference']]) && !$this->qaOperation($company,$d['reference']) &&
                    is_string($d['dueDate']) && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$d['dueDate'])===1 &&
                    checkdate((int)substr($d['dueDate'],5,2),(int)substr($d['dueDate'],8,2),(int)substr($d['dueDate'],0,4)));
                foreach (['output','version','units','warehouse','location'] as $k)
                    $this->require(is_int($d[$k]) && $d[$k]>0);
                $this->require($d['version']<=100 && $d['units']<=10000 && is_array($d['mapping']));
                $seen[$d['reference']]=true;
            }
            usort($demands,fn($a,$b)=>strcmp($a['dueDate'],$b['dueDate'])?:strcmp($a['reference'],$b['reference']));
            $pool=[];$allocations=[];$summary=[];
            foreach ($demands as $d) {
                $plan=$this->productionPlan($company,$d['output'],$d['version'],$d['units'],$d['warehouse'],$d['location'],
                    $d['mapping'],0,0,$d['reference']);
                foreach ($plan['lines'] as $l) {
                    $pos=$l['position'];$key=$l['product'].':'.$pos['warehouseId'].':'.$pos['locationId'];
                    if (!isset($pool[$key])) {
                        $pool[$key]=$l['available'];
                        $summary[$key]=['productId'=>$l['product'],'warehouseId'=>$pos['warehouseId'],
                            'locationId'=>$pos['locationId'],'openingAvailableUnits'=>$l['available'],
                            'requiredUnits'=>0,'allocatedUnits'=>0,'shortageUnits'=>0,'firstShortageDate'=>null,
                            'positionVersion'=>$pos['version']];
                    }
                    $take=min($pool[$key],$l['required']);$pool[$key]-=$take;$short=$l['required']-$take;
                    $summary[$key]['requiredUnits']+=$l['required'];$summary[$key]['allocatedUnits']+=$take;
                    $summary[$key]['shortageUnits']+=$short;
                    if ($short>0 && $summary[$key]['firstShortageDate']===null)
                        $summary[$key]['firstShortageDate']=$d['dueDate'];
                    $allocations[]=['reference'=>$d['reference'],'dueDate'=>$d['dueDate'],'productId'=>$l['product'],
                        'warehouseId'=>$pos['warehouseId'],'locationId'=>$pos['locationId'],
                        'requiredUnits'=>$l['required'],'allocatedUnits'=>$take,'shortageUnits'=>$short,
                        'bomSnapshot'=>$plan['input']['bomSnapshot'],'planSnapshot'=>$plan['snapshot']];
                }
            }
            ksort($summary,SORT_STRING);
            $rows=array_values($summary);
            // Suggest only a uniquely preferred tenant supplier; no order is created.
            foreach ($rows as &$r) {
                $r['remainingUnits']=$r['openingAvailableUnits']-$r['allocatedUnits'];
                $r['supplier']=null;
                if ($r['shortageUnits']===0) continue;
                $suppliers=DB::table('product_suppliers as ps')->join('partners as p','p.id','=','ps.partner_id')
                    ->where('ps.product_id',$r['productId'])->where('p.company_id',$company)
                    ->where('ps.preferred',true)->orderBy('ps.partner_id')->limit(2)
                    ->get(['ps.partner_id','ps.lead_time_days']);
                if ($suppliers->count()===1) {
                    $supplier=$suppliers->first();$days=$supplier->lead_time_days;
                    if ($days!==null && (int)$days>=0 && (int)$days<=365) {
                        $r['supplier']=['partnerId'=>(int)$supplier->partner_id,'leadTimeDays'=>(int)$days,
                            'suggestedOrderDate'=>(new \DateTimeImmutable($r['firstShortageDate']))->modify('-'.(int)$days.' days')->format('Y-m-d')];
                    }
                }
            }
            unset($r);
            $body=['companyId'=>$company,'quantityScale'=>10000,'demands'=>$demands,'allocations'=>$allocations,'materials'=>$rows,
                'syntheticOnly'=>true,'singleLevelBomOnly'=>true,'purchaseOrderCreated'=>false,'stockChanged'=>false,'postingAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /** One exact shortage/location, one uniquely preferred supplier, bounded whole-unit net price. */
    public function qaMrpPurchaseProposal(int $company,int $actor,array $demands,int $product,int $warehouse,int $location,
        string $reference,string $date,int $taxPermille): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() &&
            preg_match('/^97[0-9]{10}$/D',$reference)===1 && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date)===1 &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)) &&
            in_array($taxPermille,[0,95,220],true));
        return $this->transaction($company,$actor,'procurement.write',function() use($company,$actor,$demands,$product,$warehouse,$location,$reference,$date,$taxPermille) {
            $this->guard($company,$actor,'procurement.read');
            $mrp=$this->qaMaterialRequirements($company,$actor,$demands);
            $matches=array_values(array_filter($mrp['materials'],fn($r)=>$r['productId']===$product &&
                $r['warehouseId']===$warehouse && $r['locationId']===$location));
            $this->require(count($matches)===1);$r=$matches[0];
            $this->require($r['shortageUnits']>0 && $r['shortageUnits']%10000===0 &&
                $r['shortageUnits']<=100000000 && $r['supplier']!==null && $date<=$r['supplier']['suggestedOrderDate']);
            $partner=$r['supplier']['partnerId'];
            $sup=DB::table('product_suppliers as ps')->join('partners as p','p.id','=','ps.partner_id')
                ->where('ps.product_id',$product)->where('ps.partner_id',$partner)->where('ps.preferred',true)
                ->where('p.company_id',$company)->where('p.status','active')->where('p.currency','EUR')
                ->where('p.name','Synthetic issued invoice partner')->whereNull('p.tax_number')->whereNull('p.vat_id')
                ->whereNull('p.registration_number')->first(['ps.purchase_price']);
            $this->require($sup!==null && $sup->purchase_price!==null);
            $cost=(float)$sup->purchase_price*100;
            $this->require(is_finite($cost) && $cost>=1 && $cost<=100000000 && abs($cost-round($cost))<0.00001);
            $refs=[];
            foreach ($mrp['allocations'] as $a) if ($a['productId']===$product && $a['warehouseId']===$warehouse &&
                $a['locationId']===$location) $refs[]=$a['reference'];
            $body=['companyId'=>$company,'actorId'=>$actor,'reference'=>$reference,'mrpSnapshot'=>$mrp['snapshot'],
                'productId'=>$product,'warehouseId'=>$warehouse,'locationId'=>$location,'partnerId'=>$partner,
                'orderDate'=>$date,'deliveryDate'=>$r['firstShortageDate'],'demandReferences'=>$refs,
                'item'=>['quantity'=>intdiv($r['shortageUnits'],10000),'unitCents'=>(int)round($cost),'taxPermille'=>$taxPermille],
                'syntheticOnly'=>true,'purchaseOrderCreated'=>false,'sent'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /** Planning only: no reservations, stock consumption, output receipt or accounting. */
    public function qaProductionOrder(int $company,int $actor,int $output,int $version,int $units,int $warehouse,int $location,
        array $mapping,int $laborCents,int $overheadCents,string $reference,string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require($version>=1 && $version<=100 && $units>=1 && $units<=10000 &&
            $laborCents>=0 && $laborCents<=1000000000 && $overheadCents>=0 && $overheadCents<=1000000000 &&
            (bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference) &&
            in_array($action,['preview','review','approve','plan'],true) &&
            (in_array($action,['preview','review'],true)?$expected===null:is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected)));
        $permission=in_array($action,['review','approve'],true)?'projects.approve':'projects.write';
        return $this->transaction($company,$actor,$permission,function() use($company,$actor,$output,$version,$units,$warehouse,$location,$mapping,$laborCents,$overheadCents,$reference,$action,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $plan=$this->productionPlan($company,$output,$version,$units,$warehouse,$location,$mapping,$laborCents,$overheadCents,$reference);
            $old=$this->qaOperation($company,$reference);
            if ($old && $old->status==='production_planned') {
                $this->require($action==='plan' && (int)$old->applied_by===$actor);
                return $this->qaStored($old,$company,$plan['input'],$expected)+['status'=>'production_planned','replayed'=>true];
            }
            if ($old) $this->require($old->status==='approved' && $this->qaStored($old,$company,$plan['input'],$plan['snapshot'])===$plan);
            if (in_array($action,['preview','review'],true)) return $plan;
            $this->require($plan['ready'] && hash_equals($plan['snapshot'],$expected));
            $record=['company_id'=>$company,'reference'=>$reference,'snapshot'=>$expected,'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),
                'created_at'=>now(),'updated_at'=>now()];
            if ($action==='approve') {
                $this->require($plan['requiresApproval']);
                if ($old) $this->require((int)$old->approved_by===$actor);
                else DB::table('qa_valuation_operations')->insert($record+['status'=>'approved','approved_by'=>$actor]);
                return $plan+['status'=>'approved'];
            }
            if ($plan['requiresApproval']) {
                $this->require($old!==null);
                $this->guard($company,(int)$old->approved_by,'projects.approve');
                $this->guard($company,(int)$old->approved_by,'inventory.read');
            } else $this->require($old===null);
            if ($old) $this->require(DB::table('qa_valuation_operations')->where('id',$old->id)->where('status','approved')
                ->update(['status'=>'production_planned','applied_by'=>$actor,'updated_at'=>now()])===1);
            else DB::table('qa_valuation_operations')->insert($record+['status'=>'production_planned','applied_by'=>$actor]);
            return $plan+['status'=>'production_planned','replayed'=>false];
        });
    }

    /** Validate historical plan integrity, independent of current stock or BOM version. */
    private function productionStored(int $company,object $row): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $input=$p['input']??null;
        $this->require(is_array($input) && ($input['reference']??null)===$row->reference &&
            ($p['ready']??null)===true && ($p['syntheticOnly']??null)===true &&
            ($p['stockChanged']??null)===false && ($p['posted']??null)===false &&
            is_array($p['lines']??null) && array_is_list($p['lines']) && count($p['lines'])>=1 && count($p['lines'])<=40 &&
            is_int($input['output']??null) && is_int($input['units']??null) && $input['units']>=1 && $input['units']<=10000 &&
            is_int($input['warehouse']??null) && is_int($input['location']??null));
        $this->qaStored($row,$company,$input,$row->snapshot);
        $seen=[];
        foreach ($p['lines'] as $l) {
            $this->require(is_int($l['product']??null) && $l['product']!==$input['output'] && !isset($seen[$l['product']]) &&
                is_int($l['required']??null) && $l['required']>0 && $l['required']<=StockValuation::MAX_QUANTITY &&
                is_int($l['position']['warehouseId']??null) && is_int($l['position']['locationId']??null));
            $seen[$l['product']]=true;
        }
        return $p;
    }

    private function productionCurrentAuthorization(int $company,object $row,array $plan): void
    {
        $this->require(DocumentApprovalPolicy::forCompany($company)===$plan['policy']);
        if ($plan['requiresApproval']) {
            $this->require($row->approved_by!==null);
            $this->guard($company,(int)$row->approved_by,'projects.approve');
            $this->guard($company,(int)$row->approved_by,'inventory.read');
        }
        $i=$plan['input'];
        $bom=$this->qaOperation($company,'SYN-VAL-BOM-'.$i['output'].'-'.$i['version']);
        $this->require($bom!==null && $bom->status==='bom_defined' && $bom->snapshot===$i['bomSnapshot'] &&
            !$this->qaOperation($company,'SYN-VAL-BOM-'.$i['output'].'-'.($i['version']+1)));
        $data=json_decode($bom->plan,true,32,JSON_THROW_ON_ERROR);
        $this->qaStored($bom,$company,$data['input'],$bom->snapshot);
    }

    /** Reserve the approved production plan, or release it completely before execution. */
    public function qaProductionReservation(int $company,int $actor,string $reference,string $expected,string $action): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference) &&
            (bool)preg_match('/^[a-f0-9]{64}$/D',$expected) && in_array($action,['reserve','release'],true));
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$reference,$expected,$action) {
            $this->guard($company,$actor,'inventory.write');$this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && $row->snapshot===$expected &&
                $row->status===($action==='reserve'?'production_planned':'production_reserved'));
            $plan=$this->productionStored($company,$row);
            if ($action==='release') $this->require($this->qualityPolicy($company,$row)===null &&
                !$this->productionStageHistory($company,$row,$plan)['hasRecords']);
            if ($action==='reserve') {
                $this->productionCurrentAuthorization($company,$row,$plan);
                $i=$plan['input'];
                $fresh=$this->productionPlan($company,$i['output'],$i['version'],$i['units'],$i['warehouse'],$i['location'],
                    $i['mapping'],$i['laborCents'],$i['overheadCents'],$reference);
                $this->require($fresh===$plan && DB::table('qa_valuation_operations')->where('company_id',$company)
                    ->where('reference','like','SYN-VAL-WO-%')->where('status','production_reserved')->count()<100);
            }
            foreach ($plan['lines'] as $line) {
                $this->productionPiece($company,$line['product']);
                $pos=$this->qaPosition($company,$line['product'],$this->location($company,$line['position']['warehouseId'],$line['position']['locationId']));
                $free=$this->qaUnreserved($company,$line['product'],$pos);
                if ($action==='reserve') $this->require($line['required']<=$free);
                $this->qaSavePosition($company,$line['product'],$pos,$pos);
            }
            $status=$action==='reserve'?'production_reserved':'production_released';
            $this->require(DB::table('qa_valuation_operations')->where('id',$row->id)->where('status',$row->status)
                ->update(['status'=>$status,'updated_at'=>now()])===1);
            $this->qaAudit($company,$actor,$reference,'synthetic_inventory.'.$status,$expected);
            return ['companyId'=>$company,'reference'=>$reference,'status'=>$status,'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        });
    }

    private function productionCompletionPlan(int $company,object $row,array $plan,int $good,int $scrap,int $laborCents,int $overheadCents): array
    {
        $this->productionCurrentAuthorization($company,$row,$plan);
        $i=$plan['input'];
        $this->require($good+$scrap===$i['units'] && $good>0);
        $lines=[];$material=0;
        foreach ($plan['lines'] as $l) {
            $this->productionPiece($company,$l['product']);
            $before=$this->qaPosition($company,$l['product'],$this->location($company,$l['position']['warehouseId'],$l['position']['locationId']));
            $reserved=$this->qaReserved($company,$l['product'],$before);
            $this->require($reserved>=$l['required'] && $reserved<=$before['quantity']);
            $issued=StockValuation::issue($before['quantity'],$before['value'],$l['required']);
            $this->require($issued['after']['quantity']>=$reserved-$l['required']);
            $material+=$issued['issuedValue'];
            $lines[]=['product'=>$l['product'],'before'=>$before,'after'=>$issued['after'],'consumed'=>$l['required'],'value'=>$issued['issuedValue']];
        }
        $this->productionPiece($company,$i['output']);
        $output=$this->qaPosition($company,$i['output'],$this->location($company,$i['warehouse'],$i['location']));
        $this->qaUnreserved($company,$i['output'],$output);
        $actual=$material+($laborCents+$overheadCents)*1000000;
        // Conservative pilot: all batch cost is absorbed by good output, including scrap.
        // No rounded unit-cost reconstruction; preserve exact extended value.
        $after=StockValuation::state($output['quantity']+$good*10000,$output['value']+$actual);
        $body=['companyId'=>$company,'input'=>['reference'=>$row->reference,'planSnapshot'=>$row->snapshot,
            'good'=>$good,'scrap'=>$scrap,'laborCents'=>$laborCents,'overheadCents'=>$overheadCents],
            'lines'=>$lines,'outputProduct'=>$i['output'],'outputBefore'=>$output,'outputAfter'=>$after,
            'materialValue'=>$material,'actualValue'=>$actual,'plannedValue'=>$plan['plannedTotalValue'],
            'variance'=>$actual-$plan['plannedTotalValue'],'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }

    /** Complete a whole reserved batch atomically; preserve separate exact completion evidence. */
    public function qaProductionComplete(int $company,int $actor,string $reference,int $good,int $scrap,int $laborCents,int $overheadCents,
        string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference) &&
            $good>=1 && $good<=10000 && $scrap>=0 && $scrap<=10000 &&
            $laborCents>=0 && $laborCents<=1000000000 && $overheadCents>=0 && $overheadCents<=1000000000 &&
            in_array($action,['preview','review','approve','apply'],true) &&
            (in_array($action,['preview','review'],true)?$expected===null:is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected)));
        return $this->transaction($company,$actor,in_array($action,['review','approve'],true)?'projects.approve':'projects.write',function() use($company,$actor,$reference,$good,$scrap,$laborCents,$overheadCents,$action,$expected) {
            if (!in_array($action,['review','approve'],true)) $this->guard($company,$actor,'inventory.write');
            $this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && in_array($row->status,['production_reserved','production_completed'],true));
            $plan=$this->productionStored($company,$row);
            $this->require($this->qualityPolicy($company,$row)===null &&
                !$this->productionStageHistory($company,$row,$plan)['hasRecords']);
            $completionRef='SYN-VAL-PC-'.substr($reference,strlen('SYN-VAL-WO-'));
            $old=$this->qaOperation($company,$completionRef);
            if ($row->status==='production_completed') {
                $this->require($action==='apply' && $old!==null && $old->status==='applied' && (int)$old->applied_by===$actor);
                $input=['reference'=>$reference,'planSnapshot'=>$row->snapshot,'good'=>$good,'scrap'=>$scrap,
                    'laborCents'=>$laborCents,'overheadCents'=>$overheadCents];
                return $this->qaStored($old,$company,$input,$expected)+['status'=>'production_completed','qaLedgerChanged'=>false,'replayed'=>true];
            }
            $p=$this->productionCompletionPlan($company,$row,$plan,$good,$scrap,$laborCents,$overheadCents);
            if ($old) $this->require($old->status==='approved' && $this->qaStored($old,$company,$p['input'],$p['snapshot'])===$p);
            if (in_array($action,['preview','review'],true)) return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            if ($action==='approve') {
                $this->require($plan['requiresApproval']);
                if ($old) $this->require((int)$old->approved_by===$actor);
                else DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$completionRef,'snapshot'=>$expected,
                    'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'status'=>'approved','approved_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                return $p+['status'=>'approved'];
            }
            if ($plan['requiresApproval']) {
                $this->require($old!==null);
                $this->guard($company,(int)$old->approved_by,'projects.approve');
                $this->guard($company,(int)$old->approved_by,'inventory.read');
            } else $this->require($old===null);
            foreach ($p['lines'] as $line) $this->qaSavePosition($company,$line['product'],$line['before'],$line['after']);
            $this->qaSavePosition($company,$p['outputProduct'],$p['outputBefore'],$p['outputAfter']);
            $this->require(DB::table('qa_valuation_operations')->where('id',$row->id)->where('status','production_reserved')
                ->update(['status'=>'production_completed','updated_at'=>now()])===1);
            if ($old) $this->require(DB::table('qa_valuation_operations')->where('id',$old->id)->where('status','approved')
                ->update(['status'=>'applied','applied_by'=>$actor,'updated_at'=>now()])===1);
            else DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$completionRef,'snapshot'=>$expected,
                'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'status'=>'applied','applied_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->qaAudit($company,$actor,$reference,'synthetic_inventory.production_completed',$expected);
            return $p+['status'=>'production_completed','qaLedgerChanged'=>true,'replayed'=>false];
        });
    }

    /** Bounded chronological evidence; only applied stages reduce reservations. */
    private function productionStageHistory(int $company,object $row,array $plan): array
    {
        $prefix='SYN-VAL-PS-'.substr($row->reference,strlen('SYN-VAL-WO-')).'-';
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')
            ->orderBy('id')->limit(201)->lockForUpdate()->get();
        $this->require($rows->count()<=200);
        $consumed=array_fill(0,count($plan['lines']),0);$good=0;$scrap=0;$value=0;$material=0;$next=1;$attempt=1;$pending=null;$applied=[];
        foreach ($rows as $record) {
            $p=json_decode($record->plan,true,32,JSON_THROW_ON_ERROR);$i=$p['input']??null;
            $this->require(is_array($i) && $attempt<=5 && $record->reference===$prefix.$next.($attempt===1?'':'-'.$attempt) &&
                ($attempt===1?!array_key_exists('attempt',$i):($i['attempt']??null)===$attempt) &&
                ($i['reference']??null)===$row->reference && ($i['planSnapshot']??null)===$row->snapshot &&
                ($i['stage']??null)===$next && is_array($i['consumption']??null) &&
                array_is_list($i['consumption']) && count($i['consumption'])===count($consumed) &&
                $pending===null && in_array($record->status,['approved','applied','cancelled'],true));
            $this->qaStored($record,$company,$i,$record->snapshot);
            $this->require(is_int($i['good']??null) && is_int($i['scrap']??null) && $i['good']>=0 && $i['scrap']>=0 &&
                $i['good']+$i['scrap']>0 && $good+$scrap+$i['good']+$i['scrap']<=$plan['input']['units'] &&
                is_int($p['stageValue']??null) && $p['stageValue']>=0 && is_int($p['materialValue']??null) && $p['materialValue']>=0 &&
                $p['materialValue']<=$p['stageValue']);
            $excess=false;
            foreach ($i['consumption'] as $j=>$q) {
                $this->require(is_int($q) && $q>=0 && $q<=StockValuation::MAX_QUANTITY-$consumed[$j]);
                if ($q>max(0,$plan['lines'][$j]['required']-$consumed[$j])) $excess=true;
            }
            $this->require($excess?($i['allowExcess']??null)===true:!array_key_exists('allowExcess',$i));
            if ($excess) $this->require($record->approved_by!==null &&
                ($record->status!=='applied' || (int)$record->approved_by!==(int)$record->applied_by));
            if ($record->status==='cancelled') {
                $this->require($record->applied_by===null && $record->approved_by!==null);
                $attempt++;
                continue;
            }
            if ($record->status==='approved') {
                $this->require($record->applied_by===null && $record->approved_by!==null);
                $pending=$record;
                continue;
            }
            $this->require($record->applied_by!==null);
            foreach ($i['consumption'] as $j=>$q) $consumed[$j]+=$q;
            $good+=$i['good'];$scrap+=$i['scrap'];$value+=$p['stageValue'];$material+=$p['materialValue'];
            $applied[$next]=$record;
            $next++;$attempt=1;
        }
        return ['consumed'=>$consumed,'good'=>$good,'scrap'=>$scrap,'value'=>$value,'material'=>$material,
            'next'=>$next,'attempt'=>$attempt,'applied'=>$applied,'pending'=>$pending,'hasRecords'=>$rows->isNotEmpty()];
    }

    /** Staged QA processing: consume material now, carry WIP until the entire order is finished. */
    private function productionStagePlan(int $company,object $row,array $plan,array $history,array $input): array
    {
        $this->productionCurrentAuthorization($company,$row,$plan);
        $i=$plan['input'];
        $this->require($input['stage']===$history['next'] && $input['stage']<=40 &&
            count($input['consumption'])===count($plan['lines']));
        $good=$history['good']+$input['good'];$scrap=$history['scrap']+$input['scrap'];
        $this->require($good+$scrap<=$i['units']);
        $final=$good+$scrap===$i['units'];
        $defer=($input['deferOutput']??false)===true;
        $this->require(($final || $input['stage']<40) && (!$final || $good>0) && (!$defer || $final));
        $lines=[];$material=0;$variance=[];$excess=[];
        foreach ($plan['lines'] as $j=>$l) {
            $q=$input['consumption'][$j];
            $left=max(0,$l['required']-$history['consumed'][$j]);
            $this->require($q<=StockValuation::MAX_QUANTITY-$history['consumed'][$j]);
            $extra=max(0,$q-$left);
            $excess[]=$extra;
            $this->productionPiece($company,$l['product']);
            $before=$this->qaPosition($company,$l['product'],$this->location($company,$l['position']['warehouseId'],$l['position']['locationId']));
            $reserved=$this->qaReserved($company,$l['product'],$before);
            $this->require($reserved>=$left && $reserved<=$before['quantity'] &&
                $extra<=$before['quantity']-$reserved);
            $issued=$q===0?['after'=>StockValuation::state($before['quantity'],$before['value']),'issuedValue'=>0]:
                StockValuation::issue($before['quantity'],$before['value'],$q);
            $this->require($issued['after']['quantity']>=$reserved-min($q,$left));
            $material+=$issued['issuedValue'];
            $variance[]=$history['consumed'][$j]+$q-$l['required'];
            $lines[]=['product'=>$l['product'],'before'=>$before,'after'=>$issued['after'],'consumed'=>$q,'value'=>$issued['issuedValue']];
        }
        $hasExcess=max($excess)>0;
        $this->require($hasExcess?($input['allowExcess']??null)===true:!array_key_exists('allowExcess',$input));
        $stageValue=$material+($input['laborCents']+$input['overheadCents'])*1000000;
        $total=$history['value']+$stageValue;
        $output=null;$after=null;
        if ($final) {
            $this->productionPiece($company,$i['output']);
            $output=$this->qaPosition($company,$i['output'],$this->location($company,$i['warehouse'],$i['location']));
            $this->qaUnreserved($company,$i['output'],$output);
            $after=StockValuation::state($output['quantity']+$good*10000,$output['value']+$total);
            if ($defer) $after=null;
        }
        $body=['companyId'=>$company,'input'=>$input,'lines'=>$lines,'materialValue'=>$material,'stageValue'=>$stageValue,
            'cumulativeMaterialValue'=>$history['material']+$material,'cumulativeValue'=>$total,
            'goodTotal'=>$good,'scrapTotal'=>$scrap,'remainingUnits'=>$i['units']-$good-$scrap,
            'materialQuantityVariance'=>$variance,'wipBefore'=>$history['value'],'wipAfter'=>$final && !$defer?0:$total,
            'final'=>$final,'outputProduct'=>$i['output'],'outputBefore'=>$output,'outputAfter'=>$after,
            'plannedValue'=>$plan['plannedTotalValue'],'costVariance'=>$final?$total-$plan['plannedTotalValue']:null,
            'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
        if ($hasExcess) $body+=['excessQuantity'=>$excess,'requiresIndependentExcessApproval'=>true];
        if ($defer) $body+=['deferredOutput'=>true,'pendingOutputValue'=>$total];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }

    public function qaProductionStage(int $company,int $actor,string $reference,int $stage,int $good,int $scrap,array $consumption,
        int $laborCents,int $overheadCents,string $action,?string $expected=null,bool $allowExcess=false,bool $deferOutput=false): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference) && $stage>=1 && $stage<=40 &&
            $good>=0 && $good<=10000 && $scrap>=0 && $scrap<=10000 && $good+$scrap>0 &&
            array_is_list($consumption) && count($consumption)>=1 && count($consumption)<=40 &&
            $laborCents>=0 && $laborCents<=1000000000 && $overheadCents>=0 && $overheadCents<=1000000000 &&
            in_array($action,['preview','review','approve','apply'],true) &&
            (in_array($action,['preview','review'],true)?$expected===null:is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected)));
        foreach ($consumption as $q) $this->require(is_int($q) && $q>=0 && $q<=StockValuation::MAX_QUANTITY);
        $review=in_array($action,['review','approve'],true);
        return $this->transaction($company,$actor,$review?'projects.approve':'projects.write',function() use($company,$actor,$reference,$stage,$good,$scrap,$consumption,$laborCents,$overheadCents,$action,$expected,$review,$allowExcess,$deferOutput) {
            $this->guard($company,$actor,'inventory.read');
            if (!$review) $this->guard($company,$actor,'inventory.write');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && in_array($row->status,['production_reserved','production_receiving','production_completed'],true));
            $plan=$this->productionStored($company,$row);
            $suffix=substr($reference,strlen('SYN-VAL-WO-'));
            $this->require(!$this->qaOperation($company,'SYN-VAL-PC-'.$suffix));
            $input=['reference'=>$reference,'planSnapshot'=>$row->snapshot,'stage'=>$stage,'good'=>$good,'scrap'=>$scrap,
                'consumption'=>$consumption,'laborCents'=>$laborCents,'overheadCents'=>$overheadCents];
            if ($allowExcess) $input['allowExcess']=true;
            if ($deferOutput) $input['deferOutput']=true;
            $history=$this->productionStageHistory($company,$row,$plan);
            $old=$history['applied'][$stage]??null;
            if ($old) {
                $this->require($action==='apply' && (int)$old->applied_by===$actor);
                $stored=json_decode($old->plan,true,32,JSON_THROW_ON_ERROR);
                if (isset($stored['input']['attempt'])) $input['attempt']=$stored['input']['attempt'];
                return $this->qaStored($old,$company,$input,$expected)+['status'=>'stage_applied','qaLedgerChanged'=>false,'replayed'=>true];
            }
            $this->require($row->status==='production_reserved' && $stage===$history['next'] && $history['attempt']<=5);
            $attempt=$history['attempt'];
            $ref='SYN-VAL-PS-'.$suffix.'-'.$stage.($attempt===1?'':'-'.$attempt);
            if ($attempt>1) $input['attempt']=$attempt;
            $old=$history['pending'];
            $p=$this->productionStagePlan($company,$row,$plan,$history,$input);
            if ($p['final'] && $this->qualityPolicy($company,$row)!==null) $this->require($deferOutput);
            if ($old) $this->require($old->status==='approved' && $this->qaStored($old,$company,$input,$p['snapshot'])===$p);
            if (in_array($action,['preview','review'],true)) return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            $record=['company_id'=>$company,'reference'=>$ref,'snapshot'=>$expected,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),
                'created_at'=>now(),'updated_at'=>now()];
            $requiresApproval=$plan['requiresApproval'] || $allowExcess;
            if ($action==='approve') {
                $this->require($requiresApproval);
                if ($old) $this->require((int)$old->approved_by===$actor);
                else DB::table('qa_valuation_operations')->insert($record+['status'=>'approved','approved_by'=>$actor]);
                return $p+['status'=>'approved'];
            }
            if ($requiresApproval) {
                $this->require($old!==null && (!$allowExcess || (int)$old->approved_by!==$actor));
                $this->guard($company,(int)$old->approved_by,'projects.approve');
                $this->guard($company,(int)$old->approved_by,'inventory.read');
            } else $this->require($old===null);
            foreach ($p['lines'] as $l) $this->qaSavePosition($company,$l['product'],$l['before'],$l['after']);
            if ($p['final']) {
                if (!$deferOutput) $this->qaSavePosition($company,$p['outputProduct'],$p['outputBefore'],$p['outputAfter']);
                $this->require(DB::table('qa_valuation_operations')->where('id',$row->id)->where('status','production_reserved')
                    ->update(['status'=>$deferOutput?'production_receiving':'production_completed','updated_at'=>now()])===1);
            }
            if ($old) $this->require(DB::table('qa_valuation_operations')->where('id',$old->id)->where('status','approved')
                ->update(['status'=>'applied','applied_by'=>$actor,'updated_at'=>now()])===1);
            else DB::table('qa_valuation_operations')->insert($record+['status'=>'applied','applied_by'=>$actor]);
            $this->qaAudit($company,$actor,$ref,'synthetic_inventory.production_stage_applied',$expected);
            return $p+['status'=>'stage_applied','qaLedgerChanged'=>true,'replayed'=>false];
        });
    }

    /** Revoke an unapplied stage approval, preserving the original immutable plan. */
    public function qaCancelProductionStageApproval(int $company,int $actor,string $reference,int $stage,string $expected): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference) &&
            $stage>=1 && $stage<=40 && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected));
        return $this->transaction($company,$actor,'projects.approve',function() use($company,$actor,$reference,$stage,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && $row->status==='production_reserved');
            $plan=$this->productionStored($company,$row);
            $h=$this->productionStageHistory($company,$row,$plan);
            $pending=$h['pending'];
            $this->require($h['next']===$stage && $pending!==null && hash_equals($pending->snapshot,$expected));
            $this->require(DB::table('qa_valuation_operations')->where('id',$pending->id)->where('status','approved')
                ->update(['status'=>'cancelled','updated_at'=>now()])===1);
            $this->qaAudit($company,$actor,$pending->reference,'synthetic_inventory.production_stage_approval_cancelled',$expected);
            return ['companyId'=>$company,'reference'=>$reference,'stage'=>$stage,'status'=>'cancelled',
                'nextAttempt'=>$h['attempt']+1,'retryAvailable'=>$h['attempt']<5,'syntheticOnly'=>true,'posted'=>false];
        });
    }

    /** Deferred output must come from the final immutable applied stage. */
    private function deferredOutput(int $company,object $row,array $plan,array $h): ?array
    {
        $last=$h['applied'][$h['next']-1]??null;
        if (!$last) return null;
        $p=json_decode($last->plan,true,32,JSON_THROW_ON_ERROR);
        $i=$p['input']??null;
        if (($i['deferOutput']??false)!==true) return null;
        $this->qaStored($last,$company,$i,$last->snapshot);
        $this->require($p['final']===true && $p['deferredOutput']===true &&
            $h['good']>0 && $h['good']+$h['scrap']===$plan['input']['units'] &&
            $p['pendingOutputValue']===$h['value'] && $p['outputAfter']===null && $h['pending']===null);
        return ['snapshot'=>$last->snapshot,'good'=>$h['good'],'scrap'=>$h['scrap'],'value'=>$h['value']];
    }

    private function outputReceiptHistory(int $company,object $row,array $source): array
    {
        $prefix='SYN-VAL-PR-'.substr($row->reference,strlen('SYN-VAL-WO-')).'-';
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')
            ->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($rows->count()<=100);
        $received=0;$value=0;$next=1;$records=[];
        foreach ($rows as $record) {
            $p=json_decode($record->plan,true,32,JSON_THROW_ON_ERROR);$i=$p['input']??null;
            $this->require(is_array($i) && $record->reference===$prefix.$next && $record->status==='applied' &&
                $record->applied_by!==null && ($i['reference']??null)===$row->reference &&
                ($i['sourceSnapshot']??null)===$source['snapshot'] && ($i['batch']??null)===$next &&
                is_int($i['units']??null) && $i['units']>0 && $i['units']<=$source['good']-$received);
            $this->qaStored($record,$company,$i,$record->snapshot);
            $this->require(($i['qualitySnapshot']??null)===$this->qualityReleaseSnapshot($company,$row,$source));
            $allocation=\App\Domain\Production\ProductionCostAllocation::project($source['value'],$source['good'],
                $source['scrap'],0,$received,$i['units']);
            $this->require(($p['allocation']??null)===$allocation);
            $received+=$i['units'];$value+=$allocation['receiptValue'];$records[$next]=$record;$next++;
        }
        $this->require(($row->status==='production_completed')===($received===$source['good']));
        return ['received'=>$received,'value'=>$value,'next'=>$next,'records'=>$records];
    }

    /** Fixed-value partial receipt of completed deferred synthetic output. */
    /** Opt-in, immutable quality gate for a reserved synthetic work order. */
    public function qaConfigureProductionQuality(int $company,int $actor,string $reference,?int $partner,int $unitCostCents,
        string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() &&
            preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference)===1 &&
            $unitCostCents>=0 && $unitCostCents<=100000000 && ($partner!==null?$partner>0:$unitCostCents===0) &&
            in_array($action,['preview','save'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,'projects.approve',function() use($company,$actor,$reference,$partner,$unitCostCents,$action,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && $row->status==='production_reserved' && $actor!==(int)$row->applied_by);
            $plan=$this->productionStored($company,$row);
            $this->require(!$this->productionStageHistory($company,$row,$plan)['hasRecords'] &&
                !$this->qaOperation($company,'SYN-VAL-PC-'.substr($reference,strlen('SYN-VAL-WO-'))) &&
                $this->qualityPolicy($company,$row)===null);
            if ($partner!==null) $this->require(DB::table('partners')->where('id',$partner)->where('company_id',$company)
                ->where('status','active')->where('name','like','Synthetic %')->exists());
            $ref='SYN-VAL-QG-'.substr($reference,strlen('SYN-VAL-WO-'));
            $body=['companyId'=>$company,'input'=>['reference'=>$ref,'order'=>$reference,'orderSnapshot'=>$row->snapshot,
                'partnerId'=>$partner,'quotedUnitCents'=>$unitCostCents,'configuredBy'=>$actor],
                'syntheticOnly'=>true,'stockChanged'=>false,'postingAllowed'=>false];
            $hash=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));$body+=['snapshot'=>$hash];
            if ($action==='save') {
                $this->require(hash_equals($hash,$expected));
                DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$ref,'snapshot'=>$hash,
                    'plan'=>json_encode($body,JSON_THROW_ON_ERROR),'status'=>'quality_required','approved_by'=>$actor,
                    'created_at'=>now(),'updated_at'=>now()]);
                $this->qaAudit($company,$actor,$ref,'synthetic_inventory.quality_required',$hash);
            }
            return $body;
        });
    }

    private function qualityPolicy(int $company,object $row): ?array
    {
        $ref='SYN-VAL-QG-'.substr($row->reference,strlen('SYN-VAL-WO-'));
        $policy=$this->qaOperation($company,$ref);
        $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_valuation_qa')
            ->where('entity_id',$ref)->where('event_type','synthetic_inventory.quality_required')->limit(2)->get();
        if (!$policy) {$this->require($audit->isEmpty());return null;}
        $p=json_decode($policy->plan,true,32,JSON_THROW_ON_ERROR);$i=$p['input'];
        $this->qaStored($policy,$company,$i,$policy->snapshot);
        $this->require($policy->status==='quality_required' && $i['reference']===$ref && $i['order']===$row->reference &&
            $i['orderSnapshot']===$row->snapshot && $i['configuredBy']===(int)$policy->approved_by &&
            $i['configuredBy']!==(int)$row->applied_by && $audit->count()===1 &&
            (int)$audit->first()->actor_user_id===$i['configuredBy'] &&
            json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['snapshot'=>$policy->snapshot]);
        return $p;
    }

    /** Rebuild the external-service and inspection evidence from immutable ordered events. */
    private function qualityHistory(int $company,object $row,array $policy,array $source): array
    {
        $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_quality')
            ->where('entity_id',$row->reference)->orderBy('id')->limit(21)->get();
        $this->require($records->count()<=20);
        $state=['dispatched'=>false,'returned'=>false,'accepted'=>false,'last'=>$policy['snapshot'],'events'=>[]];
        foreach ($records as $r) {
            $p=json_decode($r->metadata,true,32,JSON_THROW_ON_ERROR);
            $body=$p;unset($body['snapshot']);
            $this->require(hash_equals($p['snapshot'],hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))) &&
                $p['companyId']===$company && $p['reference']===$row->reference &&
                $p['policySnapshot']===$policy['snapshot'] && $p['sourceSnapshot']===$source['snapshot'] &&
                $p['previous']===$state['last'] && $p['actorId']===(int)$r->actor_user_id &&
                $r->event_type==='synthetic_production.'.$p['kind'] && $p['units']===$source['good'] &&
                DB::table('users')->where('id',$p['actorId'])->exists());
            $this->qualityTransition($row,$policy,$state,$p['kind'],$p['acceptedUnits'],$p['actorId'],$source['good']);
            $state['last']=$p['snapshot'];$state['events'][]=$p;
        }
        return $state;
    }

    private function qualityTransition(object $row,array $policy,array &$state,string $kind,int $accepted,int $actor,int $good): void
    {
        $this->require(!$state['accepted']);
        $external=$policy['input']['partnerId']!==null;
        if ($kind==='dispatch') {
            $this->require($external && !$state['dispatched'] && $accepted===0);
            $state['dispatched']=true;
        } elseif ($kind==='return') {
            $this->require($external && $state['dispatched'] && !$state['returned'] && $accepted===0);
            $state['returned']=true;
        } else {
            // Whole-batch release only. Failed inspections may be repeated;
            // partial acceptance never releases any output automatically.
            $this->require($kind==='inspection' && (!$external||$state['returned']) &&
                $accepted>=0 && $accepted<=$good && $actor!==(int)$row->applied_by &&
                $actor!==($state['events'][0]['actorId']??0));
            $state['accepted']=$accepted===$good;
        }
    }

    /** Record external handoff/return and independent whole-batch inspection; no supplier order or stock transit. */
    public function qaProductionQualityEvent(int $company,int $actor,string $reference,string $kind,int $acceptedUnits,
        string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() &&
            preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference)===1 &&
            in_array($kind,['dispatch','return','inspection'],true) && $acceptedUnits>=0 && $acceptedUnits<=10000 &&
            in_array($action,['preview','save'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,$kind==='inspection'?'projects.approve':'projects.write',
            function() use($company,$actor,$reference,$kind,$acceptedUnits,$action,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && $row->status==='production_receiving');
            $policy=$this->qualityPolicy($company,$row);$this->require($policy!==null);
            $plan=$this->productionStored($company,$row);$h=$this->productionStageHistory($company,$row,$plan);
            $source=$this->deferredOutput($company,$row,$plan,$h);$this->require($source!==null);
            if ($kind==='inspection') foreach ($h['applied'] as $stage)
                $this->require($actor!==(int)$stage->applied_by);
            if ($policy['input']['partnerId']!==null) $this->require(DB::table('partners')->where('id',$policy['input']['partnerId'])
                ->where('company_id',$company)->where('status','active')->where('name','like','Synthetic %')->exists());
            $state=$this->qualityHistory($company,$row,$policy,$source);
            $this->require(count($state['events'])<20);
            $previous=$state['last'];
            $this->qualityTransition($row,$policy,$state,$kind,$acceptedUnits,$actor,$source['good']);
            $body=['companyId'=>$company,'reference'=>$reference,'policySnapshot'=>$policy['snapshot'],
                'sourceSnapshot'=>$source['snapshot'],'previous'=>$previous,'kind'=>$kind,'actorId'=>$actor,
                'units'=>$source['good'],'acceptedUnits'=>$acceptedUnits,'partnerId'=>$policy['input']['partnerId'],
                'quotedExternalCostCents'=>$source['good']*$policy['input']['quotedUnitCents'],
                'releaseAllowed'=>$state['accepted'],'syntheticOnly'=>true,'stockChanged'=>false,'postingAllowed'=>false];
            $hash=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));$body+=['snapshot'=>$hash];
            if ($action==='save') {
                $this->require(hash_equals($hash,$expected));
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_production_quality',
                    'entity_id'=>$reference,'event_type'=>'synthetic_production.'.$kind,
                    'metadata'=>json_encode($body,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            }
            return $body;
        });
    }

    private function qualityReleaseSnapshot(int $company,object $row,array $source): ?string
    {
        $policy=$this->qualityPolicy($company,$row);
        if ($policy===null) return null;
        $h=$this->qualityHistory($company,$row,$policy,$source);
        $this->require($h['accepted']);
        return $h['last'];
    }

    public function qaProductionOutputReceipt(int $company,int $actor,string $reference,int $batch,int $units,
        string $action,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference) &&
            $batch>=1 && $batch<=100 && $units>=1 && $units<=10000 &&
            in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$reference,$batch,$units,$action,$expected) {
            $this->guard($company,$actor,'inventory.read');$this->guard($company,$actor,'inventory.write');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && in_array($row->status,['production_receiving','production_completed'],true));
            $plan=$this->productionStored($company,$row);
            $h=$this->productionStageHistory($company,$row,$plan);
            $source=$this->deferredOutput($company,$row,$plan,$h);
            $this->require($source!==null);
            $history=$this->outputReceiptHistory($company,$row,$source);
            $input=['reference'=>$reference,'sourceSnapshot'=>$source['snapshot'],'batch'=>$batch,'units'=>$units];
            $quality=$this->qualityReleaseSnapshot($company,$row,$source);
            if ($quality!==null) $input['qualitySnapshot']=$quality;
            $old=$history['records'][$batch]??null;
            if ($old) {
                $this->require($action==='apply' && (int)$old->applied_by===$actor);
                return $this->qaStored($old,$company,$input,$expected)+['status'=>'receipt_applied','replayed'=>true,'qaLedgerChanged'=>false];
            }
            $this->require($row->status==='production_receiving' && $batch===$history['next']);
            $this->productionCurrentAuthorization($company,$row,$plan);
            $allocation=\App\Domain\Production\ProductionCostAllocation::project($source['value'],$source['good'],
                $source['scrap'],0,$history['received'],$units);
            $this->require($batch<100 || $allocation['remainingGoodUnits']===0);
            $i=$plan['input'];$this->productionPiece($company,$i['output']);
            $before=$this->qaPosition($company,$i['output'],$this->location($company,$i['warehouse'],$i['location']));
            $this->qaUnreserved($company,$i['output'],$before);
            $after=StockValuation::state($before['quantity']+$units*10000,$before['value']+$allocation['receiptValue']);
            $body=['companyId'=>$company,'input'=>$input,'allocation'=>$allocation,'outputProduct'=>$i['output'],
                'before'=>$before,'after'=>$after,'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
            $p=$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
            if ($action==='preview') return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            $this->qaSavePosition($company,$i['output'],$before,$after);
            if ($allocation['remainingGoodUnits']===0) $this->require(DB::table('qa_valuation_operations')->where('id',$row->id)
                ->where('status','production_receiving')->update(['status'=>'production_completed','updated_at'=>now()])===1);
            $ref='SYN-VAL-PR-'.substr($reference,strlen('SYN-VAL-WO-')).'-'.$batch;
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$ref,'snapshot'=>$expected,
                'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'status'=>'applied','applied_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->qaAudit($company,$actor,$ref,'synthetic_inventory.production_output_received',$expected);
            return $p+['status'=>'receipt_applied','replayed'=>false,'qaLedgerChanged'=>true];
        });
    }

    public function qaProductionProgress(int $company,int $actor,string $reference): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$reference) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && in_array($row->status,['production_reserved','production_receiving','production_completed'],true) &&
                !$this->qaOperation($company,'SYN-VAL-PC-'.substr($reference,strlen('SYN-VAL-WO-'))));
            $plan=$this->productionStored($company,$row);
            $h=$this->productionStageHistory($company,$row,$plan);
            $source=$this->deferredOutput($company,$row,$plan,$h);
            $receipt=$source?$this->outputReceiptHistory($company,$row,$source):null;
            $result=['companyId'=>$company,'reference'=>$reference,'status'=>$row->status,'good'=>$h['good'],'scrap'=>$h['scrap'],
                'remainingUnits'=>$plan['input']['units']-$h['good']-$h['scrap'],'consumed'=>$h['consumed'],
                'cumulativeValue'=>$h['value'],'wipValue'=>$row->status==='production_completed'?0:$h['value'],
                'nextStage'=>$h['next'],'nextAttempt'=>$h['attempt'],'pendingApproval'=>$h['pending']!==null,'syntheticOnly'=>true];
            if ($receipt!==null) {
                $result['wipValue']=$source['value']-$receipt['value'];
                $result+=['receivedUnits'=>$receipt['received'],'remainingOutputUnits'=>$source['good']-$receipt['received'],
                    'pendingOutputValue'=>$result['wipValue'],'nextReceipt'=>$receipt['next']];
            }
            return $result;
        });
    }

    /** Synthetic resource master, one immutable revision current per company. */
    private function resourceCurrent(int $company): ?object
    {
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)
            ->where('reference','like','SYN-VAL-RC-%')->where('status','resource_active')
            ->limit(2)->lockForUpdate()->get();
        $this->require($rows->count()<=1);
        return $rows->first();
    }

    private function resourceStored(int $company,object $row): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $i=$p['input']??null;
        $this->require(is_array($i) && is_int($i['version']??null) && $i['version']>=1 && $i['version']<=100 &&
            $row->reference==='SYN-VAL-RC-'.$i['version'] && ($i['reference']??null)===$row->reference &&
            $row->applied_by!==null && in_array($row->status,['resource_active','resource_archived'],true));
        return $this->qaStored($row,$company,$i,$row->snapshot);
    }

    public function qaResourceCatalog(int $company,int $actor,array $centers,array $machines,string $action,
        ?string $previous=null,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(in_array($action,['preview','save'],true) &&
            ($previous===null || (bool)preg_match('/^[a-f0-9]{64}$/D',$previous)) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$centers,$machines,$action,$previous,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $catalog=\App\Domain\Production\ResourceCatalog::normalize($centers,$machines);
            $current=$this->resourceCurrent($company);
            $old=$current?$this->resourceStored($company,$current):null;
            if ($action==='save' && $current && hash_equals($current->snapshot,$expected)) {
                $this->require((int)$current->applied_by===$actor && $old['input']['previous']===$previous &&
                    $old['input']['catalog']===$catalog);
                return $old+['status'=>'resource_saved','replayed'=>true];
            }
            $this->require(($current?$current->snapshot:null)===$previous);
            $version=($old['input']['version']??0)+1;
            $this->require($version<=100);
            $reference='SYN-VAL-RC-'.$version;
            $this->require(!$this->qaOperation($company,$reference));
            $input=['reference'=>$reference,'version'=>$version,'previous'=>$previous,'catalog'=>$catalog];
            $body=['companyId'=>$company,'input'=>$input,'syntheticOnly'=>true,'booked'=>false];
            $p=$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
            if ($action==='preview') return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            if ($current) $this->require(DB::table('qa_valuation_operations')->where('id',$current->id)
                ->where('status','resource_active')->update(['status'=>'resource_archived','updated_at'=>now()])===1);
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,
                'snapshot'=>$expected,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'applied_by'=>$actor,
                'status'=>'resource_active','created_at'=>now(),'updated_at'=>now()]);
            $this->qaAudit($company,$actor,$reference,'synthetic_production.resources_saved',$expected);
            return $p+['status'=>'resource_saved','replayed'=>false];
        });
    }

    public function qaReadResourceCatalog(int $company,int $actor,?int $version=null): ?array
    {
        $this->qaGuard();
        $this->require($version===null || ($version>=1 && $version<=100));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$version) {
            $this->guard($company,$actor,'inventory.read');
            $row=$version===null?$this->resourceCurrent($company):$this->qaOperation($company,'SYN-VAL-RC-'.$version);
            return $row?$this->resourceStored($company,$row)+['status'=>$row->status]:null;
        });
    }

    private function maintenanceCurrent(int $company): ?object
    {
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)
            ->where('reference','like','SYN-VAL-MT-%')->where('status','maintenance_active')
            ->limit(2)->lockForUpdate()->get();
        $this->require($rows->count()<=1);
        return $rows->first();
    }

    private function maintenanceStored(int $company,object $row): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $i=$p['input']??null;
        $this->require(is_array($i) && is_int($i['version']??null) && $i['version']>=1 && $i['version']<=100 &&
            $row->reference==='SYN-VAL-MT-'.$i['version'] && ($i['reference']??null)===$row->reference &&
            $row->applied_by!==null && in_array($row->status,['maintenance_active','maintenance_archived'],true));
        return $this->qaStored($row,$company,$i,$row->snapshot);
    }

    /** Replace a bounded synthetic maintenance plan; empty entries clear the active windows. */
    public function qaMaintenancePlan(int $company,int $actor,array $entries,string $action,
        ?string $previous=null,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(in_array($action,['preview','save'],true) &&
            ($previous===null || (bool)preg_match('/^[a-f0-9]{64}$/D',$previous)) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$entries,$action,$previous,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $current=$this->maintenanceCurrent($company);
            $old=$current?$this->maintenanceStored($company,$current):null;
            $catalogRow=$this->resourceCurrent($company);
            $this->require($catalogRow!==null);
            $catalog=$this->resourceStored($company,$catalogRow);
            $windows=\App\Domain\Production\MaintenancePlan::normalize($entries,$catalog['input']['catalog']);
            if ($action==='save' && $current && hash_equals($current->snapshot,$expected)) {
                $this->require((int)$current->applied_by===$actor && $old['input']['previous']===$previous &&
                    $old['input']['entries']===$windows && $old['resourceSnapshot']===$catalogRow->snapshot);
                return $old+['status'=>'maintenance_saved','replayed'=>true];
            }
            $this->require(($current?$current->snapshot:null)===$previous);
            $version=($old['input']['version']??0)+1;
            $this->require($version<=100);
            $reference='SYN-VAL-MT-'.$version;
            $this->require(!$this->qaOperation($company,$reference));
            $calendar=$this->capacityCurrent($company);
            if ($calendar) \App\Domain\Production\MaintenancePlan::validateCalendar($windows,
                $this->capacityStored($company,$calendar)['calendar']);
            $input=['reference'=>$reference,'version'=>$version,'previous'=>$previous,'entries'=>$windows];
            $body=['companyId'=>$company,'input'=>$input,'resourceSnapshot'=>$catalogRow->snapshot,
                'checkedCalendarSnapshot'=>$calendar?$calendar->snapshot:null,'syntheticOnly'=>true,'booked'=>false];
            $p=$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
            if ($action==='preview') return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            if ($current) $this->require(DB::table('qa_valuation_operations')->where('id',$current->id)
                ->where('status','maintenance_active')->update(['status'=>'maintenance_archived','updated_at'=>now()])===1);
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,
                'snapshot'=>$expected,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'applied_by'=>$actor,
                'status'=>'maintenance_active','created_at'=>now(),'updated_at'=>now()]);
            $this->qaAudit($company,$actor,$reference,'synthetic_production.maintenance_saved',$expected);
            return $p+['status'=>'maintenance_saved','replayed'=>false];
        });
    }

    public function qaReadMaintenancePlan(int $company,int $actor,?int $version=null): ?array
    {
        $this->qaGuard();
        $this->require($version===null || ($version>=1 && $version<=100));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$version) {
            $this->guard($company,$actor,'inventory.read');
            $row=$version===null?$this->maintenanceCurrent($company):$this->qaOperation($company,'SYN-VAL-MT-'.$version);
            return $row?$this->maintenanceStored($company,$row)+['status'=>$row->status]:null;
        });
    }

    /** Exactly one current synthetic calendar per company. Old versions remain immutable. */
    private function capacityCurrent(int $company): ?object
    {
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)
            ->where('reference','like','SYN-VAL-CAL-%')->where('status','capacity_active')
            ->limit(2)->lockForUpdate()->get();
        $this->require($rows->count()<=1);
        return $rows->first();
    }

    private function capacityStored(int $company,object $row): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $i=$p['input']??null;
        $this->require(is_array($i) && is_int($i['version']??null) && $i['version']>=1 && $i['version']<=100 &&
            $row->reference==='SYN-VAL-CAL-'.$i['version'] && ($i['reference']??null)===$row->reference &&
            $row->applied_by!==null && in_array($row->status,['capacity_active','capacity_archived'],true));
        return $this->qaStored($row,$company,$i,$row->snapshot);
    }

    /** Preview or replace the entire bounded calendar, with optimistic version control. */
    public function qaCapacityCalendar(int $company,int $actor,array $days,string $action,
        ?string $previous=null,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require(in_array($action,['preview','save'],true) &&
            ($previous===null || (bool)preg_match('/^[a-f0-9]{64}$/D',$previous)) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$days,$action,$previous,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $current=$this->capacityCurrent($company);
            $old=$current?$this->capacityStored($company,$current):null;
            // An identical retry of the latest successful save cannot create another revision.
            if ($action==='save' && $current && hash_equals($current->snapshot,$expected)) {
                $this->require((int)$current->applied_by===$actor && $old['input']['previous']===$previous &&
                    $old['input']['days']===$days);
                return $old+['status'=>'capacity_saved','replayed'=>true];
            }
            $this->require(($current?$current->snapshot:null)===$previous);
            $version=($old['input']['version']??0)+1;
            $this->require($version<=100);
            $reference='SYN-VAL-CAL-'.$version;
            $this->require(!$this->qaOperation($company,$reference));
            $calendar=\App\Domain\Production\CapacityCalendar::project($days);
            $catalogRow=$this->resourceCurrent($company);
            $catalog=$catalogRow?$this->resourceStored($company,$catalogRow):null;
            if ($catalog!==null) \App\Domain\Production\ResourceCatalog::validateCalendar($catalog['input']['catalog'],$calendar);
            $maintenanceRow=$this->maintenanceCurrent($company);
            $maintenance=$maintenanceRow?$this->maintenanceStored($company,$maintenanceRow):null;
            if ($maintenance!==null) {
                $this->require($catalog!==null && $maintenance['resourceSnapshot']===$catalog['snapshot']);
                \App\Domain\Production\MaintenancePlan::validateCalendar($maintenance['input']['entries'],$calendar);
            }
            $orders=[];
            foreach ($calendar['days'] as $day) {
                foreach ($day['operations'] as $op) {
                    $ref=$op['order'];
                    if (isset($orders[$ref])) continue;
                    $this->require(count($orders)<100);
                    $row=$this->qaOperation($company,$ref);
                    $this->require($row!==null && in_array($row->status,['production_planned','production_reserved'],true));
                    $plan=$this->productionStored($company,$row);
                    $this->productionCurrentAuthorization($company,$row,$plan);
                    $orders[$ref]=['snapshot'=>$row->snapshot,'status'=>$row->status];
                }
            }
            ksort($orders);
            $input=['reference'=>$reference,'version'=>$version,'previous'=>$previous,'days'=>$days];
            $body=['companyId'=>$company,'input'=>$input,'calendar'=>$calendar,'orders'=>$orders,
                'syntheticOnly'=>true,'booked'=>false,'posted'=>false];
            if ($catalog!==null) $body+=['resourceSnapshot'=>$catalog['snapshot'],'resourceVersion'=>$catalog['input']['version']];
            if ($maintenance!==null) {
                $body['maintenanceSnapshot']=$maintenance['snapshot'];
                $body['netCapacity']=\App\Domain\Production\MaintenancePlan::netCapacity($maintenance['input']['entries'],$calendar);
            }
            $p=$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
            if ($action==='preview') return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            if ($current) $this->require(DB::table('qa_valuation_operations')->where('id',$current->id)
                ->where('status','capacity_active')->update(['status'=>'capacity_archived','updated_at'=>now()])===1);
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,
                'snapshot'=>$expected,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'applied_by'=>$actor,
                'status'=>'capacity_active','created_at'=>now(),'updated_at'=>now()]);
            $this->qaAudit($company,$actor,$reference,'synthetic_production.capacity_saved',$expected);
            return $p+['status'=>'capacity_saved','replayed'=>false];
        });
    }

    /** Read historical or current snapshot, not a claim that its orders are still executable. */
    public function qaReadCapacityCalendar(int $company,int $actor,?int $version=null): ?array
    {
        $this->qaGuard();
        $this->require($version===null || ($version>=1 && $version<=100));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$version) {
            $this->guard($company,$actor,'inventory.read');
            $row=$version===null?$this->capacityCurrent($company):$this->qaOperation($company,'SYN-VAL-CAL-'.$version);
            if (!$row) return null;
            return $this->capacityStored($company,$row)+['status'=>$row->status,'historicalProjection'=>true];
        });
    }

    /** Read-only dashboard of saved schedule and current source state, not actual machine telemetry. */
    public function qaProductionDashboard(int $company,int $actor): ?array
    {
        $this->qaGuard();
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->capacityCurrent($company);
            if (!$row) return null;
            $p=$this->capacityStored($company,$row);
            $catalog=$this->resourceCurrent($company);
            if ($catalog) $this->resourceStored($company,$catalog);
            $sources=[];
            foreach ($p['orders'] as $ref=>$source) {
                $order=$this->qaOperation($company,$ref);
                $this->require($order!==null);
                $plan=$this->productionStored($company,$order);
                $h=$this->productionStageHistory($company,$order,$plan);
                $sources[]=['reference'=>$ref,'status'=>$order->status,'plannedUnits'=>$plan['input']['units'],
                    'stagedGoodUnits'=>$h['good'],'stagedScrapUnits'=>$h['scrap'],
                    'sourceChanged'=>$order->snapshot!==$source['snapshot'] || $order->status!==$source['status']];
            }
            return ['companyId'=>$company,'calendarSnapshot'=>$row->snapshot,
                'resourceRevisionChanged'=>($p['resourceSnapshot']??null)!==($catalog?$catalog->snapshot:null),
                'projection'=>\App\Domain\Production\CapacityDashboard::project($p['calendar']),
                'orders'=>$sources,'syntheticOnly'=>true,'booked'=>false,'actualTelemetry'=>false];
        });
    }

    /** Immutable synthetic execution revisions for a single operation in a saved calendar. */
    private function executionSource(int $company,object $row,string $operation): array
    {
        $p=$this->capacityStored($company,$row);
        foreach ($p['calendar']['days'] as $day) {
            foreach ($day['operations'] as $op) {
                if ($op['reference']===$operation)
                    return ['calendarVersion'=>$p['input']['version'],'calendarSnapshot'=>$row->snapshot,
                        'date'=>$day['date'],'operation'=>$op,'orderSnapshot'=>$p['orders'][$op['order']]['snapshot']];
            }
        }
        throw new \DomainException('Synthetic scheduled operation not found.');
    }

    private function executionHistory(int $company,array $source): array
    {
        $prefix='SYN-VAL-EX-'.$source['calendarVersion'].'-'.substr($source['operation']['reference'],7).'-';
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')
            ->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($rows->count()<=100);
        $previous=null;$version=1;$records=[];
        foreach ($rows as $record) {
            $p=json_decode($record->plan,true,32,JSON_THROW_ON_ERROR);$i=$p['input']??null;
            $this->require(is_array($i) && $record->reference===$prefix.$version && $record->status==='execution_saved' &&
                $record->applied_by!==null && ($i['version']??null)===$version &&
                ($i['previous']??null)===$previous && ($i['source']??null)===$source);
            $this->qaStored($record,$company,$i,$record->snapshot);
            $records[$version]=['row'=>$record,'plan'=>$p];$previous=$record->snapshot;$version++;
        }
        return ['prefix'=>$prefix,'next'=>$version,'previous'=>$previous,'records'=>$records];
    }

    /** Preview/save elapsed synthetic minutes and illustrative costs, without accounting posting. */
    public function qaProductionExecution(int $company,int $actor,string $operation,int $running,int $stopped,
        string $reason,string $action,?string $previous=null,?string $expected=null): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-OP-[0-9]{1,12}$/D',$operation) &&
            $running>=0 && $running<=1440 && $stopped>=0 && $stopped<=1440 &&
            $running+$stopped>=1 && $running+$stopped<=1440 &&
            ($stopped===0?$reason==='':in_array($reason,['breakdown','maintenance','material_wait','setup'],true)) &&
            in_array($action,['preview','save'],true) &&
            ($previous===null || (bool)preg_match('/^[a-f0-9]{64}$/D',$previous)) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,'projects.write',function() use($company,$actor,$operation,$running,$stopped,$reason,$action,$previous,$expected) {
            $this->guard($company,$actor,'inventory.read');
            $calendar=$this->capacityCurrent($company);
            $this->require($calendar!==null);
            $source=$this->executionSource($company,$calendar,$operation);
            $history=$this->executionHistory($company,$source);
            $last=$history['records'][$history['next']-1]??null;
            if ($action==='save' && $last && hash_equals($last['row']->snapshot,$expected)) {
                $i=$last['plan']['input'];
                $this->require((int)$last['row']->applied_by===$actor && $i['previous']===$previous &&
                    $i['running']===$running && $i['stopped']===$stopped && $i['reason']===$reason);
                return $last['plan']+['status'=>'execution_saved','replayed'=>true];
            }
            $this->require($history['previous']===$previous && $history['next']<=100);
            $catalog=$this->resourceCurrent($company);
            $cal=$this->capacityStored($company,$calendar);
            if ($catalog) $this->resourceStored($company,$catalog);
            $this->require(($cal['resourceSnapshot']??null)===($catalog?$catalog->snapshot:null));
            $order=$this->qaOperation($company,$source['operation']['order']);
            $this->require($order!==null && $order->snapshot===$source['orderSnapshot'] &&
                in_array($order->status,['production_reserved','production_receiving','production_completed'],true));
            $plan=$this->productionStored($company,$order);
            $this->productionCurrentAuthorization($company,$order,$plan);
            $reference=$history['prefix'].$history['next'];
            $this->require(!$this->qaOperation($company,$reference));
            $input=['reference'=>$reference,'version'=>$history['next'],'previous'=>$previous,'source'=>$source,
                'running'=>$running,'stopped'=>$stopped,'reason'=>$reason];
            $planned=$source['operation']['minutes'];$elapsed=$running+$stopped;
            $master=$catalog?$this->resourceStored($company,$catalog):null;
            $machine=$master['input']['catalog']['machines'][$source['operation']['machine']]??null;
            $rate=$machine['rateCentsPerMinute']??100;
            $this->require(is_int($rate) && $rate>=0 && $rate<=100000);
            $body=['companyId'=>$company,'input'=>$input,'orderStatus'=>$order->status,'plannedMinutes'=>$planned,
                'elapsedMinutes'=>$elapsed,'timeVarianceMinutes'=>$elapsed-$planned,'rateCentsPerMinute'=>$rate,
                'rateSource'=>array_key_exists('rateCentsPerMinute',$machine??[])?'synthetic_catalog':'synthetic_default',
                'resourceSnapshot'=>$catalog?$catalog->snapshot:null,
                'plannedCostCents'=>$planned*$rate,'executionCostCents'=>$elapsed*$rate,'costVarianceCents'=>($elapsed-$planned)*$rate,
                'syntheticOnly'=>true,'actualTelemetry'=>false,'posted'=>false];
            $p=$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
            if ($action==='preview') return $p;
            $this->require(hash_equals($p['snapshot'],$expected));
            DB::table('qa_valuation_operations')->insert(['company_id'=>$company,'reference'=>$reference,
                'snapshot'=>$expected,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'applied_by'=>$actor,
                'status'=>'execution_saved','created_at'=>now(),'updated_at'=>now()]);
            $this->qaAudit($company,$actor,$reference,'synthetic_production.execution_saved',$expected);
            return $p+['status'=>'execution_saved','replayed'=>false];
        });
    }

    public function qaReadProductionExecution(int $company,int $actor,int $calendarVersion,string $operation,?int $version=null): ?array
    {
        $this->qaGuard();
        $this->require($calendarVersion>=1 && $calendarVersion<=100 &&
            (bool)preg_match('/^SYN-OP-[0-9]{1,12}$/D',$operation) && ($version===null || ($version>=1 && $version<=100)));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$calendarVersion,$operation,$version) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->qaOperation($company,'SYN-VAL-CAL-'.$calendarVersion);
            if (!$row) return null;
            $source=$this->executionSource($company,$row,$operation);
            $history=$this->executionHistory($company,$source);
            $record=$history['records'][$version??($history['next']-1)]??null;
            return $record?$record['plan']+['historicalProjection'=>true]:null;
        });
    }

    /** Scoped day performance, latest saved execution only, never OEE or accounting posting. */
    public function qaProductionPerformance(int $company,int $actor,string $date): ?array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date) &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$date) {
            $this->guard($company,$actor,'inventory.read');
            $row=$this->capacityCurrent($company);
            if (!$row) return null;
            $p=$this->capacityStored($company,$row);
            $day=null;
            foreach ($p['calendar']['days'] as $candidate) if ($candidate['date']===$date) $day=$candidate;
            if (!$day) return null;
            $catalog=$this->resourceCurrent($company);
            if ($catalog) $this->resourceStored($company,$catalog);
            $maintenance=$this->maintenanceCurrent($company);
            if ($maintenance) $this->maintenanceStored($company,$maintenance);
            $totals=['plannedMinutes'=>0,'runningMinutes'=>0,'downtimeMinutes'=>0,'elapsedMinutes'=>0,
                'plannedCostCents'=>0,'executionCostCents'=>0,'timeVarianceMinutes'=>0,'costVarianceCents'=>0];
            $reasons=['breakdown'=>0,'maintenance'=>0,'material_wait'=>0,'setup'=>0];
            $recorded=0;$rows=[];
            foreach ($day['operations'] as $op) {
                $source=['calendarVersion'=>$p['input']['version'],'calendarSnapshot'=>$row->snapshot,
                    'date'=>$date,'operation'=>$op,'orderSnapshot'=>$p['orders'][$op['order']]['snapshot']];
                $history=$this->executionHistory($company,$source);
                $last=$history['records'][$history['next']-1]['plan']??null;
                if (!$last) continue;
                $recorded++;
                $i=$last['input'];
                $totals['runningMinutes']+=$i['running'];$totals['downtimeMinutes']+=$i['stopped'];
                if ($i['stopped']>0) $reasons[$i['reason']]+=$i['stopped'];
                foreach (['plannedMinutes','elapsedMinutes','plannedCostCents','executionCostCents',
                    'timeVarianceMinutes','costVarianceCents'] as $key) $totals[$key]+=$last[$key];
                $rows[]=['operation'=>$op['reference'],'machine'=>$op['machine'],'executionSnapshot'=>$last['snapshot'],
                    'runningMinutes'=>$i['running'],'downtimeMinutes'=>$i['stopped'],'reason'=>$i['reason'],
                    'timeVarianceMinutes'=>$last['timeVarianceMinutes'],'costVarianceCents'=>$last['costVarianceCents']];
            }
            $all=count($day['operations']);
            return ['companyId'=>$company,'date'=>$date,'calendarSnapshot'=>$row->snapshot,'recorded'=>$recorded,
                'unrecorded'=>$all-$recorded,'coverageBasisPoints'=>$all?intdiv($recorded*10000+intdiv($all,2),$all):null,
                'runningShareBasisPoints'=>$totals['elapsedMinutes']?intdiv($totals['runningMinutes']*10000+intdiv($totals['elapsedMinutes'],2),$totals['elapsedMinutes']):null,
                'totals'=>$totals,'downtimeByReason'=>$reasons,'rows'=>$rows,
                'resourceRevisionChanged'=>($p['resourceSnapshot']??null)!==($catalog?$catalog->snapshot:null),
                'maintenanceRevisionChanged'=>($p['maintenanceSnapshot']??null)!==($maintenance?$maintenance->snapshot:null),
                'syntheticOnly'=>true,'actualTelemetry'=>false,'posted'=>false];
        });
    }

    /** Read-only cumulative reconciliation, not an incremental journal or posting instruction. */
    public function qaProductionJournalProjection(int $company,int $actor,string $reference): array
    {
        return $this->qaProductionJournalView($company,$actor,$reference,false);
    }

    public function qaProductionJournalEvents(int $company,int $actor,string $reference): array
    {
        return $this->qaProductionJournalView($company,$actor,$reference,true);
    }

    /**
     * Bind verified production source events to explicit synthetic accounts.
     * The selected period/date is a proposal, not a proven source event date.
     * No journals, accounts or operational stock are written here.
     */
    private function productionRecordedExecution(int $company,string $order,array $event): array
    {
        $row=$this->qaOperation($company,$event['sourceReference']);
        $this->require($row!==null && $row->status==='applied' && $row->applied_by!==null &&
            $row->snapshot===$event['sourceSnapshot']);
        $kind=$event['kind'];
        $type=match($kind) {
            'completion'=>'synthetic_inventory.production_completed',
            'stage'=>'synthetic_inventory.production_stage_applied',
            'receipt'=>'synthetic_inventory.production_output_received',
        };
        $ref=$kind==='completion'?$order:$row->reference;
        $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_valuation_qa')
            ->where('entity_id',$ref)->where('event_type',$type)->limit(2)->get();
        $this->require($records->count()===1);
        $a=$records->first();
        $this->require((int)$a->actor_user_id===(int)$row->applied_by &&
            json_decode($a->metadata,true,16,JSON_THROW_ON_ERROR)===['snapshot'=>$row->snapshot]);
        $dates=[$row->created_at,$row->updated_at,$a->created_at];
        foreach ($dates as $stamp) {
            $this->require(is_string($stamp) && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',$stamp)===1);
            $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$stamp,new \DateTimeZone('UTC'));
            $this->require($parsed!==false && $parsed->format('Y-m-d H:i:s')===$stamp);
        }
        // This is the recorded application time, not an asserted physical production date.
        $this->require($dates[0]<=$dates[1] && $dates[1]<=$dates[2] &&
            substr($dates[1],0,10)===substr($dates[2],0,10));
        return ['auditId'=>(int)$a->id,'actorId'=>(int)$a->actor_user_id,'sourceReference'=>$row->reference,
            'sourceSnapshot'=>$row->snapshot,'operationUpdatedAt'=>$dates[1],'auditRecordedAt'=>$dates[2],
            'recordedDate'=>substr($dates[2],0,10),'dateBasis'=>'qa_application_audit'];
    }

    public function qaProductionMappedJournalPreview(int $company,int $actor,string $reference,
        array $mapping,int $yearId,int $periodId,string $date,bool $useRecordedDates=false): array
    {
        return $this->productionMappedJournal($company,$actor,$reference,$mapping,$yearId,$periodId,$date,$useRecordedDates,false);
    }

    // Historical mode is reachable only from the verified read-only ledger path.
    private function productionMappedJournal(int $company,int $actor,string $reference,array $mapping,
        int $yearId,int $periodId,string $date,bool $useRecordedDates,bool $historical): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:' && $yearId>0 && $periodId>0 &&
            preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date)===1 &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$reference,$mapping,$yearId,$periodId,$date,$useRecordedDates,$historical) {
            $source=$this->qaProductionJournalView($company,$actor,$reference,true,$historical);
            $types=['material_stock'=>'synthetic_inventory','work_in_progress'=>'synthetic_wip',
                'finished_goods'=>'synthetic_inventory','labor_absorption'=>'synthetic_expense','overhead_absorption'=>'synthetic_expense'];
            $this->require(count($mapping)===count($types) && array_diff_key($mapping,$types)===[] &&
                array_diff_key($types,$mapping)===[]);
            $accounts=[];$seen=[];
            foreach ($types as $role=>$type) {
                $id=$mapping[$role];
                $this->require(is_int($id) && $id>0 && !isset($seen[$id]));
                $query=DB::table('accounts')->where('company_id',$company)->where('id',$id)->where('requires_open_item',false);
                if (!$historical) $query->where('active',true)->where('postable',true);
                $a=$query->lockForUpdate()->first();
                $this->require($a!==null && $a->type===$type && preg_match('/^[0-9]{3,8}$/D',$a->code)===1 &&
                    $a->name==='Synthetic account '.$a->code);
                $accounts[$role]=['accountId'=>$id,'code'=>$a->code,'type'=>$type];
                $seen[$id]=true;
            }
            $period=$historical?
                \App\Application\Accounting\LedgerPostingGuard::historicalPeriod($company,$yearId,$periodId):
                \App\Application\Accounting\LedgerPostingGuard::openPeriod($company,$yearId,$periodId);
            $this->require($date>=$period->starts_on && $date<=$period->ends_on);
            $mappingSnapshot=hash('sha256',json_encode(['companyId'=>$company,'accounts'=>$accounts],JSON_THROW_ON_ERROR));
            $calendar=['yearId'=>$yearId,'periodId'=>$periodId,'startsOn'=>$period->starts_on,
                'endsOn'=>$period->ends_on,'proposedDate'=>$date];
            $events=[];$totals=[];
            foreach ($accounts as $role=>$a) $totals[$role]=['debitCents'=>0,'creditCents'=>0];
            $previous=null;$lastAudit=null;
            foreach ($source['events'] as $event) {
                $recorded=null;$eventCalendar=$calendar;
                if ($useRecordedDates) {
                    $recorded=$this->productionRecordedExecution($company,$reference,$event);
                    $day=$recorded['recordedDate'];
                    $this->require($day>=$period->starts_on && $day<=$period->ends_on &&
                        ($lastAudit===null||($recorded['auditId']>$lastAudit['auditId'] &&
                            $recorded['auditRecordedAt']>=$lastAudit['auditRecordedAt'])));
                    $eventCalendar['proposedDate']=$day;
                    $lastAudit=$recorded;
                }
                $lines=[];$debit=0;$credit=0;
                foreach ($event['lines'] as $l) {
                    $role=$l['role'];$a=$accounts[$role]??null;
                    $this->require($a!==null && is_int($l['debitCents']) && is_int($l['creditCents']) &&
                        $l['debitCents']>=0 && $l['creditCents']>=0 &&
                        (($l['debitCents']>0)!==($l['creditCents']>0)));
                    $debit+=$l['debitCents'];$credit+=$l['creditCents'];
                    foreach (['debitCents','creditCents'] as $k) {
                        $this->require($totals[$role][$k]<=PHP_INT_MAX-$l[$k]);
                        $totals[$role][$k]+=$l[$k];
                    }
                    $lines[]=['lineNo'=>count($lines)+1,'role'=>$role,'accountId'=>$a['accountId'],
                        'debitCents'=>$l['debitCents'],'creditCents'=>$l['creditCents']];
                }
                $this->require($debit===$credit && $debit===$event['debitCents'] && $credit===$event['creditCents']);
                $body=['companyId'=>$company,'reference'=>$reference,'sourceEventId'=>$event['eventId'],
                    'sourceSnapshot'=>$event['sourceSnapshot'],'kind'=>$event['kind'],'mappingSnapshot'=>$mappingSnapshot,
                    'calendar'=>$eventCalendar,'previousProposal'=>$previous,'lines'=>$lines,'debitCents'=>$debit,'creditCents'=>$credit,
                    'zeroCentEvent'=>$event['zeroCentEvent'],'postingAllowed'=>false];
                if ($useRecordedDates) $body['recordedExecution']=$recorded;
                $previous=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));
                $events[]=$body+['proposalId'=>$previous];
            }
            $projection=$source['projection'];
            $this->require(array_sum(array_column($totals,'debitCents'))===$projection['totalDebitCents'] &&
                array_sum(array_column($totals,'creditCents'))===$projection['totalCreditCents'] &&
                $totals['work_in_progress']['debitCents']-$totals['work_in_progress']['creditCents']===$projection['wipCents']);
            $body=['companyId'=>$company,'reference'=>$reference,'sourceSnapshot'=>$source['snapshot'],
                'mapping'=>$accounts,'mappingSnapshot'=>$mappingSnapshot,'calendar'=>$calendar,'events'=>$events,
                'lastProposal'=>$previous,'totalsByRole'=>$totals,'wipCents'=>$projection['wipCents'],
                'wipRoundingResidualValue'=>$projection['wipRoundingResidualValue'],
                'accountMappingVerified'=>true,'sourceDatesVerified'=>false,'syntheticOnly'=>true,
                'posted'=>false,'postingAllowed'=>false];
            if ($useRecordedDates) {
                $body['recordedExecutionDatesVerified']=$events!==[];
                $body['dateBasis']='qa_application_audit';
            }
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /**
     * Completed-order, single-period synthetic ledger acceptance only.
     * Explicit snapshot confirmation by an independent actor. The recorded
     * QA date is intentionally not certified as a physical production date.
     */
    public function qaPostCompletedProduction(int $company,int $actor,string $reference,array $mapping,
        int $yearId,int $periodId,string $date,string $expected): array
    {
        return $this->transaction($company,$actor,'projects.approve',function() use($company,$actor,$reference,$mapping,$yearId,$periodId,$date,$expected) {
            $this->qaGuard();
            $this->require(DB::connection()->getDatabaseName()===':memory:' &&
                preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference)===1);
            $number='SYN-PROD-COMP-'.substr($reference,strlen('SYN-VAL-WO-'));
            $this->require(!DB::table('journals')->where('company_id',$company)->where(fn($q)=>$q
                ->where('number',$number)->orWhere('document_ref',$number))->exists() &&
                !DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_compensation')
                    ->where('entity_id',$reference)->exists());
            return $this->completedProductionLedger($company,$actor,$reference,$mapping,$yearId,$periodId,$date,$expected,null);
        });
    }

    /** Read-only proof, never creates a journal, even if the original audit is missing. */
    public function qaReadPostedProduction(int $company,int $reader,string $reference): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:' &&
            preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference)===1);
        return $this->transaction($company,$reader,'ledger.read',function() use($company,$reader,$reference) {
            $this->guard($company,$reader,'projects.read');
            $this->guard($company,$reader,'inventory.read');
            $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_ledger')
                ->where('entity_id',$reference)->where('event_type','synthetic_production.ledger_posted')->limit(2)->get();
            $this->require($records->count()===1);
            $record=$records->first();
            $m=json_decode($record->metadata,true,64,JSON_THROW_ON_ERROR);
            $p=$m['plan']??null;
            $this->require(is_array($p) && ($p['companyId']??null)===$company && ($p['reference']??null)===$reference &&
                is_array($p['mapping']??null) && is_array($p['calendar']??null) && is_string($p['snapshot']??null));
            $calendar=$p['calendar'];$mapping=[];
            $this->require(is_int($calendar['yearId']??null) && is_int($calendar['periodId']??null) &&
                is_string($calendar['proposedDate']??null));
            foreach ($p['mapping'] as $role=>$a) {
                $this->require(is_array($a) && is_int($a['accountId']??null));
                $mapping[$role]=$a['accountId'];
            }
            // A historical reader need not be the original poster, and a
            // later permission revocation must not invalidate prior evidence.
            $poster=(int)$record->actor_user_id;
            $this->require($poster>0 && DB::table('users')->where('id',$poster)->exists());
            $proof=$this->completedProductionLedger($company,$poster,$reference,$mapping,
                $calendar['yearId'],$calendar['periodId'],$calendar['proposedDate'],$p['snapshot'],$reader);
            return $proof+['fiscalYearId'=>$calendar['yearId'],'readOnly'=>true,'postingAllowed'=>false];
        });
    }

    /** Financial inverse preview only: inventory reversal has not been proven. */
    public function qaProductionReversalPreview(int $company,int $actor,string $reference,string $date): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:' &&
            preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date)===1 &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
        return $this->transaction($company,$actor,'projects.approve',function() use($company,$actor,$reference,$date) {
            $this->guard($company,$actor,'ledger.post');
            $proof=$this->qaReadPostedProduction($company,$actor,$reference);
            $this->require($this->qaReadProductionCompensation($company,$actor,$reference)===null);
            $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_ledger')
                ->where('entity_id',$reference)->where('event_type','synthetic_production.ledger_posted')->limit(2)->get();
            $this->require($records->count()===1 && (int)$records->first()->actor_user_id!==$actor);
            $plan=json_decode($records->first()->metadata,true,64,JSON_THROW_ON_ERROR)['plan'];
            $order=$this->qaOperation($company,$reference);
            $this->require($order!==null && $actor!==(int)$order->applied_by && $actor!==(int)$order->approved_by);
            $calendar=$plan['calendar'];
            $period=\App\Application\Accounting\LedgerPostingGuard::openPeriod($company,$calendar['yearId'],$calendar['periodId']);
            $this->require($date>=$period->starts_on && $date<=$period->ends_on);
            $events=[];$debit=0;$credit=0;$previous=null;
            // Undo in reverse source sequence; keep zero-cent evidence without empty journals.
            foreach (array_reverse($plan['events'],true) as $i=>$event) {
                $source=$this->qaOperation($company,$event['recordedExecution']['sourceReference']);
                $this->require($source!==null && $actor!==(int)$source->applied_by && $actor!==(int)$source->approved_by &&
                    $date>=$event['calendar']['proposedDate']);
                $original=$proof['events'][$i];$lines=[];
                if ($original['journalId']!==null) {
                    // Preview a new accounting action only against currently postable accounts.
                    \App\Application\Accounting\LedgerPostingGuard::journalEntries($company,$original['journalId']);
                    foreach ($event['lines'] as $l) $lines[]=['lineNo'=>$l['lineNo'],'role'=>$l['role'],'accountId'=>$l['accountId'],
                        'debitCents'=>$l['creditCents'],'creditCents'=>$l['debitCents']];
                }
                $dr=array_sum(array_column($lines,'debitCents'));$cr=array_sum(array_column($lines,'creditCents'));
                $this->require($dr===$cr && $dr===$event['creditCents'] && $cr===$event['debitCents']);
                $debit+=$dr;$credit+=$cr;
                $body=['sourceEventId'=>$event['sourceEventId'],'originalProposalId'=>$event['proposalId'],
                    'originalJournalId'=>$original['journalId'],'previousInverse'=>$previous,'lines'=>$lines,
                    'debitCents'=>$dr,'creditCents'=>$cr,'zeroCentEvent'=>$event['zeroCentEvent']];
                $previous=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));
                $events[]=$body+['inverseId'=>$previous];
            }
            $body=['companyId'=>$company,'reference'=>$reference,'originalPlanSnapshot'=>$proof['planSnapshot'],
                'yearId'=>$calendar['yearId'],'periodId'=>$calendar['periodId'],'proposedDate'=>$date,
                'events'=>$events,'lastInverse'=>$previous,'totalDebitCents'=>$debit,'totalCreditCents'=>$credit,
                'syntheticOnly'=>true,'financialInverseOnly'=>true,'stockInverseVerified'=>false,
                'postingAllowed'=>false,'stockChanged'=>false,'posted'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /**
     * Exact inverse feasibility for a single, whole-batch completion.
     * No later position change is permitted, including reservation churn.
     * The preview is not permission to execute a stock or financial reversal.
     */
    public function qaCompletedProductionStockInversePreview(int $company,int $actor,string $reference,string $date): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:');
        return $this->transaction($company,$actor,'projects.approve',function() use($company,$actor,$reference,$date) {
            $this->guard($company,$actor,'inventory.write');
            $financial=$this->qaProductionReversalPreview($company,$actor,$reference,$date);
            $order=$this->qaOperation($company,$reference);
            $this->require($order!==null && $order->status==='production_completed');
            $plan=$this->productionStored($company,$order);
            $this->require(!$this->productionStageHistory($company,$order,$plan)['hasRecords'] &&
                count($financial['events'])===1 && !$financial['events'][0]['zeroCentEvent']);
            $completion=$this->qaOperation($company,'SYN-VAL-PC-'.substr($reference,strlen('SYN-VAL-WO-')));
            $this->require($completion!==null && $completion->status==='applied');
            $p=json_decode($completion->plan,true,32,JSON_THROW_ON_ERROR);
            $this->qaStored($completion,$company,$p['input'],$completion->snapshot);
            $this->require($p['input']['reference']===$reference && $p['input']['planSnapshot']===$order->snapshot &&
                $p['outputProduct']===$plan['input']['output'] &&
                count($p['lines'])===count($plan['lines']) && $p['input']['good']>0 &&
                $p['input']['good']+$p['input']['scrap']===$plan['input']['units']);
            $positions=[];$material=0;$seen=[];
            $check=function(int $product,array $before,array $after,string $role) use($company,&$positions,&$seen) {
                $this->require(!isset($seen[$product]));
                $seen[$product]=true;
                $this->productionPiece($company,$product);
                $place=$this->location($company,$before['warehouseId'],$before['locationId']);
                $current=$this->qaPosition($company,$product,$place);
                $this->require($current['version']===$before['version']+1 &&
                    $current['quantity']===$after['quantity'] && $current['value']===$after['value'] &&
                    $current['version']<2147483646 && $this->qaReserved($company,$product,$current)===0);
                $target=StockValuation::state($before['quantity'],$before['value']);
                $this->require($target['averageCost']===$before['averageCost']);
                $positions[]=['role'=>$role,'productId'=>$product,'current'=>$current,'restored'=>$target,
                    'nextVersion'=>$current['version']+1,'quantityDelta'=>$target['quantity']-$current['quantity'],
                    'valueDelta'=>$target['value']-$current['value']];
            };
            foreach ($p['lines'] as $i=>$l) {
                $planned=$plan['lines'][$i];
                $this->require($l['product']===$planned['product'] && $l['consumed']===$planned['required'] &&
                    $l['before']['warehouseId']===$planned['position']['warehouseId'] &&
                    $l['before']['locationId']===$planned['position']['locationId']);
                $issue=StockValuation::issue($l['before']['quantity'],$l['before']['value'],$l['consumed']);
                $this->require($issue['after']===$l['after'] && $issue['issuedValue']===$l['value']);
                $material+=$l['value'];
                $check($l['product'],$l['before'],$l['after'],'material');
            }
            $output=$p['outputBefore'];
            $this->require($output['warehouseId']===$plan['input']['warehouse'] && $output['locationId']===$plan['input']['location'] &&
                $p['materialValue']===$material && $p['actualValue']===$material+
                    ($p['input']['laborCents']+$p['input']['overheadCents'])*1000000);
            $this->require(StockValuation::state($output['quantity']+$p['input']['good']*10000,
                $output['value']+$p['actualValue'])===$p['outputAfter']);
            $check($p['outputProduct'],$output,$p['outputAfter'],'finished_goods');
            $project=\App\Domain\Production\ProductionJournalProjection::project($material,
                $p['input']['laborCents'],$p['input']['overheadCents'],$p['actualValue'],$p['actualValue']);
            $totals=[];
            foreach ($financial['events'][0]['lines'] as $l) {
                $totals[$l['role']]=($totals[$l['role']]??0)+$l['debitCents']-$l['creditCents'];
            }
            foreach (['material_stock'=>$project['materialCents'],'work_in_progress'=>0,
                'finished_goods'=>-$project['receivedCents'],'labor_absorption'=>$p['input']['laborCents'],
                'overhead_absorption'=>$p['input']['overheadCents']] as $role=>$amount)
                $this->require(($totals[$role]??0)===$amount);
            $body=['companyId'=>$company,'reference'=>$reference,'completionSnapshot'=>$completion->snapshot,
                'financialInverse'=>$financial,'positions'=>$positions,'quantityScale'=>10000,'valueScale'=>100000000,
                'materialRestoredValue'=>$material,'finishedGoodsRemovedValue'=>$p['actualValue'],
                'netStockValueDelta'=>$material-$p['actualValue'],'singleCompletionOnly'=>true,
                'stockInverseFeasibilityVerified'=>true,'syntheticOnly'=>true,'stockChanged'=>false,
                'posted'=>false,'postingAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /** Exact whole-completion compensation. No production endpoint or hosted data. */
    public function qaApplyCompletedProductionCompensation(int $company,int $actor,string $reference,string $date,string $expected): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:' &&
            preg_match('/^[a-f0-9]{64}$/D',$expected)===1);
        return $this->transaction($company,$actor,'projects.approve',function() use($company,$actor,$reference,$date,$expected) {
            $this->guard($company,$actor,'ledger.post');
            $this->guard($company,$actor,'inventory.write');
            $plan=$this->qaCompletedProductionStockInversePreview($company,$actor,$reference,$date);
            $this->require(hash_equals($plan['snapshot'],$expected));
            $financial=$plan['financialInverse'];
            $number='SYN-PROD-COMP-'.substr($reference,strlen('SYN-VAL-WO-'));
            $jid=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$financial['yearId'],
                'accounting_period_id'=>$financial['periodId'],'number'=>$number,'document_ref'=>$number,
                'posting_date'=>$date,'description'=>'Synthetic production compensation journal','status'=>'posted',
                'created_by'=>$actor,'posted_by'=>$actor,'posted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            $money=static fn(int $n):string=>intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
            foreach ($financial['events'][0]['lines'] as $l) DB::table('journal_entries')->insert(['journal_id'=>$jid,
                'line_no'=>$l['lineNo'],'account_id'=>$l['accountId'],'debit'=>$money($l['debitCents']),
                'credit'=>$money($l['creditCents']),'created_at'=>now(),'updated_at'=>now()]);
            \App\Application\Accounting\LedgerPostingGuard::journalEntries($company,$jid);
            foreach ($plan['positions'] as $p) $this->qaSavePosition($company,$p['productId'],$p['current'],$p['restored']);
            DB::table('audit_logs')->insert([
                ['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'journal','entity_id'=>(string)$jid,
                    'event_type'=>'journal.posted','metadata'=>json_encode(['number'=>$number,'period_id'=>$financial['periodId']],JSON_THROW_ON_ERROR),'created_at'=>now()],
                ['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_production_compensation','entity_id'=>$reference,
                    'event_type'=>'synthetic_production.compensation_posted','metadata'=>json_encode(['plan'=>$plan,'journalId'=>$jid],JSON_THROW_ON_ERROR),'created_at'=>now()],
            ]);
            $proof=$this->qaReadProductionCompensation($company,$actor,$reference);
            $this->require($proof!==null && $proof['journalId']===$jid && $proof['planSnapshot']===$expected);
            return $proof+['qaPosted'=>true,'stockChanged'=>true,'realPostingAllowed'=>false];
        });
    }

    /** Historical compensation evidence, independently authorized, with no writes. */
    public function qaReadProductionCompensation(int $company,int $reader,string $reference): ?array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:' &&
            preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference)===1);
        return $this->transaction($company,$reader,'ledger.read',function() use($company,$reader,$reference) {
            $this->guard($company,$reader,'projects.read');
            $this->guard($company,$reader,'inventory.read');
            $number='SYN-PROD-COMP-'.substr($reference,strlen('SYN-VAL-WO-'));
            $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_compensation')
                ->where('entity_id',$reference)->limit(2)->get();
            $journals=DB::table('journals')->where('company_id',$company)->where(fn($q)=>$q
                ->where('number',$number)->orWhere('document_ref',$number))->limit(2)->get();
            if ($records->isEmpty() && $journals->isEmpty()) return null;
            $this->require($records->count()===1 && $journals->count()===1);
            $record=$records->first();$j=$journals->first();$jid=(int)$j->id;
            $m=json_decode($record->metadata,true,64,JSON_THROW_ON_ERROR);
            $p=$m['plan']??null;$actor=(int)$record->actor_user_id;
            $this->require($record->event_type==='synthetic_production.compensation_posted' &&
                ($m['journalId']??null)===$jid && is_array($p) && ($p['companyId']??null)===$company &&
                ($p['reference']??null)===$reference && is_string($p['snapshot']??null) &&
                ($p['stockInverseFeasibilityVerified']??null)===true && ($p['singleCompletionOnly']??null)===true &&
                ($p['syntheticOnly']??null)===true && ($p['posted']??null)===false &&
                ($p['stockChanged']??null)===false && ($p['postingAllowed']??null)===false);
            $body=$p;unset($body['snapshot']);
            $this->require(hash_equals($p['snapshot'],hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))));
            $original=$this->qaReadPostedProduction($company,$reader,$reference);
            $originalAudit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_ledger')
                ->where('entity_id',$reference)->where('event_type','synthetic_production.ledger_posted')->first();
            $op=json_decode($originalAudit->metadata,true,64,JSON_THROW_ON_ERROR)['plan'];
            $order=$this->qaOperation($company,$reference);
            $completion=$this->qaOperation($company,'SYN-VAL-PC-'.substr($reference,strlen('SYN-VAL-WO-')));
            $this->require($completion!==null && $completion->status==='applied' &&
                $p['completionSnapshot']===$completion->snapshot && count($original['events'])===1 &&
                $actor>0 && $actor!==(int)$originalAudit->actor_user_id &&
                $actor!==(int)$order->applied_by && $actor!==(int)$order->approved_by &&
                $actor!==(int)$completion->applied_by && $actor!==(int)$completion->approved_by);
            $cp=json_decode($completion->plan,true,32,JSON_THROW_ON_ERROR);
            $this->qaStored($completion,$company,$cp['input'],$completion->snapshot);
            $f=$p['financialInverse'];$event=$f['events'][0];$old=$op['events'][0];
            $fh=$f;unset($fh['snapshot']);
            $this->require(hash_equals($f['snapshot'],hash('sha256',json_encode($fh,JSON_THROW_ON_ERROR))) &&
                $f['companyId']===$company && $f['reference']===$reference && $f['originalPlanSnapshot']===$original['planSnapshot'] &&
                $f['yearId']===$op['calendar']['yearId'] && $f['periodId']===$op['calendar']['periodId'] &&
                count($f['events'])===1 && $event['sourceEventId']===$old['sourceEventId'] &&
                $event['originalProposalId']===$old['proposalId'] &&
                $event['originalJournalId']===$original['events'][0]['journalId'] &&
                $event['previousInverse']===null && $event['zeroCentEvent']===false &&
                $event['debitCents']===$old['creditCents'] && $event['creditCents']===$old['debitCents'] &&
                $f['totalDebitCents']===$event['debitCents'] && $f['totalCreditCents']===$event['creditCents']);
            $eh=$event;unset($eh['inverseId']);
            $this->require($event['inverseId']===$f['lastInverse'] &&
                hash_equals($event['inverseId'],hash('sha256',json_encode($eh,JSON_THROW_ON_ERROR))));
            $period=\App\Application\Accounting\LedgerPostingGuard::historicalPeriod($company,$f['yearId'],$f['periodId']);
            $this->require($j->number===$number && $j->document_ref===$number && $j->description==='Synthetic production compensation journal' &&
                $j->status==='posted' && $j->document_date===null && $j->reversal_of_id===null && $j->posted_at!==null &&
                $j->posting_date===$f['proposedDate'] && $j->posting_date>=$old['calendar']['proposedDate'] &&
                $j->posting_date>=$period->starts_on && $j->posting_date<=$period->ends_on &&
                (int)$j->fiscal_year_id===$f['yearId'] && (int)$j->accounting_period_id===$f['periodId'] &&
                (int)$j->created_by===$actor && (int)$j->posted_by===$actor &&
                !DB::table('journals')->where('reversal_of_id',$jid)->exists());
            $lines=\App\Application\Accounting\LedgerPostingGuard::historicalProductionEntries($company,$jid);
            $this->require(count($lines)===count($old['lines']) && count($lines)===count($event['lines']));
            foreach ($lines as $i=>$l) {
                $o=$old['lines'][$i];$e=$event['lines'][$i];
                $this->require($e===['lineNo'=>$o['lineNo'],'role'=>$o['role'],'accountId'=>$o['accountId'],
                    'debitCents'=>$o['creditCents'],'creditCents'=>$o['debitCents']] &&
                    (int)$l->line_no===$e['lineNo'] && (int)$l->account_id===$e['accountId'] &&
                    \App\Domain\Accounting\BalanceCalculator::toCents($l->debit)===$e['debitCents'] &&
                    \App\Domain\Accounting\BalanceCalculator::toCents($l->credit)===$e['creditCents']);
            }
            $audits=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
                ->where('entity_id',(string)$jid)->where('event_type','journal.posted')->limit(2)->get();
            $this->require($audits->count()===1 && (int)$audits->first()->actor_user_id===$actor &&
                json_decode($audits->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$number,'period_id'=>$f['periodId']]);
            $sourcePositions=[];
            foreach ($cp['lines'] as $l) $sourcePositions[]=['role'=>'material','productId'=>$l['product'],'before'=>$l['before'],'after'=>$l['after']];
            $sourcePositions[]=['role'=>'finished_goods','productId'=>$cp['outputProduct'],'before'=>$cp['outputBefore'],'after'=>$cp['outputAfter']];
            $this->require(count($sourcePositions)===count($p['positions']) && $p['quantityScale']===10000 && $p['valueScale']===100000000 &&
                $p['materialRestoredValue']===$cp['materialValue'] && $p['finishedGoodsRemovedValue']===$cp['actualValue'] &&
                $p['netStockValueDelta']===$cp['materialValue']-$cp['actualValue']);
            foreach ($sourcePositions as $i=>$sp) {
                $before=$sp['before'];$after=$sp['after'];
                // Preserve the complete canonical location identity used by qaPosition.
                $place=$this->location($company,$before['warehouseId'],$before['locationId']);
                $this->require($place['warehouseCode']===$before['warehouseCode'] &&
                    $place['locationCode']===$before['locationCode']);
                $expected=['role'=>$sp['role'],'productId'=>$sp['productId'],
                    'current'=>$place+$after+['version'=>$before['version']+1],
                    'restored'=>StockValuation::state($before['quantity'],$before['value']),
                    'nextVersion'=>$before['version']+2,'quantityDelta'=>$before['quantity']-$after['quantity'],
                    'valueDelta'=>$before['value']-$after['value']];
                $this->require($p['positions'][$i]===$expected);
                $current=$this->qaPosition($company,$sp['productId'],$place);
                $this->require($current['version']>=$expected['nextVersion'] &&
                    ($current['version']!==$expected['nextVersion'] ||
                        ($current['quantity']===$before['quantity'] && $current['value']===$before['value'])));
            }
            return ['companyId'=>$company,'reference'=>$reference,'journalId'=>$jid,'originalJournalId'=>$event['originalJournalId'],
                'sourceEventId'=>$event['sourceEventId'],'proposalId'=>$event['inverseId'],'planSnapshot'=>$p['snapshot'],
                'originalPlanSnapshot'=>$original['planSnapshot'],'fiscalYearId'=>$f['yearId'],
                'syntheticOnly'=>true,'compensated'=>true,'readOnly'=>true,'postingAllowed'=>false];
        });
    }

    /** One read-only contract for posted production and its verified compensation. */
    public function qaProductionLedgerEvidence(int $company,int $reader,string $reference): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:');
        return $this->transaction($company,$reader,'ledger.read',function() use($company,$reader,$reference) {
            $proof=$this->qaReadPostedProduction($company,$reader,$reference);
            $comp=$this->qaReadProductionCompensation($company,$reader,$reference);
            $this->require($comp===null || ($comp['originalPlanSnapshot']===$proof['planSnapshot'] &&
                $comp['fiscalYearId']===$proof['fiscalYearId']));
            $rows=[];$debit=0;$credit=0;$net=0;
            foreach ($proof['totalsByRole'] as $role=>$amount) {
                $d=$amount['debitCents'];$c=$amount['creditCents'];
                $this->require(is_int($d) && is_int($c) && $d>=0 && $c>=0);
                $cd=$comp===null?0:$c;$cc=$comp===null?0:$d;
                $rows[]=['role'=>$role,'originalDebitCents'=>$d,'originalCreditCents'=>$c,
                    'compensationDebitCents'=>$cd,'compensationCreditCents'=>$cc,'netCents'=>$d-$c+$cd-$cc];
                $debit+=$d;$credit+=$c;$net+=$d-$c+$cd-$cc;
            }
            $this->require($debit===$credit && $net===0);
            $body=['companyId'=>$company,'reference'=>$reference,'fiscalYearId'=>$proof['fiscalYearId'],
                'status'=>$comp===null?'posted':'compensated','originalPlanSnapshot'=>$proof['planSnapshot'],
                'events'=>$proof['events'],'compensation'=>$comp===null?null:[
                    'journalId'=>$comp['journalId'],'originalJournalId'=>$comp['originalJournalId'],
                    'sourceEventId'=>$comp['sourceEventId'],'proposalId'=>$comp['proposalId'],'planSnapshot'=>$comp['planSnapshot']],
                'rows'=>$rows,'originalDebitCents'=>$debit,'originalCreditCents'=>$credit,
                'compensationDebitCents'=>$comp===null?0:$credit,'compensationCreditCents'=>$comp===null?0:$debit,
                'wipCents'=>$proof['wipCents'],'syntheticOnly'=>true,'readOnly'=>true,
                'postingAllowed'=>false,'stockChanged'=>false,'actualBusinessDatesVerified'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    private function completedProductionLedger(int $company,int $actor,string $reference,array $mapping,
        int $yearId,int $periodId,string $date,string $expected,?int $reader): array
    {
        $this->qaGuard();
        $this->require(DB::connection()->getDatabaseName()===':memory:' &&
            preg_match('/^[a-f0-9]{64}$/D',$expected)===1);
        $verifyOnly=$reader!==null;
        return $this->transaction($company,$reader??$actor,$verifyOnly?'ledger.read':'projects.approve',
            function() use($company,$actor,$reference,$mapping,$yearId,$periodId,$date,$expected,$verifyOnly,$reader) {
            if (!$verifyOnly) $this->guard($company,$actor,'ledger.post');
            $plan=$this->productionMappedJournal($company,$reader??$actor,$reference,$mapping,$yearId,$periodId,$date,true,$verifyOnly);
            $order=$this->qaOperation($company,$reference);
            $this->require($order!==null && $order->status==='production_completed' &&
                $plan['recordedExecutionDatesVerified']===true && $plan['wipCents']===0 &&
                $plan['wipRoundingResidualValue']===0 && hash_equals($plan['snapshot'],$expected));
            $this->require($actor!==(int)$order->applied_by && $actor!==(int)$order->approved_by);
            $prefix='SYN-PROD-'.substr($reference,strlen('SYN-VAL-WO-')).'-';
            $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_ledger')
                ->where('entity_id',$reference)->where('event_type','synthetic_production.ledger_posted')->limit(2)->get();
            $existing=DB::table('journals')->where('company_id',$company)->where(fn($q)=>$q
                ->where('number','like',$prefix.'%')->orWhere('document_ref','like',$prefix.'%'))->limit(141)->get();
            $this->require($records->count()<=1 && $existing->count()<=140);
            $replay=$records->isNotEmpty();
            $this->require(!$verifyOnly||$replay);
            if ($replay) {
                $saved=$records->first();
                $this->require((int)$saved->actor_user_id===$actor);
                $metadata=json_decode($saved->metadata,true,64,JSON_THROW_ON_ERROR);
                $this->require(($metadata['plan']??null)===$plan && is_array($metadata['events']??null));
            } else $this->require($existing->isEmpty());
            $proof=[];$seen=[];
            $money=static fn(int $n):string=>intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
            foreach ($plan['events'] as $i=>$event) {
                $source=$this->qaOperation($company,$event['recordedExecution']['sourceReference']);
                $this->require($source!==null && $source->snapshot===$event['sourceSnapshot'] &&
                    $actor!==(int)$source->applied_by && $actor!==(int)$source->approved_by);
                $number=$prefix.($i+1);$jid=null;
                if (!$event['zeroCentEvent']) {
                    $day=$event['calendar']['proposedDate'];
                    if (!$replay) {
                        $jid=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$yearId,
                            'accounting_period_id'=>$periodId,'number'=>$number,'document_ref'=>$number,
                            'posting_date'=>$day,'description'=>'Synthetic production cost journal','status'=>'posted',
                            'created_by'=>$actor,'posted_by'=>$actor,'posted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
                        foreach ($event['lines'] as $l) DB::table('journal_entries')->insert(['journal_id'=>$jid,'line_no'=>$l['lineNo'],
                            'account_id'=>$l['accountId'],'debit'=>$money($l['debitCents']),'credit'=>$money($l['creditCents']),
                            'created_at'=>now(),'updated_at'=>now()]);
                        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'journal',
                            'entity_id'=>(string)$jid,'event_type'=>'journal.posted',
                            'metadata'=>json_encode(['number'=>$number,'period_id'=>$periodId],JSON_THROW_ON_ERROR),'created_at'=>now()]);
                    } else {
                        $matching=$existing->filter(fn($j)=>$j->number===$number);
                        $this->require($matching->count()===1);
                        $jid=(int)$matching->first()->id;
                    }
                    $j=DB::table('journals')->where('company_id',$company)->where('id',$jid)->first();
                    $this->require($j!==null && $j->number===$number && $j->document_ref===$number &&
                        $j->description==='Synthetic production cost journal' && $j->posting_date===$day &&
                        $j->document_date===null && (int)$j->fiscal_year_id===$yearId && (int)$j->accounting_period_id===$periodId &&
                        $j->status==='posted' && $j->posted_at!==null && $j->reversal_of_id===null &&
                        (int)$j->created_by===$actor && (int)$j->posted_by===$actor &&
                        !DB::table('journals')->where('reversal_of_id',$jid)->exists());
                    $lines=$verifyOnly?
                        \App\Application\Accounting\LedgerPostingGuard::historicalProductionEntries($company,$jid):
                        \App\Application\Accounting\LedgerPostingGuard::journalEntries($company,$jid);
                    $this->require(count($lines)===count($event['lines']));
                    foreach ($lines as $k=>$l) {
                        $e=$event['lines'][$k];
                        $this->require((int)$l->line_no===$e['lineNo'] && (int)$l->account_id===$e['accountId'] &&
                            \App\Domain\Accounting\BalanceCalculator::toCents($l->debit)===$e['debitCents'] &&
                            \App\Domain\Accounting\BalanceCalculator::toCents($l->credit)===$e['creditCents'] &&
                            $l->cost_center_id===null && $l->tax_code_id===null && $l->counterparty_ref===null &&
                            $l->open_item_ref===null && $l->description===null && ($l->partner_id??null)===null);
                    }
                    $audits=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
                        ->where('entity_id',(string)$jid)->where('event_type','journal.posted')->limit(2)->get();
                    $this->require($audits->count()===1 && (int)$audits->first()->actor_user_id===$actor &&
                        json_decode($audits->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$number,'period_id'=>$periodId]);
                    $seen[]=$jid;
                } else $this->require($event['lines']===[] && $event['debitCents']===0 && $event['creditCents']===0);
                $proof[]=['sourceEventId'=>$event['sourceEventId'],'proposalId'=>$event['proposalId'],'journalId'=>$jid];
            }
            $this->require($seen!==[]);
            if ($replay) $this->require(count($seen)===$existing->count() && $metadata['events']===$proof);
            else DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,
                'entity_type'=>'synthetic_production_ledger','entity_id'=>$reference,'event_type'=>'synthetic_production.ledger_posted',
                'metadata'=>json_encode(['plan'=>$plan,'events'=>$proof],JSON_THROW_ON_ERROR),'created_at'=>now()]);
            return ['companyId'=>$company,'reference'=>$reference,'planSnapshot'=>$expected,'events'=>$proof,
                'totalsByRole'=>$plan['totalsByRole'],'wipCents'=>0,'syntheticOnly'=>true,'qaPosted'=>true,
                'realPostingAllowed'=>false,'replayed'=>$replay];
        });
    }

    private function qaProductionJournalView(int $company,int $actor,string $reference,bool $includeEvents,bool $historical=false): array
    {
        $this->qaGuard();
        $this->require((bool)preg_match('/^SYN-VAL-WO-[0-9]{1,12}$/D',$reference));
        return $this->transaction($company,$actor,'projects.read',function() use($company,$actor,$reference,$includeEvents,$historical) {
            $this->guard($company,$actor,'inventory.read');
            $this->guard($company,$actor,$historical?'ledger.read':\App\Domain\Identity\Permission::LedgerPost->value);
            $row=$this->qaOperation($company,$reference);
            $this->require($row!==null && in_array($row->status,['production_reserved','production_receiving','production_completed'],true));
            $plan=$this->productionStored($company,$row);
            $history=$this->productionStageHistory($company,$row,$plan);
            $completion=$this->qaOperation($company,'SYN-VAL-PC-'.substr($reference,strlen('SYN-VAL-WO-')));
            $labor=0;$overhead=0;$material=$history['material'];$total=$history['value'];$received=0;$sources=[];$eventSources=[];
            if ($completion && $completion->status==='applied') {
                $this->require($row->status==='production_completed' && !$history['hasRecords'] && $completion->applied_by!==null);
                $p=json_decode($completion->plan,true,32,JSON_THROW_ON_ERROR);$i=$p['input'];
                $this->qaStored($completion,$company,$i,$completion->snapshot);
                $this->require($i['reference']===$reference && $i['planSnapshot']===$row->snapshot);
                $material=$p['materialValue'];$total=$p['actualValue'];$received=$total;
                $labor=$i['laborCents'];$overhead=$i['overheadCents'];$sources[]=$completion->snapshot;
                $eventSources[]=['reference'=>$completion->reference,'snapshot'=>$completion->snapshot,'kind'=>'completion',
                    'materialValue'=>$material,'laborCents'=>$labor,'overheadCents'=>$overhead,'totalValue'=>$total,'receivedValue'=>$total];
            } else {
                $this->require($completion===null || ($completion->status==='approved' && !$history['hasRecords'] &&
                    $row->status==='production_reserved'));
                foreach ($history['applied'] as $stage) {
                    $p=json_decode($stage->plan,true,32,JSON_THROW_ON_ERROR);
                    $labor+=$p['input']['laborCents'];$overhead+=$p['input']['overheadCents'];$sources[]=$stage->snapshot;
                    $eventSources[]=['reference'=>$stage->reference,'snapshot'=>$stage->snapshot,'kind'=>'stage',
                        'materialValue'=>$p['materialValue'],'laborCents'=>$p['input']['laborCents'],'overheadCents'=>$p['input']['overheadCents'],
                        'totalValue'=>$p['stageValue'],'receivedValue'=>$p['final'] && !($p['deferredOutput']??false)?$p['cumulativeValue']:0];
                }
                $deferred=$this->deferredOutput($company,$row,$plan,$history);
                if ($deferred!==null) {
                    $receipts=$this->outputReceiptHistory($company,$row,$deferred);
                    $received=$receipts['value'];
                    foreach ($receipts['records'] as $receipt) {
                        $sources[]=$receipt->snapshot;
                        $rp=json_decode($receipt->plan,true,32,JSON_THROW_ON_ERROR);
                        $eventSources[]=['reference'=>$receipt->reference,'snapshot'=>$receipt->snapshot,'kind'=>'receipt',
                            'materialValue'=>0,'laborCents'=>0,'overheadCents'=>0,'totalValue'=>0,'receivedValue'=>$rp['allocation']['receiptValue']];
                    }
                } elseif ($row->status==='production_completed') {
                    $this->require($history['good']>0 && $history['good']+$history['scrap']===$plan['input']['units']);
                    $received=$total;
                } else $this->require($row->status==='production_reserved');
            }
            $body=['companyId'=>$company,'reference'=>$reference,'orderSnapshot'=>$row->snapshot,'status'=>$row->status,
                'sourceSnapshots'=>$sources,'projection'=>\App\Domain\Production\ProductionJournalProjection::project(
                    $material,$labor,$overhead,$total,$received),'accountMappingVerified'=>false,'posted'=>false];
            if ($includeEvents) {
                $events=\App\Domain\Production\ProductionJournalEvents::project($company,$reference,$row->snapshot,$eventSources);
                $this->require($events['projection']===$body['projection']);
                $body['events']=$events['events'];$body['lastEvent']=$events['lastEvent'];
            }
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    public function qaReadPosition(int $company,int $actor,int $product,int $warehouse,int $location): array
    {
        $this->qaGuard();
        return $this->transaction($company,$actor,'inventory.read',function() use($company,$product,$warehouse,$location) {
            $this->product($company,$product);
            return ['companyId'=>$company,'productId'=>$product,'syntheticOnly'=>true]+
                $this->qaPosition($company,$product,$this->location($company,$warehouse,$location));
        });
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

    /** Read previously applied, source-bound purchase batches without moving stock. */
    public function qaPurchaseReceiptEvidence(int $company,int $actor,int $orderId): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed());
        return $this->transaction($company,$actor,'inventory.read',function() use($company,$actor,$orderId) {
            $source=app(SyntheticCommercialDocumentChain::class)->inventoryBatchSourceProof($company,$actor,'purchase_order',$orderId);
            $this->require(!$this->qaOperation($company,'SYN-VAL-PO-'.$orderId));
            $prefix='SYN-VAL-BP-'.$orderId.'-';
            $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')
                ->orderBy('id')->limit(101)->get();
            $this->require($rows->count()<=100);
            $received=array_fill(0,count($source['items']),0);$mapping=null;$batches=[];
            foreach ($rows as $row) {
                $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
                $input=$p['input']??null;
                $this->require(is_array($input) && ($input['reference']??null)===$row->reference &&
                    preg_match('/^'.preg_quote($prefix,'/').'[0-9]{1,12}$/D',$row->reference)===1);
                $this->qaStored($row,$company,$input,$row->snapshot);
                // Only applied batches contribute. Pending/cancelled history requires separate review.
                $this->require($row->status==='applied' && $row->applied_by!==null &&
                    ($input['source']??null)===$source && ($p['previouslyReceived']??null)===$received &&
                    is_array($input['mapping']??null) && array_is_list($input['mapping']) &&
                    count($input['mapping'])===count($received) && is_array($input['quantities']??null) &&
                    array_is_list($input['quantities']) && count($input['quantities'])===count($received));
                $mapping??=$input['mapping'];$this->require($mapping===$input['mapping']);
                $remaining=[];$lineNo=0;$seen=[];$any=false;
                foreach ($input['quantities'] as $i=>$q) {
                    $item=$source['items'][$i];$m=$mapping[$i];
                    $this->require(is_int($q) && $q>=0 && $q+$received[$i]<=$item['quantity'] &&
                        is_array($m) && count($m)===3 && is_int($m['product']??null) &&
                        is_int($m['warehouse']??null) && is_int($m['location']??null) && !isset($seen[$m['product']]));
                    $seen[$m['product']]=true;$this->productionPiece($company,$m['product']);
                    $this->location($company,$m['warehouse'],$m['location']);
                    $received[$i]+=$q;$remaining[]=$item['quantity']-$received[$i];
                    if ($q===0) continue;
                    $any=true;$line=$p['lines'][$lineNo++]??null;
                    $this->require(is_array($line) && ($line['lineNo']??null)===$i+1 &&
                        ($line['product']??null)===$m['product'] && is_array($line['before']??null) &&
                        is_array($line['after']??null) && ($line['movementValue']??null)===$q*$item['unitCents']*1000000);
                    $before=$line['before'];$after=$line['after'];
                    $this->require(($before['warehouseId']??null)===$m['warehouse'] && ($before['locationId']??null)===$m['location'] &&
                        ($after['quantity']??null)===($before['quantity']??-1)+$q*10000 &&
                        ($after['value']??null)===($before['value']??-1)+$line['movementValue']);
                }
                $this->require($any && $lineNo===count($p['lines']) && ($p['remaining']??null)===$remaining);
                $batches[]=['reference'=>$row->reference,'snapshot'=>$row->snapshot,'quantities'=>$input['quantities']];
            }
            $body=['companyId'=>$company,'orderId'=>$orderId,'source'=>$source,'received'=>$received,
                'remaining'=>array_map(fn($i,$q)=>$i['quantity']-$q,$source['items'],$received),
                'batches'=>$batches,'syntheticOnly'=>true,'stockChanged'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    private function returnSource(int $company,int $actor,int $eventId,bool $write): array
    {
        $proof=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class)
            ->adjustmentDocumentProof($company,$actor,$eventId,$write);
        $this->require($proof['adjustmentKind']==='return' && $proof['sourceKind']==='issued_invoice');
        $linked=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class)
            ->returnDeliveryProof($company,$actor,$proof['sourceId']);
        $id=$linked['delivery']['deliveryNoteId'];
        $source=app(SyntheticCommercialDocumentChain::class)->inventoryBatchSourceProof($company,$actor,'delivery_note',$id);
        $this->require($source['items']===$linked['invoice']['items'] &&
            $source['sourceFingerprint']===$linked['delivery']['sourceFingerprint'] && !$this->qaOperation($company,'SYN-VAL-DN-'.$id));
        $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like','SYN-VAL-BD-'.$id.'-%')
            ->limit(2)->get();
        $this->require($rows->count()===1);
        $row=$rows->first();$p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $in=$p['input']??null;$n=count($source['items']);
        $this->require($row->status==='applied' && $row->applied_by!==null && is_array($in) &&
            $in['reference']===$row->reference && $in['source']===$source &&
            preg_match('/^SYN-VAL-BD-'.$id.'-[0-9]{1,12}$/D',$row->reference)===1 &&
            $in['quantities']===array_column($source['items'],'quantity') &&
            $p['previouslyReceived']===array_fill(0,$n,0) && $p['remaining']===array_fill(0,$n,0) &&
            array_is_list($in['mapping']) && count($in['mapping'])===$n && count($p['lines'])===$n);
        $this->qaStored($row,$company,$in,$row->snapshot);
        $this->require($p['syntheticOnly']===true && $p['stockChanged']===false && $p['posted']===false);
        if ($p['requiresApproval']) $this->require($row->approved_by!==null);
        $quantities=array_fill(0,$n,0);$seen=[];$original=[];
        foreach ($proof['lines'] as $line) {
            $i=$line['lineNo']-1;
            $this->require(isset($source['items'][$i]) && $quantities[$i]===0 && is_int($line['quantity']) &&
                $line['quantity']>0 && $line['quantity']<=$source['items'][$i]['quantity']);
            $quantities[$i]=$line['quantity'];
        }
        foreach ($in['mapping'] as $i=>$map) {
            $this->require(is_array($map) && count($map)===3 && is_int($map['product']??null) &&
                is_int($map['warehouse']??null) && is_int($map['location']??null) && !isset($seen[$map['product']]));
            $seen[$map['product']]=true;$this->productionPiece($company,$map['product']);
            $place=$this->location($company,$map['warehouse'],$map['location']);
            $l=$p['lines'][$i];$before=$l['before'];$q=$in['quantities'][$i]*10000;
            $movement=StockValuation::issue($before['quantity'],$before['value'],$q);
            $this->require($l['lineNo']===$i+1 && $l['product']===$map['product'] &&
                $before['warehouseId']===$place['warehouseId'] && $before['locationId']===$place['locationId'] &&
                $l['after']===$movement['after'] && $l['movementValue']===$movement['issuedValue']);
            $original[]=['lineNo'=>$i+1,'mapping'=>$map,'issuedUnits'=>$q,'issuedValue'=>$movement['issuedValue']];
        }
        return ['eventId'=>$eventId,'invoiceId'=>$proof['sourceId'],'deliveryId'=>$id,'date'=>$proof['date'],
            'adjustmentFingerprint'=>$proof['sourceFingerprint'],'deliveryFingerprint'=>$source['sourceFingerprint'],
            'issueSnapshot'=>$row->snapshot,'quantities'=>$quantities,'original'=>$original];
    }

    /** Restore exact original issued value, not current selling price or average cost. */
    private function returnMovement(array $original,int $previous,int $quantity): int
    {
        $total=$original['issuedUnits'];$value=$original['issuedValue'];
        $this->require($previous>=0 && $quantity>=0 && ($previous+$quantity)*10000<=$total);
        $old=$previous===0?0:StockValuation::issue($total,$value,$previous*10000)['issuedValue'];
        $new=$previous+$quantity===0?0:StockValuation::issue($total,$value,($previous+$quantity)*10000)['issuedValue'];
        return $new-$old;
    }

    /** Explicit synthetic return receipt into the original applied delivery locations only. */
    public function qaReturnReceipt(int $company,int $actor,int $eventId,string $action='preview',?string $expected=null,bool $historical=false): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $eventId>0 &&
            in_array($action,['preview','approve','apply'],true) &&
            ($action==='preview'?$expected===null:is_string($expected) && preg_match('/^[a-f0-9]{64}$/D',$expected)===1) &&
            (!$historical||$action==='preview'));
        $permission=match($action) {'preview'=>'inventory.read','approve'=>'inventory.approve','apply'=>'inventory.write'};
        return $this->transaction($company,$actor,$permission,function() use($company,$actor,$eventId,$action,$expected,$historical) {
            $source=$this->returnSource($company,$actor,$eventId,$action==='apply');
            $prefix='SYN-VAL-RET-'.$source['deliveryId'].'-';$reference=$prefix.$eventId;
            // Preserve the original applied evidence, but do not allow replay or another receipt after compensation.
            $compensated=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_stock_return_compensation')
                ->where('entity_id',(string)$source['deliveryId'])->where('event_type','synthetic_inventory.return_compensated')->exists();
            $this->require(!$compensated||$historical);

            $input=['reference'=>$reference,'source'=>$source];
            $previous=array_fill(0,count($source['original']),0);$history=[];$old=null;$lastDate=null;
            $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like',$prefix.'%')
                ->orderBy('id')->limit(101)->get();
            $this->require($rows->count()<=100);
            foreach ($rows as $row) {
                $saved=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
                $si=$saved['input']??null;$sid=$si['source']['eventId']??null;
                $this->require(is_int($sid) && $sid>0 && $row->reference===$prefix.$sid &&
                    ($si['source']??null)===$this->returnSource($company,$actor,$sid,false) &&
                    $si['source']['invoiceId']===$source['invoiceId'] && $si['source']['issueSnapshot']===$source['issueSnapshot']);
                $this->qaStored($row,$company,$si,$row->snapshot);
                $this->require($saved['previousQuantities']===$previous && $saved['priorSnapshots']===$history);
                if ($row->status==='approved') {
                    $this->require($sid===$eventId && $old===null && $row->applied_by===null && $row->approved_by!==null);
                    $old=$row;continue;
                }
                $this->require($row->status==='applied' && $row->applied_by!==null &&
                    ($lastDate===null||$si['source']['date']>=$lastDate));
                $k=0;
                foreach ($si['source']['quantities'] as $i=>$q) {
                    $orig=$source['original'][$i];$v=$this->returnMovement($orig,$previous[$i],$q);
                    $previous[$i]+=$q;
                    if (!$q) continue;
                    $line=$saved['lines'][$k++];$before=$line['before'];
                    $this->require($line['lineNo']===$i+1 && $line['product']===$orig['mapping']['product'] &&
                        $before['warehouseId']===$orig['mapping']['warehouse'] && $before['locationId']===$orig['mapping']['location'] &&
                        $line['quantity']===$q && $line['movementValue']===$v &&
                        $line['after']===StockValuation::state($before['quantity']+$q*10000,$before['value']+$v));
                }
                $this->require($k===count($saved['lines']) && $saved['cumulativeQuantities']===$previous);
                $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_valuation_qa')
                    ->where('entity_id',$row->reference)->where('event_type','synthetic_inventory.return_applied')->limit(2)->get();
                $this->require($events->count()===1 && (int)$events->first()->actor_user_id===(int)$row->applied_by &&
                    json_decode($events->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['snapshot'=>$row->snapshot]);
                if ($sid===$eventId) {
                    $this->require($action==='preview'||($action==='apply' && (int)$row->applied_by===$actor &&
                        hash_equals($row->snapshot,$expected)));
                    return $saved+['status'=>'applied','qaLedgerChanged'=>false,'replayed'=>true];
                }
                $history[]=$row->snapshot;$lastDate=$si['source']['date'];
            }
            $this->require(($old!==null||$rows->count()<100) && ($lastDate===null||$source['date']>=$lastDate));
            $lines=[];$cumulative=$previous;
            foreach ($source['quantities'] as $i=>$q) {
                $orig=$source['original'][$i];$v=$this->returnMovement($orig,$previous[$i],$q);
                $cumulative[$i]+=$q;
                if (!$q) continue;
                $map=$orig['mapping'];$before=$this->qaPosition($company,$map['product'],$this->location($company,$map['warehouse'],$map['location']));
                $after=StockValuation::state($before['quantity']+$q*10000,$before['value']+$v);
                $lines[]=['lineNo'=>$i+1,'product'=>$map['product'],'quantity'=>$q,'before'=>$before,'after'=>$after,'movementValue'=>$v];
            }
            $this->require($lines!==[]);
            $policy=DocumentApprovalPolicy::forCompany($company);
            $plan=['companyId'=>$company,'input'=>$input,'lines'=>$lines,'previousQuantities'=>$previous,
                'cumulativeQuantities'=>$cumulative,'priorSnapshots'=>$history,'policy'=>$policy,'documentType'=>'receipt_note',
                'requiresApproval'=>DocumentApprovalPolicy::requiresApproval('receipt_note',$policy['defaultMode'],$policy['overrides']),
                'syntheticOnly'=>true,'stockChanged'=>false,'posted'=>false];
            $plan['snapshot']=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
            if ($old) $this->require($this->qaStored($old,$company,$input,$plan['snapshot'])===$plan);
            if ($action==='preview') return $plan+['status'=>$old?'approved':'preview','qaLedgerChanged'=>false,'replayed'=>false];
            $this->require(hash_equals($plan['snapshot'],$expected));
            $record=['company_id'=>$company,'reference'=>$reference,'snapshot'=>$expected,
                'plan'=>json_encode($plan,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()];
            if ($action==='approve') {
                $this->require($plan['requiresApproval'] && $old===null);
                DB::table('qa_valuation_operations')->insert($record+['status'=>'approved','approved_by'=>$actor]);
                return $plan+['status'=>'approved','qaLedgerChanged'=>false,'replayed'=>false];
            }
            if ($plan['requiresApproval']) {
                $this->require($old!==null && (int)$old->approved_by!==$actor);
                $this->guard($company,(int)$old->approved_by,'inventory.approve');
                $this->require($this->returnSource($company,(int)$old->approved_by,$eventId,false)===$source);
            } else $this->require($old===null);
            foreach ($lines as $l) $this->qaSavePosition($company,$l['product'],$l['before'],$l['after']);
            if ($old) $this->require(DB::table('qa_valuation_operations')->where('id',$old->id)->where('status','approved')
                ->update(['status'=>'applied','applied_by'=>$actor,'updated_at'=>now()])===1);
            else DB::table('qa_valuation_operations')->insert($record+['status'=>'applied','applied_by'=>$actor]);
            $this->qaAudit($company,$actor,$reference,'synthetic_inventory.return_applied',$expected);
            return $plan+['status'=>'applied','qaLedgerChanged'=>true,'replayed'=>false];
        });
    }

    /** Deterministic inverse of a single original applied return; never recost or use another location. */
    public function qaReturnCompensationPlan(int $company,int $actor,int $eventId,bool $current=true): array
    {
        $this->qaGuard();
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed());
        return $this->transaction($company,$actor,'inventory.read',function() use($company,$actor,$eventId,$current) {
            $p=$this->qaReturnReceipt($company,$actor,$eventId,'preview',null,!$current);
            $this->require($p['status']==='applied');
            $delivery=$p['input']['source']['deliveryId'];
            $rows=DB::table('qa_valuation_operations')->where('company_id',$company)->where('reference','like','SYN-VAL-RET-'.$delivery.'-%')->limit(2)->get();
            $this->require($rows->count()===1 && $rows->first()->reference===$p['input']['reference']);
            $original=$rows->first();
            $lines=[];
            foreach ($p['lines'] as $line) {
                $b=$line['before'];$place=$this->location($company,$b['warehouseId'],$b['locationId']);
                $before=$place+$line['after']+['version'=>$b['version']+1];
                $after=StockValuation::state($b['quantity'],$b['value']);
                $this->require($before['quantity']-$line['quantity']*10000===$after['quantity'] &&
                    $before['value']-$line['movementValue']===$after['value']);
                if ($current) $this->require($this->qaPosition($company,$line['product'],$place)===$before);
                $lines[]=['product'=>$line['product'],'quantity'=>$line['quantity'],'movementValue'=>$line['movementValue'],
                    'before'=>$before,'after'=>$after];
            }
            $body=['companyId'=>$company,'eventId'=>$eventId,'deliveryId'=>$delivery,'returnSnapshot'=>$p['snapshot'],
                'originalAppliedBy'=>(int)$original->applied_by,'originalApprovedBy'=>$original->approved_by===null?null:(int)$original->approved_by,
                'lines'=>$lines,'syntheticOnly'=>true,'stockChanged'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /** Called within the financial compensation transaction after posting and recording its exact stock plan. */
    public function qaApplyReturnCompensation(int $company,int $actor,int $eventId,int $journalId,array $expected): void
    {
        $this->qaGuard();
        $this->transaction($company,$actor,'inventory.write',function() use($company,$actor,$eventId,$journalId,$expected) {
            $this->guard($company,$actor,'inventory.approve');
            $plan=$this->qaReturnCompensationPlan($company,$actor,$eventId);
            $this->require($plan===$expected && $actor!==$plan['originalAppliedBy'] && $actor!==$plan['originalApprovedBy']);
            $j=DB::table('journals')->where('company_id',$company)->where('id',$journalId)->first();
            $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_correction_compensation')
                ->where('entity_id',(string)$eventId)->where('event_type','synthetic_adjustment.compensation_posted')->limit(2)->get();
            $this->require($j!==null && $j->status==='posted' && $j->number==='SYN-COR-REV-'.$eventId &&
                (int)$j->posted_by===$actor && $rows->count()===1 && (int)$rows->first()->actor_user_id===$actor);
            $meta=json_decode($rows->first()->metadata,true,32,JSON_THROW_ON_ERROR);
            $this->require(($meta['plan']['stock']??null)===$plan && ($meta['journalId']??null)===$journalId);
            foreach ($plan['lines'] as $line) $this->qaSavePosition($company,$line['product'],$line['before'],$line['after']);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_stock_return_compensation',
                'entity_id'=>(string)$plan['deliveryId'],'event_type'=>'synthetic_inventory.return_compensated',
                'metadata'=>json_encode(['eventId'=>$eventId,'journalId'=>$journalId,'snapshot'=>$plan['snapshot']],JSON_THROW_ON_ERROR),'created_at'=>now()]);
        });
    }
}
