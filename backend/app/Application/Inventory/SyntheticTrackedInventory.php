<?php
namespace App\Application\Inventory;

use Illuminate\Support\Facades\DB;

/**
 * Bounded, isolated QA tracked-stock vertical. Uses existing physical quantity
 * commands; append-only trace events bind each leg to the actual movement and
 * its audit. Reconstructs net cost from complete priced trace histories.
 * No hosted schema, public route or financial posting.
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

    /** Released one-line documents only; this pilot never mixes trace and valuation execution. */
    private function documentProof(int $company,int $actor,string $kind,int $id): array
    {
        $this->need(in_array($kind,['purchase_order','delivery_note'],true) && $id>0 && $id<=999999999999);
        $source=app(\App\Application\Documents\SyntheticCommercialDocumentChain::class)
            ->inventoryBatchSourceProof($company,$actor,$kind,$id);
        $this->need(count($source['items'])===1 && !isset($source['mrpMapping']));
        return $source;
    }

    private function documentMarker(int $company,string $kind,int $id): object|null
    {
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_trace_document')
            ->where('entity_id',$kind.'-'.$id)->limit(2)->get();
        $this->need($rows->count()<=1);
        return $rows->first();
    }

    private function assertNoValuation(int $company,string $kind,int $id): void
    {
        $single=($kind==='purchase_order'?'SYN-VAL-PO-':'SYN-VAL-DN-').$id;
        $batch=($kind==='purchase_order'?'SYN-VAL-BP-':'SYN-VAL-BD-').$id.'-';
        $this->need(!DB::table('qa_valuation_operations')->where('company_id',$company)
            ->where(fn($q)=>$q->where('reference',$single)->orWhere('reference','like',$batch.'%'))->exists());
    }

    private function history(int $company,int $actor,int $product): array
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
            $source=$b['document']??null;
            $this->need(str_starts_with($b['reference'],'DOC-')===($source!==null));
            if ($source!==null) {
                $kind=$source['kind'];$id=$source['documentId'];
                $this->need($source===$this->documentProof($company,$actor,$kind,$id) &&
                    $b['reference']==='DOC-'.($kind==='purchase_order'?'PO-':'DN-').$id &&
                    $b['input']['kind']===($kind==='purchase_order'?'receipt':'issue') &&
                    $b['input']['quantityUnits']===$source['items'][0]['quantity']*10000);
                $this->assertNoValuation($company,$kind,$id);
                $marker=$this->documentMarker($company,$kind,$id);
                $this->need($marker!==null && $marker->event_type==='inventory.trace_document_linked' &&
                    (int)$marker->actor_user_id===$b['actorId'] &&
                    json_decode($marker->metadata,true,24,JSON_THROW_ON_ERROR)===[
                        'productId'=>$product,'traceReference'=>$b['reference'],'traceSnapshot'=>$snapshot,'source'=>$source]);
            }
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

    /**
     * Reconstruct per-LOT/location cost from the verified movement history.
     * Weighted average within each LOT/location; no second stock mutation.
     * An unpriced positive adjustment or receipt makes the entire value
     * evidence unavailable rather than assuming a zero purchase price.
     */
    private function valueHistory(array $events): ?array
    {
        if (!$events) return null;
        $positions=[];$flows=[];$receipts=0;$issues=0;$adjustments=0;
        foreach ($events as $e) {
            $input=$e['input'];$code=$input['code'];$kind=$input['kind'];
            $cost=null;$transfer=null;$delta=0;
            if ($kind==='receipt') {
                $source=$e['document']??null;
                if ($source===null || $source['kind']!=='purchase_order') return null;
                $cost=$source['items'][0]['unitCents']*100;
            }
            foreach ($e['legs'] as $leg) {
                $key=$this->key($leg['place']);$n=$leg['units'];
                $before=$positions[$code][$key]??\App\Domain\Inventory\StockValuation::state(0,0);
                if ($n>0) {
                    if ($kind==='receipt') {
                        $v=\App\Domain\Inventory\StockValuation::receipt($before['quantity'],$before['value'],$n,$cost);
                        $after=$v['after'];$amount=$v['receivedValue'];$receipts+=$amount;
                    } elseif ($kind==='transfer' && $transfer!==null) {
                        $amount=$transfer;
                        $after=\App\Domain\Inventory\StockValuation::state($before['quantity']+$n,$before['value']+$amount);
                        $transfer=null;
                    } else return null;
                    $delta+=$amount;
                } else {
                    $v=\App\Domain\Inventory\StockValuation::issue($before['quantity'],$before['value'],-$n);
                    $after=$v['after'];$amount=$v['issuedValue'];$delta-=$amount;
                    if ($kind==='transfer') {$this->need($transfer===null);$transfer=$amount;}
                    elseif ($kind==='issue') $issues+=$amount;
                    elseif ($kind==='count') $adjustments+=$amount;
                    else $this->need(false);
                }
                $positions[$code][$key]=$after;
            }
            $this->need($transfer===null && ($kind!=='transfer'||$delta===0));
            $this->need(is_int($receipts)&&is_int($issues)&&is_int($adjustments));
            $flows[]=['reference'=>$e['reference'],'valueDelta'=>$delta];
        }
        $total=0;
        foreach ($positions as $locations) foreach ($locations as $position) {
            $total+=$position['value'];$this->need(is_int($total));
        }
        $this->need($total===$receipts-$issues-$adjustments);
        return ['quantityScale'=>10000,'valueScale'=>100000000,'currency'=>'EUR',
            'method'=>'weighted_average_per_lot_location','positions'=>$positions,'flows'=>$flows,
            'receivedValue'=>$receipts,'issuedValue'=>$issues,'negativeAdjustmentValue'=>$adjustments,
            'closingValue'=>$total,'financialPostingVerified'=>false];
    }

    public function review(int $company,int $actor,int $product): array
    {
        return DB::transaction(function() use($company,$actor,$product) {
            $this->access($company,$actor,$product,'inventory.read');
            $h=$this->history($company,$actor,$product);
            $value=$this->valueHistory($h['events']);
            if ($value!==null) foreach ($h['state'] as $code=>$locations) foreach ($locations as $key=>$quantity)
                $this->need(($value['positions'][$code][$key]['quantity']??0)===$quantity);
            $body=['companyId'=>$company,'productId'=>$product,'quantityScale'=>10000,
                'positions'=>$h['state'],'tracking'=>$h['kinds'],'events'=>$h['events'],'lastEvent'=>$h['last'],
                'syntheticOnly'=>true,'readOnly'=>true,'valuationVerified'=>$value!==null,'postingAllowed'=>false];
            if ($value!==null) $body['valuation']=$value;
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    /** Preview and apply are distinct; a stale history or repeated reference is refused. */
    public function execute(int $company,int $actor,int $product,string $reference,array $input,string $action='preview',?string $expected=null): array
    {
        $this->need(!str_starts_with($reference,'DOC-'));
        return $this->executeInternal($company,$actor,$product,$reference,$input,$action,$expected,null);
    }

    /** Explicit document binding: one whole line, one LOT or one unique serial, one location. */
    public function executeDocument(int $company,int $actor,int $product,string $kind,int $id,
        string $tracking,string $code,int $warehouse,int $location,string $action='preview',?string $expected=null): array
    {
        return DB::transaction(function() use($company,$actor,$product,$kind,$id,$tracking,$code,$warehouse,$location,$action,$expected) {
            $this->access($company,$actor,$product,'inventory.write');
            $source=$this->documentProof($company,$actor,$kind,$id);
            $this->need($this->documentMarker($company,$kind,$id)===null);
            $this->assertNoValuation($company,$kind,$id);
            $policy=\App\Domain\Documents\DocumentApprovalPolicy::forCompany($company);
            $type=$kind==='purchase_order'?'receipt_note':'other_document';
            $this->need(!\App\Domain\Documents\DocumentApprovalPolicy::requiresApproval($type,$policy['defaultMode'],$policy['overrides']));
            $place=['warehouseId'=>$warehouse,'locationId'=>$location];$receipt=$kind==='purchase_order';
            $input=['kind'=>$receipt?'receipt':'issue','tracking'=>$tracking,'code'=>$code,
                'quantityUnits'=>$source['items'][0]['quantity']*10000,'from'=>$receipt?null:$place,'to'=>$receipt?$place:null];
            return $this->executeInternal($company,$actor,$product,'DOC-'.($receipt?'PO-':'DN-').$id,
                $input,$action,$expected,$source,$policy);
        },1);
    }

    private function executeInternal(int $company,int $actor,int $product,string $reference,array $input,
        string $action,?string $expected,?array $source,?array $policy=null): array
    {
        $this->need(preg_match('/^[A-Z0-9-]{1,40}$/D',$reference)===1 &&
            in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$actor,$product,$reference,$input,$action,$expected,$source,$policy) {
            $this->access($company,$actor,$product,'inventory.write');
            $h=$this->history($company,$actor,$product);
            $this->need(count($h['events'])<200 && !isset($h['seen'][$reference]));
            $legs=$this->derive($company,$input,$h['state'],$h['kinds'],$h['serial']);
            $plan=['companyId'=>$company,'productId'=>$product,'actorId'=>$actor,'reference'=>$reference,
                'previous'=>$h['last'],'input'=>$input,'legs'=>$legs];
            if ($source!==null) {$plan['document']=$source;$plan['approvalPolicy']=$policy;}
            // A complete valued history cannot silently degrade into unpriced stock.
            $priorValue=$this->valueHistory($h['events']);
            $nextValue=$this->valueHistory([...$h['events'],$plan]);
            if ($priorValue!==null) $this->need($nextValue!==null);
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
            if ($source!==null) DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,
                'entity_type'=>'synthetic_trace_document','entity_id'=>$source['kind'].'-'.$source['documentId'],
                'event_type'=>'inventory.trace_document_linked','metadata'=>json_encode([
                    'productId'=>$product,'traceReference'=>$reference,'traceSnapshot'=>$body['snapshot'],'source'=>$source],JSON_THROW_ON_ERROR),
                'created_at'=>now()]);
            $checked=$this->history($company,$actor,$product);
            $this->need($checked['last']===$body['snapshot'] &&
                $this->valueHistory($checked['events'])===$nextValue);
            return $body+['syntheticOnly'=>true,'applied'=>true];
        });
    }
}
