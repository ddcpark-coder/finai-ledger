<?php
namespace App\Application\Inventory;

use Illuminate\Support\Facades\DB;

/**
 * Bounded, isolated QA tracked-stock vertical. Uses existing physical quantity
 * commands; append-only trace events bind each leg to the actual movement and
 * its audit. No hosted schema, public route, valuation or financial posting.
 */
final class SyntheticTrackedInventory
{
    public function __construct(private PostInventoryMovement $movements) {}

    private function need(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Tracked stock evidence refused.');
    }
    private function hash(array $v): string
    {
        return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR));
    }
    private function access(int $company,int $actor,int $product,string $permission): void
    {
        $this->need(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_warehouse_transfer_enabled',false) &&
            config('finai.synthetic_persistent_valuation_enabled',false));
        $this->need(DB::table('companies')->where('id',$company)->where('active',true)
            ->where('name','like','Synthetic trace %')->lockForUpdate()->first()!==null);
        $this->need(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
            ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
            ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
            ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
        $item=DB::table('products')->where('company_id',$company)->where('id',$product)->where('active',true)
            ->where('track_inventory',true)->first();
        $this->need($item!==null && preg_match('/^SYN-STOCK-[0-9]{1,12}$/D',$item->sku)===1);
    }
    private function place(int $company,?array $p): ?array
    {
        if ($p===null) return null;
        $this->need(array_keys($p)===['warehouseId','locationId'] && is_int($p['warehouseId']) &&
            is_int($p['locationId']) && min($p)>0);
        $this->need(DB::table('warehouses')->where('id',$p['warehouseId'])->where('company_id',$company)
            ->where('active',true)->exists() &&
            DB::table('warehouse_locations')->where('id',$p['locationId'])->where('warehouse_id',$p['warehouseId'])
                ->where('active',true)->exists());
        return $p;
    }
    private function key(array $p): string {return $p['warehouseId'].':'.$p['locationId'];}
    private function prefix(int $product): string {return 'SYN-TRACE-'.$product.'-';}

    /** Derive exact stock legs from a canonical action and the previous trace state. */
    private function derive(int $company,array $input,array &$state,array &$kinds,array &$seenSerial): array
    {
        $this->need(array_keys($input)===['kind','tracking','code','quantityUnits','from','to'] &&
            in_array($input['kind'],['receipt','issue','transfer','count'],true) &&
            in_array($input['tracking'],['lot','serial'],true) && is_string($input['code']) &&
            preg_match('/^SYN-[A-Z0-9-]{1,40}$/D',$input['code'])===1 &&
            is_int($input['quantityUnits']) && $input['quantityUnits']>=0 && $input['quantityUnits']<=1000000000);
        $kind=$input['kind'];$tracking=$input['tracking'];$code=$input['code'];$n=$input['quantityUnits'];
        $from=$this->place($company,$input['from']);$to=$this->place($company,$input['to']);
        $this->need(($kind==='receipt' && $from===null && $to!==null) ||
            (in_array($kind,['issue','count'],true) && $from!==null && $to===null) ||
            ($kind==='transfer' && $from!==null && $to!==null && $from!==$to));
        $this->need($kind==='count' || $n>0);
        $this->need(!isset($kinds[$code]) || $kinds[$code]===$tracking);
        if ($kind!=='receipt') $this->need(isset($kinds[$code]));
        $kinds[$code]=$tracking;
        if ($tracking==='serial') {
            $this->need($kind==='count'?in_array($n,[0,10000],true):$n===10000);
            if ($kind==='receipt') {$this->need(!isset($seenSerial[$code]));$seenSerial[$code]=true;}
        }
        $legs=[];
        $add=function(array $p,int $delta,string $type) use(&$state,&$legs,$code,$tracking) {
            $key=$this->key($p);$old=$state[$code][$key]??0;$next=$old+$delta;
            $this->need($next>=0 && $next<=1000000000 && ($tracking!=='serial'||$next<=10000));
            $state[$code][$key]=$next;
            if ($delta!==0) $legs[]=['place'=>$p,'units'=>$delta,'type'=>$type];
        };
        if ($kind==='receipt') $add($to,$n,'receipt');
        elseif ($kind==='issue') $add($from,-$n,'issue');
        elseif ($kind==='transfer') {$add($from,-$n,'transfer_out');$add($to,$n,'transfer_in');}
        else {
            $old=$state[$code][$this->key($from)]??0;
            // Do not invent a serial by counting it at a different location.
            $this->need($tracking!=='serial'||$n<=$old);
            $add($from,$n-$old,'stock_count_adjustment');
        }
        if ($tracking==='serial') $this->need(array_sum($state[$code])<=10000);
        return $legs;
    }

    private function history(int $company,int $product): array
    {
        $state=[];$kinds=[];$serial=[];$seen=[];$last=null;$events=[];$ids=[];
        $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_stock_trace')
            ->where('entity_id','like',$this->prefix($product).'%')->orderBy('id')->limit(201)->get();
        $this->need($records->count()<=200);
        foreach ($records as $r) {
            $b=json_decode($r->metadata,true,32,JSON_THROW_ON_ERROR);
            $this->need(is_array($b) && is_string($b['snapshot']??null));
            $snapshot=$b['snapshot'];unset($b['snapshot']);
            $this->need(hash_equals($snapshot,$this->hash($b)) && $r->event_type==='inventory.trace_posted' &&
                $b['companyId']===$company && $b['productId']===$product && $b['previous']===$last &&
                $r->entity_id===$this->prefix($product).$b['reference'] &&
                preg_match('/^[A-Z0-9-]{1,40}$/D',$b['reference'])===1 && !isset($seen[$b['reference']]) &&
                $b['actorId']===(int)$r->actor_user_id && DB::table('users')->where('id',$r->actor_user_id)->exists());
            $legs=$this->derive($company,$b['input'],$state,$kinds,$serial);
            $this->need($b['legs']===$legs && count($legs)===count($b['movementIds']));
            foreach ($legs as $i=>$leg) {
                $id=$b['movementIds'][$i];$this->need(is_int($id) && $id>0 && !isset($ids[$id]));
                $m=DB::table('inventory_movements')->where('id',$id)->first();$place=$leg['place'];
                $this->need($m!==null && (int)$m->company_id===$company && (int)$m->product_id===$product &&
                    (int)$m->warehouse_id===$place['warehouseId'] && (int)$m->warehouse_location_id===$place['locationId'] &&
                    $m->movement_type===$leg['type'] && StockCountQuantity::units(abs((float)$m->quantity))===abs($leg['units']) &&
                    (($m->quantity>0)===($leg['units']>0)) && $m->source_type==='synthetic_stock_trace' &&
                    (int)$m->source_id===(int)$r->id && $m->reference===$r->entity_id &&
                    (int)$m->created_by===$b['actorId'] && $m->unit_cost===null);
                $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','inventory_movement')
                    ->where('entity_id',(string)$id)->where('event_type','inventory.movement_posted')->limit(2)->get();
                $this->need($audit->count()===1 && (int)$audit->first()->actor_user_id===$b['actorId']);
                $am=json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR);
                $this->need($am['movement_type']===$leg['type'] && $am['product_id']===$product &&
                    $am['warehouse_id']===$place['warehouseId'] && $am['location_id']===$place['locationId'] &&
                    $am['source_type']==='synthetic_stock_trace' && $am['source_id']===(int)$r->id &&
                    StockCountQuantity::units(abs((float)$am['quantity']))===abs($leg['units']) &&
                    (($am['quantity']>0)===($leg['units']>0)));
                $ids[$id]=true;
            }
            $seen[$b['reference']]=true;$last=$snapshot;$events[]=$b+['snapshot'=>$snapshot];
        }
        // No untracked movement or hidden pre-existing stock can be accepted.
        $all=DB::table('inventory_movements')->where('product_id',$product)->limit(401)->get();
        $this->need($all->count()===count($ids));
        foreach ($all as $m) $this->need(isset($ids[(int)$m->id]));
        $aggregate=[];
        foreach ($state as $positions) foreach ($positions as $key=>$units) $aggregate[$key]=($aggregate[$key]??0)+$units;
        $balances=DB::table('inventory_balances')->where('product_id',$product)->limit(1001)->get();
        $this->need($balances->count()<=1000);
        foreach ($balances as $b) {
            $this->need((int)$b->company_id===$company);
            $place=$this->place($company,['warehouseId'=>(int)$b->warehouse_id,'locationId'=>(int)$b->warehouse_location_id]);
            $key=$this->key($place);$n=StockCountQuantity::units($b->on_hand);
            $this->need($n===($aggregate[$key]??0) && StockCountQuantity::units($b->available)===$n &&
                StockCountQuantity::units($b->reserved)===0 && StockCountQuantity::units($b->incoming)===0);
            unset($aggregate[$key]);
        }
        $this->need(array_sum($aggregate)===0);
        return ['state'=>$state,'kinds'=>$kinds,'serial'=>$serial,'last'=>$last,'events'=>$events,'seen'=>$seen];
    }

    public function review(int $company,int $actor,int $product): array
    {
        return DB::transaction(function() use($company,$actor,$product) {
            $this->access($company,$actor,$product,'inventory.read');
            $h=$this->history($company,$product);
            $body=['companyId'=>$company,'productId'=>$product,'quantityScale'=>10000,
                'positions'=>$h['state'],'tracking'=>$h['kinds'],'events'=>$h['events'],'lastEvent'=>$h['last'],
                'syntheticOnly'=>true,'readOnly'=>true,'valuationVerified'=>false,'postingAllowed'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    /** Preview and apply are distinct; a stale history or repeated reference is refused. */
    public function execute(int $company,int $actor,int $product,string $reference,array $input,string $action='preview',?string $expected=null): array
    {
        $this->need(preg_match('/^[A-Z0-9-]{1,40}$/D',$reference)===1 &&
            in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$actor,$product,$reference,$input,$action,$expected) {
            $this->access($company,$actor,$product,'inventory.write');
            $h=$this->history($company,$product);
            $this->need(count($h['events'])<200 && !isset($h['seen'][$reference]));
            $legs=$this->derive($company,$input,$h['state'],$h['kinds'],$h['serial']);
            $plan=['companyId'=>$company,'productId'=>$product,'actorId'=>$actor,'reference'=>$reference,
                'previous'=>$h['last'],'input'=>$input,'legs'=>$legs];
            $hash=$this->hash($plan);
            if ($action==='preview') return $plan+['snapshot'=>$hash,'syntheticOnly'=>true,'applied'=>false];
            $this->need(hash_equals($hash,$expected));
            $entity=$this->prefix($product).$reference;
            $event=DB::table('audit_logs')->insertGetId(['company_id'=>$company,'actor_user_id'=>$actor,
                'entity_type'=>'synthetic_stock_trace','entity_id'=>$entity,'event_type'=>'inventory.trace_posted',
                'metadata'=>'{}','created_at'=>now()]);
            $ids=[];
            foreach ($legs as $l) $ids[]=$this->movements->execute($company,$product,$l['place']['warehouseId'],$l['place']['locationId'],
                $l['type'],$l['units']/10000,'synthetic_stock_trace',$event,$actor,null,$entity);
            $body=$plan+['movementIds'=>$ids];$body+=['snapshot'=>$this->hash($body)];
            DB::table('audit_logs')->where('id',$event)->update(['metadata'=>json_encode($body,JSON_THROW_ON_ERROR)]);
            $checked=$this->history($company,$product);
            $this->need($checked['last']===$body['snapshot']);
            return $body+['syntheticOnly'=>true,'applied'=>true];
        });
    }
}
