<?php
declare(strict_types=1);
namespace App\Application\Sp01;

use App\Application\Integrations\{CompanyWorkflowAccess,StageSyntheticProviderOrder,SyntheticCommerceReview};
use DomainException;
use Illuminate\Support\Facades\{DB,Schema};

/** Synthetic store orders only. Inbound deliveries cannot reserve or issue inventory. */
final class ShopFulfilment
{
    private function check(bool $ok): void
    {
        if (!$ok) throw new DomainException('Store order, approval or warehouse evidence conflict.');
    }

    public static function available(): bool
    {
        return app()->environment('local','testing') && config('finai.synthetic_commerce_staging_enabled',false)
            && Schema::hasTable('sp02_postings') && Schema::hasTable('commerce_order_events')
            && Schema::hasTable('business_unit_warehouses') && Schema::hasTable('warehouses');
    }

    private function lock(int $company,int $actor,bool $write=true): void
    {
        $this->check(self::available() && DB::transactionLevel()>0);
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        if ($write) CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
        $this->check((bool)DB::table('companies')->where('id',$company)->lockForUpdate()->first());
    }

    private function unit(int $company,int $warehouse): string
    {
        $owner=DB::table('business_unit_warehouses as m')
            ->join('warehouses as w','w.id','=','m.warehouse_id')
            ->join('business_units as b','b.id','=','m.business_unit_id')
            ->where('m.company_id',$company)->where('b.company_id',$company)->where('w.company_id',$company)
            ->where('b.active',true)->where('w.active',true)->where('w.id',$warehouse)
            ->select('b.code')->limit(2)->lockForUpdate()->get();
        $this->check(count($owner)===1);
        return $owner[0]->code;
    }

    private function audit(int $company,string $entity,int $id,string $event): ?array
    {
        $rows=DB::table('audit_logs')->where(['company_id'=>$company,'entity_type'=>$entity,
            'entity_id'=>(string)$id,'event_type'=>$event])->limit(2)->lockForUpdate()->get();
        $this->check(count($rows)<=1);
        return count($rows)===0?null:['actor'=>(int)$rows[0]->actor_user_id,
            'data'=>json_decode($rows[0]->metadata,true,16,JSON_THROW_ON_ERROR)];
    }

    private function save(int $company,int $actor,string $entity,int $id,string $event,array $data): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>$entity,
            'entity_id'=>(string)$id,'event_type'=>$event,'metadata'=>json_encode($data,JSON_THROW_ON_ERROR),
            'created_at'=>now()]);
    }

    /** Only an internal caller can bind a test connection, warehouse and temporary key. */
    public function stage(int $company,int $actor,string $provider,#[\SensitiveParameter] string $raw,
        #[\SensitiveParameter] array $headers,#[\SensitiveParameter] string $secret,string $connection,int $warehouse): array
    {
        return DB::transaction(function () use ($company,$actor,$provider,$raw,$headers,$secret,$connection,$warehouse) {
            $this->lock($company,$actor);
            $unit=$this->unit($company,$warehouse);
            $result=app(StageSyntheticProviderOrder::class)->execute(
                $company,$actor,$provider,$raw,$headers,$secret,$connection,$warehouse);
            $id=(int)$result['id'];
            $row=DB::table('commerce_order_events')->where('company_id',$company)->find($id);
            $proof=compact('provider','unit','warehouse','connection')+['fingerprint'=>$row->fingerprint,
                'external_order_id'=>$row->external_order_id,'connection_id'=>(int)$row->connection_id];
            $previous=$this->audit($company,'commerce_order_event',$id,'sp02.shop_verified');
            if ($result['replayed']) {
                // A pre-existing unsigned order cannot become trusted by redelivery.
                $this->check($previous!==null && $previous['data']==$proof);
            } else {
                $this->check($previous===null);
                $this->save($company,$actor,'commerce_order_event',$id,'sp02.shop_verified',$proof);
            }
            return $result;
        },3);
    }

    /**
     * Internal synthetic transport only. Commit the verified inbox once, then
     * acknowledge by stable key. Never send order contents or the signing key.
     * A lost acknowledgement can be retried by redelivering the signed envelope.
     */
    public function stageAndAcknowledge(int $company,int $actor,string $provider,#[\SensitiveParameter] string $raw,
        #[\SensitiveParameter] array $headers,#[\SensitiveParameter] string $secret,string $connection,
        int $warehouse,callable $acknowledge): array
    {
        $this->check(DB::transactionLevel()===0);
        $receipt=$this->stage($company,$actor,$provider,$raw,$headers,$secret,$connection,$warehouse);
        $key=hash('sha256',json_encode([$company,$provider,$connection,(int)$receipt['id']],JSON_THROW_ON_ERROR));
        $codes=[];
        for ($attempt=1;$attempt<=3;$attempt++) {
            // The test transport reports 0 for a timeout. Validation errors never enter this loop.
            // A transport may explicitly report a lost connection using this typed exception.
            // Other exceptions remain programming/validation errors and must propagate.
            try {
                $code=$acknowledge($key,$attempt);
            } catch (\App\Application\Sp01\AcknowledgementTimeout $e) {
                $code=0;
            }
            $this->check(is_int($code) && ($code===0 || ($code>=200 && $code<=599)));
            $codes[]=$code;
            $state=match(true) {
                $code>=200 && $code<300=>'acknowledged',
                in_array($code,[0,408,500,502,503,504],true)=>'exhausted',
                $code===429=>'deferred',
                default=>'rejected',
            };
            if ($state!=='exhausted') break;
        }
        return $receipt+['acknowledgement'=>$state,'attempt_codes'=>$codes,'ack_key'=>$key];
    }

    public function receive(int $company,int $actor,array $data): array
    {
        return DB::transaction(function () use ($company,$actor,$data) {
            $this->lock($company,$actor);
            $warehouse=$data['warehouse_id'];
            $unit=$this->unit($company,$warehouse);
            $r=app(StockLedger::class)->receive($company,$actor,$data['source'],$data['sku'],$data['lot'],
                $data['quantity'],$data['unit_cents']);
            $this->save($company,$actor,'sp01_movement',(int)$r['id'],'sp02.warehouse_received',
                compact('warehouse','unit')+['sku'=>$r['sku'],'lot'=>$r['lot'],'source'=>$r['source'],
                'quantity'=>(int)$r['quantity'],'cost_cents'=>(int)$r['cost_cents']]);
            return $r+compact('warehouse','unit');
        });
    }

    private function confirmLot(int $company,int $warehouse,string $unit,string $sku,string $lot): void
    {
        $r=DB::table('sp01_movements')->where(['company_id'=>$company,'kind'=>'receipt','status'=>'posted',
            'sku'=>$sku,'lot'=>$lot])->lockForUpdate()->first();
        $this->check($r && $r->lot===$lot && $r->sku===$sku);
        $receipt=$this->audit($company,'sp01_movement',(int)$r->id,'sp02.warehouse_received');
        $this->check($receipt!==null && $receipt['actor']===(int)$r->actor_id &&
            $receipt['data']==compact('warehouse','unit','sku','lot')+['source'=>$r->source,
                'quantity'=>(int)$r->quantity,'cost_cents'=>(int)$r->cost_cents]);
    }

    private function details(int $company,int $id): array
    {
        $row=DB::table('commerce_order_events')->where('company_id',$company)->lockForUpdate()->find($id);
        $this->check($row && $row->status==='reviewed');
        $order=SyntheticCommerceReview::verifyRow($row);
        $warehouse=$order['warehouse_id'];
        $unit=$this->unit($company,$warehouse);
        $connection=DB::table('commerce_connections')->where(['company_id'=>$company,'status'=>'draft',
            'provider'=>$order['provider']])->lockForUpdate()->find($row->connection_id);
        $signed=$this->audit($company,'commerce_order_event',$id,'sp02.shop_verified');
        $review=$this->audit($company,'commerce_order_event',$id,'synthetic_commerce_order.review_decided');
        $this->check($connection && $signed && $review && $signed['actor']===(int)$row->actor_user_id &&
            $signed['data']==compact('warehouse','unit')+['provider'=>$order['provider'],
                'connection'=>$connection->code,'fingerprint'=>$row->fingerprint,
                'external_order_id'=>$row->external_order_id,'connection_id'=>(int)$row->connection_id] &&
            $review['data']==['demo_only'=>true,'decision'=>'reviewed','fingerprint'=>$row->fingerprint] &&
            $review['actor']!==$signed['actor']);
        $lines=[]; $sum=0;
        foreach ($order['lines'] as $index=>$line) {
            $sku=$line['internal_sku'];
            $quantity=$line['quantity'];
            $price=$line['unit_price_cents'];
            $this->check(is_int($quantity) && $quantity>=1 && $quantity<=100 && is_int($price) &&
                $price>=1 && $price<=100000000 && $quantity*$price===$line['line_total_cents'] &&
                is_string($sku) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$sku) &&
                DB::table('commerce_sku_mappings')->where(['company_id'=>$company,
                    'connection_id'=>$connection->id,'internal_sku'=>$sku])->exists());
            $sum+=$line['line_total_cents'];
            $lines[]=compact('sku','quantity')+['total_cents'=>$line['line_total_cents'],'source'=>'SHOP:'.$id.':'.($index+1)];
        }
        $this->check(count($lines)<=10 && $sum===$order['total_cents']);
        return $signed['data']+['id'=>$id,'lines'=>$lines,'total_cents'=>$sum,'reviewer'=>$review['actor']];
    }

    /** Lock, reconstruct and compare the entire order before a state transition. */
    public function run(int $company,int $actor,int $id,string $action,?string $digest=null,array $lots=[]): array
    {
        return DB::transaction(function () use ($company,$actor,$id,$action,$digest,$lots) {
            $this->lock($company,$actor,$action!=='preview');
            $this->check(in_array($action,['preview','reserve','approve','return'],true) && array_is_list($lots));
            if (in_array($action,['approve','return'],true)) {
                CompanyWorkflowAccess::requirePermission($company,$actor,'orders.approve');
            }
            $data=$this->details($company,$id);
            $orderHash=hash('sha256',json_encode([$company,$data],JSON_THROW_ON_ERROR));
            $status='reviewed'; $chosen=[]; $owner=null; $last=null; $replayed=false;
            $ledger=app(StockLedger::class);
            foreach (['reserve'=>'reserved','approve'=>'posted','return'=>'reversed'] as $op=>$next) {
                $previous=$this->audit($company,'commerce_order_event',$id,'sp02.shop_'.$op);
                $before=hash('sha256',json_encode([$orderHash,$status,$chosen],JSON_THROW_ON_ERROR));
                if (!$previous && $op!==$action) continue;
                $this->check(($op==='reserve' && $status==='reviewed') || ($op==='approve' && $status==='reserved')
                    || ($op==='return' && $status==='posted'));
                if ($op==='reserve') {
                    $chosen=$previous['data']['lots'] ?? $lots;
                    $this->check(is_array($chosen) && count($chosen)===count($data['lines']));
                    $owner=$previous['actor'] ?? $actor;
                }
                $proof=['digest'=>$before,'lots'=>$chosen,'status'=>$next];
                if ($previous) {
                    $this->check($previous['data']==$proof && ($op!=='approve' || $previous['actor']!==$owner));
                    if ($action===$op) {
                        $this->check($digest===$before && ($op==='reserve'?$lots===$chosen:$lots===[]));
                        $replayed=true;
                    }
                } else {
                    $this->check($digest===$before && ($op==='reserve' || !$lots));
                }
                $lines=[];
                foreach ($data['lines'] as $i=>$line) {
                    $lot=$chosen[$i] ?? null;
                    $this->check(is_string($lot) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$lot));
                    $this->confirmLot($company,$data['warehouse'],$data['unit'],$line['sku'],$lot);
                    $lines[]=$line+compact('lot');
                }
                if (!$previous) {
                    if ($op==='reserve') $ledger->reserveBatch($company,$actor,$lines);
                    if ($op==='approve') $ledger->approveBatch($company,$actor,array_column($lines,'source'));
                    if ($op==='return') foreach ($lines as $l) {
                        $ledger->reverse($company,$actor,$l['source'],'RMA:'.$l['source']);
                    }
                    $this->save($company,$actor,'commerce_order_event',$id,'sp02.shop_'.$op,$proof);
                }
                $last=$op;
                $status=$next;
            }
            $this->check($action==='preview' || $replayed || $last===$action);
            foreach ($data['lines'] as $i=>&$line) {
                $row=DB::table('sp01_movements')->where(['company_id'=>$company,'source'=>$line['source']])->lockForUpdate()->first();
                if ($status==='reviewed') {
                    $this->check(!$row);
                    continue;
                }
                $this->check($row && $row->status===$status && (int)$row->actor_id===$owner && $row->kind==='sale' &&
                    $row->sku===$line['sku'] && $row->lot===$chosen[$i] && (int)$row->quantity===$line['quantity'] &&
                    (int)$row->total_cents===$line['total_cents']);
                $line['lot']=$chosen[$i];
                if ($status==='reversed') {
                    $line['return_source']='RMA:'.$row->source;
                    $this->check(DB::table('sp01_movements')->where(['company_id'=>$company,'original'=>$row->source,
                        'source'=>$line['return_source'],'kind'=>'return','status'=>'posted'])->exists());
                }
            }
            unset($line);
            $ledger->reconcile($company,$actor);
            return $data+compact('status','replayed')+['digest'=>hash('sha256',json_encode(
                [$orderHash,$status,$chosen],JSON_THROW_ON_ERROR)),'demo_only'=>true];
        },3);
    }
}
