<?php

namespace App\Application\Documents;

use App\Domain\Documents\DocumentApprovalPolicy;
use Illuminate\Support\Facades\DB;

/**
 * Local/testing commercial chain, no real sending, receipt, stock or ledger operations.
 * Special statuses deliberately cannot enter the existing real-document workflows.
 */
final class SyntheticCommercialDocumentChain
{
    private const MAP=[
        'quote'=>['quotes','quote_lines','quote_id','SYN-Q-','quotes.write','quotes.approve'],
        // Synthetic only: reuse the existing quote storage with a disjoint prefix and audit type.
        'proforma_invoice'=>['quotes','quote_lines','quote_id','SYN-PF-','quotes.write','quotes.approve'],
        'sales_order'=>['sales_orders','sales_order_lines','sales_order_id','SYN-SO-','orders.write','orders.approve'],
        'delivery_note'=>['delivery_notes','delivery_note_lines','delivery_note_id','SYN-DN-','orders.write','orders.approve'],
        'purchase_order'=>['purchase_orders','purchase_order_lines','purchase_order_id','SYN-PO-','procurement.write','procurement.approve'],
    ];
    private function denyUnless(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Synthetic commercial action refused.');
    }
    private function enabled(): void
    {
        $this->denyUnless(app()->environment('local','testing') &&
            config('finai.synthetic_commercial_chain_enabled',false));
    }
    private function mapping(string $kind): array
    {
        $this->denyUnless(isset(self::MAP[$kind]));
        return self::MAP[$kind];
    }
    private function permission(int $company,int $actor,string $permission): void
    {
        $this->enabled();
        $this->denyUnless(DB::table('company_user as m')->join('companies as c','c.id','=','m.company_id')
            ->join('users as u','u.id','=','m.user_id')->join('roles as r','r.id','=','m.role_id')
            ->join('permission_role as pr','pr.role_id','=','r.id')->join('permissions as p','p.id','=','pr.permission_id')
            ->where('m.company_id',$company)->where('m.user_id',$actor)->where('m.status','active')
            ->where('c.active',true)->where('u.active',true)->whereNotNull('u.email_verified_at')
            ->where('p.key',$permission)->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])
                ->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
    }
    private function transaction(int $company,int $actor,array $permissions,callable $fn): mixed
    {
        $this->enabled();
        return DB::transaction(function() use($company,$actor,$permissions,$fn) {
            $this->denyUnless(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first()!==null);
            foreach ($permissions as $permission) $this->permission($company,$actor,$permission);
            return $fn();
        },1);
    }
    private function partner(int $company,int $partner): void
    {
        $this->denyUnless(DB::table('partners')->where('company_id',$company)->where('id',$partner)
            ->where('name','Synthetic issued invoice partner')->where('status','active')
            ->whereNull('tax_number')->whereNull('vat_id')->whereNull('registration_number')->exists());
    }
    private function validDate(string $date): void
    {
        $this->denyUnless((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date) &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
    }
    private function money(int $c): string
    {
        return intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);
    }
    private function compute(array $items): array
    {
        $this->denyUnless(array_is_list($items) && count($items)>=1 && count($items)<=100);
        $net=$tax=0;$lines=[];
        foreach ($items as $i=>$item) {
            $this->denyUnless(is_array($item) &&
                (count($item)===3 || (count($item)===4 && ($item['unit']??null)==='m²')) &&
                is_int($item['quantity']??null) && $item['quantity']>=1 && $item['quantity']<=10000 &&
                is_int($item['unitCents']??null) && $item['unitCents']>=1 && $item['unitCents']<=100000000 &&
                in_array($item['taxPermille']??null,[0,95,220],true));
            $n=$item['quantity']*$item['unitCents'];$t=intdiv($n*$item['taxPermille']+500,1000);
            $net+=$n;$tax+=$t;
            $lines[]=['line_no'=>$i+1,'description'=>'Synthetic commercial line','quantity'=>$item['quantity'],
                'unit'=>$item['unit']??'kos','unit_price'=>$this->money($item['unitCents']),'discount_percent'=>0,
                'tax_rate'=>$this->money($item['taxPermille']*10),'net_amount'=>$this->money($n),
                'tax_amount'=>$this->money($t),'gross_amount'=>$this->money($n+$t)];
        }
        return [['net_amount'=>$this->money($net),'tax_amount'=>$this->money($tax),'gross_amount'=>$this->money($net+$tax)],$lines];
    }
    private function event(int $company,int $actor,string $kind,int $id,string $event,array $metadata): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>$kind,
            'entity_id'=>(string)$id,'event_type'=>'synthetic_commercial.'.$event,
            'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }
    private function latest(int $company,string $kind,int $id,string $event): ?object
    {
        return DB::table('audit_logs')->where('company_id',$company)->where('entity_type',$kind)
            ->where('entity_id',(string)$id)->where('event_type','synthetic_commercial.'.$event)
            ->orderByDesc('id')->first();
    }
    private function crmGate(): void
    {
        $this->enabled();
        $this->denyUnless(config('finai.synthetic_crm_persistence_enabled',false) &&
            \App\Application\CRM\CrmQaDatabase::allowed());
    }
    private function crmReference(int $id): string
    {
        $this->denyUnless($id>0 && $id<=9999999999);
        return '98'.str_pad((string)$id,10,'0',STR_PAD_LEFT);
    }
    private function crmEvidence(int $company,int $id,int $version): array
    {
        $this->crmGate();
        $d=DB::table('synthetic_crm_opportunities as d')->join('business_units as u','u.id','=','d.business_unit_id')
            ->where('d.company_id',$company)->where('d.id',$id)->where('u.company_id',$company)->where('u.active',true)
            ->first(['d.*','u.code as unit_code']);
        $stages=['qualification','discovery','proposal','negotiation','won'];
        $this->denyUnless($d!==null && preg_match('/^SYN-CRM-[A-Z0-9-]{2,40}$/D',$d->deal_id) &&
            preg_match('/^[A-Z0-9-]{2,24}$/D',$d->unit_code) && (int)$d->value_cents>=1 && (int)$d->value_cents<=100000000);
        $initial=array_search($d->initial_stage,$stages,true);
        $this->denyUnless($initial!==false && $version>=1 && $version<=(int)$d->version &&
            (int)$d->version<=count($stages)-$initial && $d->stage===$stages[$initial+(int)$d->version-1]);
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_crm_opportunity')
            ->where('entity_id',(string)$id)->whereIn('event_type',['synthetic_crm.opportunity_registered','synthetic_crm.stage_advanced'])
            ->orderBy('id')->limit(6)->get();
        $this->denyUnless($events->count()===(int)$d->version);
        $proof=[];
        foreach ($events as $i=>$event) {
            $meta=json_decode($event->metadata,true,16,JSON_THROW_ON_ERROR);
            $expected=$i===0?['demo_only'=>true,'deal_id'=>$d->deal_id,'unit_code'=>$d->unit_code]:
                ['demo_only'=>true,'from'=>$stages[$initial+$i-1],'to'=>$stages[$initial+$i],'version'=>$i+1];
            $this->denyUnless($meta===$expected && $event->event_type===($i===0?'synthetic_crm.opportunity_registered':'synthetic_crm.stage_advanced') &&
                ($i!==0||(int)$event->actor_user_id===(int)$d->created_by));
            if ($i<$version) $proof[]=(int)$event->id;
        }
        $stage=$stages[$initial+$version-1];
        $this->denyUnless(in_array($stage,['proposal','negotiation','won'],true));
        return ['dealRowId'=>$id,'dealId'=>$d->deal_id,'unitCode'=>$d->unit_code,'version'=>$version,
            'stage'=>$stage,'valueCents'=>(int)$d->value_cents,'eventIds'=>$proof];
    }
    private function crmQuoteProof(int $company,string $kind,object $row): ?array
    {
        if ($kind!=='quote') return null;
        $event=$this->latest($company,$kind,(int)$row->id,'draft_created');
        $meta=$event?json_decode($event->metadata,true,16,JSON_THROW_ON_ERROR):[];
        $reserved=preg_match('/^SYN-Q-98[0-9]{10}$/D',(string)$row->number)===1;
        if (!$reserved) {
            $this->denyUnless(!array_key_exists('crmSource',$meta));
            return null;
        }
        $p=$meta['crmSource']??null;
        $this->denyUnless(is_array($p) && is_int($p['dealRowId']??null) && is_int($p['version']??null) &&
            $row->number==='SYN-Q-'.$this->crmReference($p['dealRowId']));
        $current=$this->crmEvidence($company,$p['dealRowId'],$p['version']);
        $this->denyUnless($p===$current+['partnerId'=>(int)$row->partner_id,'taxPermille'=>$p['taxPermille']??null] &&
            in_array($p['taxPermille'],[0,95,220],true) && (int)$event->actor_user_id===(int)$row->created_by &&
            DB::table('audit_logs')->where('company_id',$company)->where('entity_type','quote')->where('entity_id',(string)$row->id)
                ->where('event_type','synthetic_commercial.draft_created')->count()===1);
        return [(int)$event->id,$p];
    }
    /** Source-bound QA quote; no actual quote delivery, customer identity or fiscal claim. */
    public function createFromCrm(int $company,int $actor,string $dealId,int $version,int $partner,string $date,string $until,int $taxPermille): array
    {
        $this->crmGate();
        return $this->transaction($company,$actor,['crm.read','quotes.write'],function() use($company,$actor,$dealId,$version,$partner,$date,$until,$taxPermille) {
            $this->partner($company,$partner);$this->validDate($date);$this->validDate($until);
            $this->denyUnless($until>=$date && in_array($taxPermille,[0,95,220],true));
            $d=DB::table('synthetic_crm_opportunities')->where('company_id',$company)->where('deal_id',$dealId)->lockForUpdate()->first();
            $this->denyUnless($d!==null && (int)$d->version===$version);
            $p=$this->crmEvidence($company,(int)$d->id,$version)+['partnerId'=>$partner,'taxPermille'=>$taxPermille];
            $number='SYN-Q-'.$this->crmReference((int)$d->id);
            $this->denyUnless(!DB::table('quotes')->where('company_id',$company)->where('number',$number)->exists());
            [$totals,$lines]=$this->compute([['quantity'=>1,'unitCents'=>$p['valueCents'],'taxPermille'=>$taxPermille]]);
            $id=DB::table('quotes')->insertGetId($totals+['issue_date'=>$date,'valid_until'=>$until,'company_id'=>$company,
                'partner_id'=>$partner,'number'=>$number,'currency'=>'EUR','status'=>'synthetic_draft','created_by'=>$actor,
                'created_at'=>now(),'updated_at'=>now()]);
            $this->writeLines('quote','quote_lines','quote_id',$id,$lines);
            $this->event($company,$actor,'quote',$id,'draft_created',['syntheticOnly'=>true,'crmSource'=>$p]);
            return $this->previewLocked($company,'quote',$id);
        });
    }
    private function fingerprint(object $row,iterable $lines): string
    {
        return hash('sha256',json_encode([$row,$lines],JSON_THROW_ON_ERROR));
    }
    /** Preserve legacy whole-delivery fingerprints; bind partial allocations to the audit proof. */
    private function partialProof(int $company,string $kind,int $id): ?array
    {
        if ($kind!=='delivery_note') return null;
        $event=$this->latest($company,$kind,$id,'draft_created');
        $meta=$event?json_decode($event->metadata,true,16,JSON_THROW_ON_ERROR):[];
        return array_key_exists('allocation',$meta)?[(int)$event->id,$meta]:null;
    }
    private function mrpProof(int $company,string $kind,object $row,array $items): ?array
    {
        if ($kind!=='purchase_order') return null;
        $managed=preg_match('/^SYN-PO-97[0-9]{10}$/D',$row->number)===1;
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type',$kind)
            ->where('entity_id',(string)$row->id)->where('event_type','synthetic_commercial.mrp_source')->limit(2)->get();
        if (!$managed) {$this->denyUnless($rows->isEmpty());return null;}
        $this->denyUnless(\App\Application\CRM\CrmQaDatabase::allowed() && $rows->count()===1);
        $r=$rows->first();$m=json_decode($r->metadata,true,32,JSON_THROW_ON_ERROR);$p=$m['proposal'];
        $body=$p;unset($body['snapshot']);
        $this->denyUnless($m['documentId']===(int)$row->id && $p['companyId']===$company &&
            $p['actorId']===(int)$r->actor_user_id && $p['actorId']===(int)$row->created_by &&
            $p['reference']===substr($row->number,7) && $p['partnerId']===(int)$row->partner_id &&
            $p['orderDate']===$row->order_date && $p['deliveryDate']===$row->expected_delivery_date &&
            $items===[$p['item']] && $p['syntheticOnly']===true && $p['purchaseOrderCreated']===false &&
            $p['sent']===false && hash_equals($p['snapshot'],hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))));
        return $p;
    }

    private function releaseFingerprint(int $company,string $kind,object $row,iterable $lines): string
    {
        $proof=$this->partialProof($company,$kind,(int)$row->id)??$this->crmQuoteProof($company,$kind,$row);
        if ($kind==='purchase_order') {
            $items=[];
            foreach ($lines as $l) $items[]=['quantity'=>(int)$l->ordered_quantity,
                'unitCents'=>(int)round((float)$l->unit_price*100),'taxPermille'=>(int)round((float)$l->tax_rate*10)];
            $proof=$this->mrpProof($company,$kind,$row,$items);
        }
        return $proof===null?$this->fingerprint($row,$lines):
            hash('sha256',json_encode([$row,$lines,$proof],JSON_THROW_ON_ERROR));
    }
    private function load(int $company,string $kind,int $id,string $state): array
    {
        [$table,$lineTable,$fk,$prefix]=$this->mapping($kind);
        $row=DB::table($table)->where('company_id',$company)->where('id',$id)->lockForUpdate()->first();
        $this->denyUnless($row!==null && $row->status===$state &&
            (bool)preg_match('/^'.preg_quote($prefix,'/').'[0-9]{1,16}$/D',(string)$row->number));
        $this->partner($company,(int)$row->partner_id);
        $this->denyUnless($this->latest($company,$kind,$id,'draft_created')!==null);
        $lines=DB::table($lineTable)->where($fk,$id)->orderBy('line_no')->limit(101)->lockForUpdate()->get();
        $this->denyUnless($lines->count()>=1 && $lines->count()<=100);
        $items=[];
        foreach ($lines as $i=>$line) {
            $this->denyUnless((int)$line->line_no===$i+1 && $line->description==='Synthetic commercial line' &&
                ($line->unit==='kos' || ($kind!=='purchase_order' && $line->unit==='m²')) && ($line->product_id??null)===null && ($line->tax_code_id??null)===null);
            $q=(float)($kind==='purchase_order'?$line->ordered_quantity:$line->quantity);
            $this->denyUnless($q>=1 && $q<=10000 && $q===floor($q));
            if ($kind==='delivery_note') continue;
            $u=(float)$line->unit_price*100;$r=(float)$line->tax_rate*10;
            $this->denyUnless(abs($u-round($u))<0.00001 && abs($r-round($r))<0.00001 &&
                (float)($line->discount_percent??0)===0.0 && (float)($line->fulfilled_quantity??0)===0.0 &&
                (float)($line->received_quantity??0)===0.0);
            $items[]=['quantity'=>(int)$q,'unitCents'=>(int)round($u),'taxPermille'=>(int)round($r)]+($line->unit==='kos'?[]:['unit'=>$line->unit]);
        }
        if ($kind==='delivery_note') {
            $this->denyUnless($row->recipient_name===null && $row->recipient_email===null && $row->delivery_address===null &&
                $row->completed_at===null && $row->completed_by===null && $row->notes===null &&
                !DB::table('delivery_receipts')->where('delivery_note_id',$id)->exists());
        } else {
            $this->denyUnless($row->currency==='EUR');
            [$totals,$calculated]=$this->compute($items);
            foreach ($totals as $field=>$value) $this->denyUnless(abs((float)$row->$field-(float)$value)<0.00001);
            foreach ($lines as $i=>$line) foreach (['net_amount','tax_amount','gross_amount'] as $field)
                $this->denyUnless(abs((float)$line->$field-(float)$calculated[$i][$field])<0.00001);
        }
        if (in_array($kind,['quote','proforma_invoice'],true)) $this->denyUnless((int)$row->version===1);
        if (in_array($kind,['quote','proforma_invoice'],true)) $this->denyUnless($row->public_token_hash===null && $row->sent_at===null &&
            $row->accepted_at===null && $row->rejected_at===null && $row->opportunity_id===null && $row->notes===null);
        if ($kind==='sales_order') $this->denyUnless($row->opportunity_id===null && $row->completed_at===null &&
            $row->delivery_address===null && $row->notes===null);
        if ($kind==='purchase_order') $this->denyUnless($row->supplier_offer_id===null && $row->sales_order_id===null &&
            $row->approved_at===null && $row->approved_by===null);
        $crm=$this->crmQuoteProof($company,$kind,$row);
        if ($crm!==null) $this->denyUnless($items===[['quantity'=>1,'unitCents'=>$crm[1]['valueCents'],'taxPermille'=>$crm[1]['taxPermille']]]);
        $this->mrpProof($company,$kind,$row,$items);
        return [$row,$lines,$items];
    }
    private function verifyDerived(int $company,string $kind,object $row,iterable $lines,array $items): void
    {
        if (!in_array($kind,['proforma_invoice','sales_order','delivery_note'],true)) return;
        $created=$this->latest($company,$kind,(int)$row->id,'draft_created');
        $meta=json_decode($created->metadata,true,16,JSON_THROW_ON_ERROR);
        if ($kind==='proforma_invoice') {
            $sourceId=$meta['sourceId']??null;
            $this->denyUnless(is_int($sourceId) && $sourceId>0);
            [$parent,,$parentItems]=$this->source($company,'quote',$sourceId,'synthetic_accepted','customer_acceptance_simulated');
            $this->denyUnless((int)$parent->partner_id===(int)$row->partner_id && $parentItems===$items &&
                $row->issue_date>=$parent->issue_date && $row->issue_date<=$parent->valid_until &&
                $row->valid_until===$parent->valid_until && $row->number==='SYN-PF-'.$sourceId);
        } elseif ($kind==='sales_order') {
            [$parent,,$parentItems]=$this->source($company,'quote',(int)$row->quote_id,'synthetic_accepted','customer_acceptance_simulated');
            $this->denyUnless(($meta['sourceId']??null)===(int)$row->quote_id &&
                (int)$parent->partner_id===(int)$row->partner_id && $parentItems===$items &&
                $row->order_date>=$parent->issue_date && $row->order_date<=$parent->valid_until);
        } else {
            [$parent,$parentLines,$parentItems]=$this->source($company,'sales_order',(int)$row->sales_order_id,'synthetic_released','released');
            $this->verifyDerived($company,'sales_order',$parent,$parentLines,$parentItems);
            $this->deliveryItems($company,$row,$lines,$parent,$parentItems);
            $this->allocationState($company,$parent,$parentItems);
        }
    }
    /** Partial allocation is an immutable list indexed by the original order line. */
    private function deliveryItems(int $company,object $row,iterable $lines,object $parent,array $parentItems): array
    {
        $created=$this->latest($company,'delivery_note',(int)$row->id,'draft_created');
        $meta=json_decode($created->metadata,true,16,JSON_THROW_ON_ERROR);
        $this->denyUnless(($meta['sourceId']??null)===(int)$parent->id &&
            (int)$parent->partner_id===(int)$row->partner_id && $row->delivery_date>=$parent->order_date);
        $partial=array_key_exists('allocation',$meta);
        $allocation=$partial?$meta['allocation']:array_column($parentItems,'quantity');
        $this->denyUnless(is_array($allocation) && array_is_list($allocation) && count($allocation)===count($parentItems));
        $items=[];
        foreach ($allocation as $i=>$q) {
            $this->denyUnless(is_int($q) && $q>=0 && $q<=$parentItems[$i]['quantity']);
            if ($q>0) $items[]=array_replace($parentItems[$i],['quantity'=>$q]);
        }
        $this->denyUnless(count($items)>0 && count($items)===count($lines));
        foreach ($lines as $i=>$line) $this->denyUnless((float)$line->quantity===(float)$items[$i]['quantity']
            && $line->unit===($items[$i]['unit']??'kos'));
        return [$items,$allocation,$partial];
    }

    /** Count draft reservations and released allocations without mutating stock/order quantities. */
    private function allocationState(int $company,object $order,array $items): array
    {
        $rows=DB::table('delivery_notes')->where('sales_order_id',$order->id)->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->denyUnless($rows->count()<=100);
        $allocated=$released=$tax=array_fill(0,count($items),0);
        $mode=null;$ids=[];$cancelled=[];
        foreach ($rows as $candidate) {
            $this->denyUnless((int)$candidate->company_id===$company &&
                in_array($candidate->status,['synthetic_draft','synthetic_released','synthetic_cancelled'],true));
            $id=(int)$candidate->id;
            if ($candidate->status==='synthetic_cancelled') {
                [$row,$lines]=$this->cancelledDelivery($company,$id);
                [,,$partial]=$this->deliveryItems($company,$row,$lines,$order,$items);
                $this->denyUnless($partial);
                $cancelled[]=$id;
                continue;
            }
            [$row,$lines]=$candidate->status==='synthetic_released'?
                $this->source($company,'delivery_note',$id,'synthetic_released','released'):
                $this->load($company,'delivery_note',$id,'synthetic_draft');
            [,$allocation,$partial]=$this->deliveryItems($company,$row,$lines,$order,$items);
            $this->denyUnless($mode===null || ($mode==='partial' && $partial));
            $mode=$partial?'partial':'whole';
            $ids[]=$id;
            foreach ($allocation as $i=>$q) {
                $allocated[$i]+=$q;
                if ($candidate->status==='synthetic_released') $released[$i]+=$q;
                $tax[$i]+=intdiv($q*$items[$i]['unitCents']*$items[$i]['taxPermille']+500,1000);
                $this->denyUnless($allocated[$i]<=$items[$i]['quantity']);
            }
        }
        $result=[];
        foreach ($items as $i=>$item) {
            $remaining=$item['quantity']-$allocated[$i];
            // Conservative pilot: per-delivery cent rounding must reconcile to original line.
            $this->denyUnless($tax[$i]+intdiv($remaining*$item['unitCents']*$item['taxPermille']+500,1000)===
                intdiv($item['quantity']*$item['unitCents']*$item['taxPermille']+500,1000));
            $result[]=['lineNo'=>$i+1,'ordered'=>$item['quantity'],'reservedDraft'=>$allocated[$i]-$released[$i],
                'released'=>$released[$i],'remaining'=>$remaining,'notYetReleased'=>$item['quantity']-$released[$i]];
        }
        return ['mode'=>$mode,'deliveryIds'=>$ids,'cancelledDeliveryIds'=>$cancelled,'lines'=>$result];
    }

    public function deliveryProgress(int $company,int $actor,int $orderId): array
    {
        return $this->transaction($company,$actor,['orders.read'],function() use($company,$orderId) {
            [$order,$lines,$items]=$this->source($company,'sales_order',$orderId,'synthetic_released','released');
            $this->verifyDerived($company,'sales_order',$order,$lines,$items);
            return ['companyId'=>$company,'salesOrderId'=>$orderId,'syntheticOnly'=>true]+
                $this->allocationState($company,$order,$items);
        });
    }

    public function derivePartialDelivery(int $company,int $actor,int $orderId,string $reference,string $date,array $allocation): array
    {
        return $this->transaction($company,$actor,['orders.read','orders.write'],function() use($company,$actor,$orderId,$reference,$date,$allocation) {
            $this->validDate($date);
            [$order,$orderLines,$items]=$this->source($company,'sales_order',$orderId,'synthetic_released','released');
            $this->verifyDerived($company,'sales_order',$order,$orderLines,$items);
            $state=$this->allocationState($company,$order,$items);
            $this->denyUnless($state['mode']!=='whole' && count($state['deliveryIds'])+count($state['cancelledDeliveryIds'])<100 &&
                $date>=$order->order_date && (bool)preg_match('/^[0-9]{1,12}$/D',$reference) &&
                array_is_list($allocation) && count($allocation)===count($items));
            $number='SYN-DN-'.$reference;
            $this->denyUnless(!DB::table('delivery_notes')->where('company_id',$company)->where('number',$number)->exists());
            $selected=[];
            foreach ($allocation as $i=>$q) {
                $this->denyUnless(is_int($q) && $q>=0 && $q<=$state['lines'][$i]['remaining']);
                if ($q>0) $selected[]=array_replace($items[$i],['quantity'=>$q]);
            }
            [, $lines]=$this->compute($selected);
            $id=DB::table('delivery_notes')->insertGetId(['company_id'=>$company,'partner_id'=>$order->partner_id,
                'sales_order_id'=>$orderId,'number'=>$number,'delivery_date'=>$date,'status'=>'synthetic_draft',
                'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->writeLines('delivery_note','delivery_note_lines','delivery_note_id',$id,$lines);
            $this->event($company,$actor,'delivery_note',$id,'draft_created',
                ['sourceId'=>$orderId,'syntheticOnly'=>true,'allocation'=>$allocation]);
            return $this->previewLocked($company,'delivery_note',$id);
        });
    }

    /** Cancelled partial drafts remain immutable audit evidence, never an invoice source. */
    private function cancelledDelivery(int $company,int $id): array
    {
        [$row,$lines]=$this->load($company,'delivery_note',$id,'synthetic_cancelled');
        $proof=$this->latest($company,'delivery_note',$id,'draft_cancelled');
        $meta=$proof?json_decode($proof->metadata,true,16,JSON_THROW_ON_ERROR):[];
        $this->denyUnless($this->partialProof($company,'delivery_note',$id)!==null &&
            $this->latest($company,'delivery_note',$id,'released')===null &&
            ($meta['fingerprint']??null)===$this->releaseFingerprint($company,'delivery_note',$row,$lines));
        return [$row,$lines];
    }

    private function cancelPartialLocked(int $company,int $actor,int $id,string $expected,string $reason): int
    {
        $this->denyUnless(in_array($reason,['quantity_change','duplicate_draft','no_longer_needed'],true));
        $s=$this->previewLocked($company,'delivery_note',$id);
        $this->denyUnless(hash_equals($s['snapshot'],$expected) &&
            $this->partialProof($company,'delivery_note',$id)!==null &&
            $this->latest($company,'delivery_note',$id,'released')===null);
        [$row]=$this->load($company,'delivery_note',$id,'synthetic_draft');
        $orderId=(int)$row->sales_order_id;
        DB::table('delivery_notes')->where('company_id',$company)->where('id',$id)
            ->where('status','synthetic_draft')->update(['status'=>'synthetic_cancelled','updated_at'=>now()]);
        [$row,$lines]=$this->load($company,'delivery_note',$id,'synthetic_cancelled');
        $this->event($company,$actor,'delivery_note',$id,'draft_cancelled',
            ['previousSnapshot'=>$expected,'reason'=>$reason,'fingerprint'=>$this->releaseFingerprint($company,'delivery_note',$row,$lines)]);
        [$order,,$items]=$this->source($company,'sales_order',$orderId,'synthetic_released','released');
        $this->allocationState($company,$order,$items);
        return $orderId;
    }

    public function cancelPartialDelivery(int $company,int $actor,int $id,string $expected,string $reason): array
    {
        return $this->transaction($company,$actor,['orders.read','orders.write'],function() use($company,$actor,$id,$expected,$reason) {
            $orderId=$this->cancelPartialLocked($company,$actor,$id,$expected,$reason);
            return ['companyId'=>$company,'documentId'=>$id,'salesOrderId'=>$orderId,'kind'=>'delivery_note',
                'status'=>'synthetic_cancelled','syntheticOnly'=>true,'sent'=>false,'posted'=>false];
        });
    }

    /** A replacement has a new reference and a new approval; failure rolls back cancellation too. */
    public function revisePartialDelivery(int $company,int $actor,int $id,string $expected,string $reference,string $date,array $allocation): array
    {
        return $this->transaction($company,$actor,['orders.read','orders.write'],function() use($company,$actor,$id,$expected,$reference,$date,$allocation) {
            $orderId=$this->cancelPartialLocked($company,$actor,$id,$expected,'quantity_change');
            $new=$this->derivePartialDelivery($company,$actor,$orderId,$reference,$date,$allocation);
            $this->event($company,$actor,'delivery_note',$new['documentId'],'draft_replacement',['replacesId'=>$id,'previousSnapshot'=>$expected]);
            return $new+['replacesId'=>$id];
        });
    }

    private function previewLocked(int $company,string $kind,int $id): array
    {
        [$row,$lines,$items]=$this->load($company,$kind,$id,'synthetic_draft');
        $this->verifyDerived($company,$kind,$row,$lines,$items);
        $policy=DocumentApprovalPolicy::forCompany($company);
        $revision=$this->latest($company,$kind,$id,'draft_edited')?->id;
        $parts=[$policy,$row,$lines,$revision];
        $partial=$this->partialProof($company,$kind,$id);
        if ($partial!==null) $parts[]=$partial;
        $crm=$this->crmQuoteProof($company,$kind,$row);
        if ($crm!==null) $parts[]=$crm;
        $mrp=$this->mrpProof($company,$kind,$row,$items);
        if ($mrp!==null) $parts[]=$mrp;
        return ['companyId'=>$company,'documentId'=>$id,'kind'=>$kind,'syntheticOnly'=>true,
            'requiresApproval'=>DocumentApprovalPolicy::requiresApproval($kind,$policy['defaultMode'],$policy['overrides']),
            'policyVersion'=>$policy['version'],'snapshot'=>hash('sha256',json_encode($parts,JSON_THROW_ON_ERROR))];
    }
    /** Narrow browser list. No raw partner details, notes or audit metadata. */
    public function workspace(int $company,int $actor,string $kind,bool $asApprover=false): array
    {
        [$table,,,$prefix,$write,$approval]=$this->mapping($kind);
        return $this->transaction($company,$actor,[$asApprover?$approval:$write],function() use($company,$kind,$table,$prefix,$asApprover) {
            $partners=DB::table('partners')->where('company_id',$company)->where('name','Synthetic issued invoice partner')
                ->where('status','active')->whereNull('tax_number')->whereNull('vat_id')->whereNull('registration_number')
                ->orderBy('id')->limit(50)->pluck('id')->map(fn($id)=>(int)$id)->all();
            $rows=DB::table($table)->where('company_id',$company)->whereIn('partner_id',$partners)
                ->where('number','like',$prefix.'%')->whereIn('status',$asApprover?['synthetic_draft']:
                    ['synthetic_draft','synthetic_released','synthetic_accepted','synthetic_cancelled'])
                ->orderByDesc('id')->limit(100)->get();
            $documents=[];
            foreach ($rows as $row) {
                if (!preg_match('/^'.preg_quote($prefix,'/').'[0-9]{1,16}$/D',(string)$row->number) ||
                    ($row->status==='synthetic_accepted' && $kind!=='quote') ||
                    ($row->status==='synthetic_cancelled' && $kind!=='delivery_note') ||
                    !$this->latest($company,$kind,(int)$row->id,'draft_created')) continue;
                $documents[]=['documentId'=>(int)$row->id,'number'=>$row->number,'status'=>$row->status,
                    'partnerId'=>(int)$row->partner_id];
            }
            return ['companyId'=>$company,'kind'=>$kind,'syntheticOnly'=>true,'partnerIds'=>$partners,'documents'=>$documents];
        });
    }

    public function detail(int $company,int $actor,string $kind,int $id,bool $asApprover=false): array
    {
        $map=$this->mapping($kind);
        return $this->transaction($company,$actor,[$map[$asApprover?5:4]],function() use($company,$kind,$id,$asApprover) {
            $row=DB::table($this->mapping($kind)[0])->where('company_id',$company)->where('id',$id)->lockForUpdate()->first();
            $this->denyUnless($row!==null && in_array($row->status,['synthetic_draft','synthetic_released','synthetic_accepted','synthetic_cancelled'],true) &&
                (!$asApprover || $row->status==='synthetic_draft') &&
                ($row->status!=='synthetic_accepted' || $kind==='quote') &&
                ($row->status!=='synthetic_cancelled' || $kind==='delivery_note'));
            $state=$row->status;
            [$row,$lines,$items]=match($state) {
                'synthetic_draft'=>$this->load($company,$kind,$id,$state),
                'synthetic_cancelled'=>[...$this->cancelledDelivery($company,$id),[]],
                default=>$this->source($company,$kind,$id,$state,$state==='synthetic_accepted'?'customer_acceptance_simulated':'released'),
            };
            $this->verifyDerived($company,$kind,$row,$lines,$items);
            $draft=$state==='synthetic_draft'?$this->previewLocked($company,$kind,$id):null;
            $approval=$draft?$this->latest($company,$kind,$id,'approved'):null;
            $approved=$approval && (json_decode($approval->metadata,true)['snapshot']??null)===$draft['snapshot'];
            $sourceId=match($kind) {
                'sales_order'=>(int)$row->quote_id,'delivery_note'=>(int)$row->sales_order_id,
                'proforma_invoice'=>(int)(json_decode($this->latest($company,$kind,$id,'draft_created')->metadata,true)['sourceId']??0),
                default=>null,
            };
            $date=match($kind) {
                'quote','proforma_invoice'=>(string)$row->issue_date,'delivery_note'=>(string)$row->delivery_date,
                default=>(string)$row->order_date,
            };
            $until=match($kind) {
                'quote','proforma_invoice'=>(string)$row->valid_until,'purchase_order'=>(string)$row->expected_delivery_date,
                default=>null,
            };
            $totals=null;
            if ($kind==='delivery_note') {
                $items=$lines->map(fn($line)=>['quantity'=>(int)$line->quantity]+($line->unit==='kos'?[]:['unit'=>$line->unit]))->all();
            } else [$totals]=$this->compute($items);
            return ['companyId'=>$company,'kind'=>$kind,'documentId'=>$id,'syntheticOnly'=>true,
                'number'=>$row->number,'status'=>$state,'partnerId'=>(int)$row->partner_id,'sourceId'=>$sourceId,
                'date'=>$date,'until'=>$until,'items'=>$items,'totals'=>$totals,'snapshot'=>$draft['snapshot']??null,
                'requiresApproval'=>$draft['requiresApproval']??null,'approvalRecorded'=>(bool)$approved,
                'editable'=>$state==='synthetic_draft' && in_array($kind,['quote','purchase_order'],true) && $this->crmQuoteProof($company,$kind,$row)===null,
                'partialAllocation'=>$kind==='delivery_note'?($this->partialProof($company,$kind,$id)[1]['allocation']??null):null,
                'replacesId'=>$kind==='delivery_note'?(json_decode($this->latest($company,$kind,$id,'draft_replacement')?->metadata??'{}',true)['replacesId']??null):null,
                'sent'=>false,'posted'=>false];
        });
    }

    public function preview(int $company,int $actor,string $kind,int $id,bool $asApprover=false): array
    {
        $map=$this->mapping($kind);
        return $this->transaction($company,$actor,[$map[$asApprover?5:4]],fn()=>$this->previewLocked($company,$kind,$id));
    }
    public function createDraft(int $company,int $actor,string $kind,int $partner,string $reference,string $date,string $until,array $items): array
    {
        $this->denyUnless($kind!=='purchase_order'||preg_match('/^97[0-9]{10}$/D',$reference)!==1);
        return $this->createDraftInternal($company,$actor,$kind,$partner,$reference,$date,$until,$items,null);
    }

    /** Recompute the MRP proposal inside the same transaction as the draft. */
    public function createMrpPurchaseDraft(int $company,int $actor,array $demands,int $product,int $warehouse,int $location,
        string $reference,string $date,int $taxPermille,string $expected): array
    {
        $this->denyUnless(\App\Application\CRM\CrmQaDatabase::allowed() &&
            preg_match('/^97[0-9]{10}$/D',$reference)===1);
        return $this->transaction($company,$actor,['procurement.write','procurement.read'],function() use($company,$actor,$demands,$product,$warehouse,$location,$reference,$date,$taxPermille,$expected) {
            $proposal=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class)->qaMrpPurchaseProposal(
                $company,$actor,$demands,$product,$warehouse,$location,$reference,$date,$taxPermille);
            $this->denyUnless(hash_equals($proposal['snapshot'],$expected));
            // Prevent repeated conversion of the same shortage or overlapping demand set.
            $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','purchase_order')
                ->where('event_type','synthetic_commercial.mrp_source')->limit(201)->get();
            $this->denyUnless($rows->count()<200);
            foreach ($rows as $r) {
                $m=json_decode($r->metadata,true,32,JSON_THROW_ON_ERROR);
                $prior=$m['proposal'];
                $this->denyUnless(($prior['productId']!==$product || $prior['warehouseId']!==$warehouse ||
                    $prior['locationId']!==$location) ||
                    !array_intersect($prior['demandReferences'],$proposal['demandReferences']));
            }
            return $this->createDraftInternal($company,$actor,'purchase_order',$proposal['partnerId'],$reference,
                $date,$proposal['deliveryDate'],[$proposal['item']],$proposal);
        });
    }

    private function createDraftInternal(int $company,int $actor,string $kind,int $partner,string $reference,string $date,string $until,array $items,?array $mrp): array
    {
        $this->denyUnless(in_array($kind,['quote','purchase_order'],true));
        [$table,$lt,$fk,$prefix,$write]=$this->mapping($kind);
        return $this->transaction($company,$actor,[$write],function() use($company,$actor,$kind,$partner,$reference,$date,$until,$items,$table,$lt,$fk,$prefix,$mrp) {
            $this->partner($company,$partner);$this->validDate($date);$this->validDate($until);
            $this->denyUnless($until>=$date && (bool)preg_match('/^[0-9]{1,12}$/D',$reference));
            $this->denyUnless($kind!=='quote'||preg_match('/^98[0-9]{10}$/D',$reference)!==1);
            $number=$prefix.$reference;
            $this->denyUnless(!DB::table($table)->where('company_id',$company)->where('number',$number)->exists());
            [$totals,$lines]=$this->compute($items);
            $dates=$kind==='quote'?['issue_date'=>$date,'valid_until'=>$until]:['order_date'=>$date,'expected_delivery_date'=>$until];
            $id=DB::table($table)->insertGetId($totals+$dates+['company_id'=>$company,'partner_id'=>$partner,'number'=>$number,
                'currency'=>'EUR','status'=>'synthetic_draft','created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->writeLines($kind,$lt,$fk,$id,$lines);
            $this->event($company,$actor,$kind,$id,'draft_created',['syntheticOnly'=>true]);
            if ($mrp!==null) $this->event($company,$actor,$kind,$id,'mrp_source',['proposal'=>$mrp,'documentId'=>$id]);
            return $this->previewLocked($company,$kind,$id);
        });
    }
    private function writeLines(string $kind,string $table,string $fk,int $id,array $lines): void
    {
        foreach ($lines as $line) {
            if ($kind==='purchase_order') {
                $this->denyUnless($line['unit']==='kos');
                $line['ordered_quantity']=$line['quantity'];unset($line['quantity'],$line['discount_percent']);
            }
            if ($kind==='delivery_note') $line=array_intersect_key($line,array_flip(['line_no','description','quantity','unit']));
            DB::table($table)->insert($line+[$fk=>$id,'created_at'=>now(),'updated_at'=>now()]);
        }
    }
    public function editDraft(int $company,int $actor,string $kind,int $id,string $expected,string $date,string $until,array $items): array
    {
        $this->denyUnless(in_array($kind,['quote','purchase_order'],true));
        [$table,$lt,$fk,,$write]=$this->mapping($kind);
        return $this->transaction($company,$actor,[$write],function() use($company,$actor,$kind,$id,$expected,$date,$until,$items,$table,$lt,$fk) {
            $s=$this->previewLocked($company,$kind,$id);
            [$current]=$this->load($company,$kind,$id,'synthetic_draft');
            $this->denyUnless($this->crmQuoteProof($company,$kind,$current)===null &&
                ($kind!=='purchase_order'||preg_match('/^SYN-PO-97[0-9]{10}$/D',$current->number)!==1) &&
                hash_equals($s['snapshot'],$expected));
            $this->validDate($date);$this->validDate($until);$this->denyUnless($until>=$date);
            [$totals,$lines]=$this->compute($items);
            $dates=$kind==='quote'?['issue_date'=>$date,'valid_until'=>$until]:['order_date'=>$date,'expected_delivery_date'=>$until];
            DB::table($table)->where('company_id',$company)->where('id',$id)->update($totals+$dates+['updated_at'=>now()]);
            DB::table($lt)->where($fk,$id)->delete();
            $this->writeLines($kind,$lt,$fk,$id,$lines);
            $this->event($company,$actor,$kind,$id,'draft_edited',['previousSnapshot'=>$expected]);
            return $this->previewLocked($company,$kind,$id);
        });
    }
    public function approve(int $company,int $actor,string $kind,int $id,string $expected): void
    {
        $map=$this->mapping($kind);
        $this->transaction($company,$actor,[$map[5]],function() use($company,$actor,$kind,$id,$expected) {
            $s=$this->previewLocked($company,$kind,$id);
            $this->denyUnless($s['requiresApproval'] && hash_equals($s['snapshot'],$expected));
            $prior=$this->latest($company,$kind,$id,'approved');
            if ($prior && (int)$prior->actor_user_id===$actor &&
                (json_decode($prior->metadata,true)['snapshot']??null)===$expected) return;
            $this->event($company,$actor,$kind,$id,'approved',$s);
        });
    }
    public function release(int $company,int $actor,string $kind,int $id,string $expected): array
    {
        [$table,,,,$write,$approval]=$this->mapping($kind);
        return $this->transaction($company,$actor,[$write],function() use($company,$actor,$kind,$id,$expected,$table,$approval) {
            $s=$this->previewLocked($company,$kind,$id);
            $this->denyUnless(hash_equals($s['snapshot'],$expected));
            if ($s['requiresApproval']) {
                $prior=$this->latest($company,$kind,$id,'approved');
                $this->denyUnless($prior!==null && (json_decode($prior->metadata,true)['snapshot']??null)===$expected);
                $this->permission($company,(int)$prior->actor_user_id,$approval);
            }
            [$row]=$this->load($company,$kind,$id,'synthetic_draft');
            DB::table($table)->where('company_id',$company)->where('id',$id)->update(['status'=>'synthetic_released','updated_at'=>now()]);
            [$row,$lines]=$this->load($company,$kind,$id,'synthetic_released');
            $this->event($company,$actor,$kind,$id,'released',$s+['fingerprint'=>$this->releaseFingerprint($company,$kind,$row,$lines)]);
            return ['documentId'=>$id,'kind'=>$kind,'syntheticOnly'=>true,'status'=>'synthetic_released','sent'=>false,'posted'=>false];
        });
    }
    private function source(int $company,string $kind,int $id,string $state,string $event): array
    {
        $loaded=$this->load($company,$kind,$id,$state);
        $proof=$this->latest($company,$kind,$id,$event);
        $metadata=$proof?json_decode($proof->metadata,true,16,JSON_THROW_ON_ERROR):[];
        $policy=DocumentApprovalPolicy::forCompany($company);
        $this->denyUnless(($metadata['policyVersion']??null)===$policy['version'] &&
            ($metadata['fingerprint']??null)===$this->releaseFingerprint($company,$kind,$loaded[0],$loaded[1]));
        return $loaded;
    }
    public function simulateCustomerAcceptance(int $company,int $actor,int $quote): void
    {
        $this->transaction($company,$actor,['quotes.write'],function() use($company,$actor,$quote) {
            $this->source($company,'quote',$quote,'synthetic_released','released');
            DB::table('quotes')->where('company_id',$company)->where('id',$quote)->update(['status'=>'synthetic_accepted','updated_at'=>now()]);
            [$row,$lines]=$this->load($company,'quote',$quote,'synthetic_accepted');
            $this->event($company,$actor,'quote',$quote,'customer_acceptance_simulated',[
                'policyVersion'=>DocumentApprovalPolicy::forCompany($company)['version'],'fingerprint'=>$this->releaseFingerprint($company,'quote',$row,$lines)]);
        });
    }
    public function deriveDraft(int $company,int $actor,string $kind,int $sourceId,string $date): array
    {
        $this->denyUnless(in_array($kind,['proforma_invoice','sales_order','delivery_note'],true));
        [$table,$lt,$fk,$prefix,$write]=$this->mapping($kind);
        $permissions=in_array($kind,['proforma_invoice','sales_order'],true)?['quotes.read',$write]:['orders.read',$write];
        return $this->transaction($company,$actor,$permissions,function() use($company,$actor,$kind,$sourceId,$date,$table,$lt,$fk,$prefix) {
            $this->validDate($date);
            if ($kind==='proforma_invoice') {
                [$source,,$items]=$this->source($company,'quote',$sourceId,'synthetic_accepted','customer_acceptance_simulated');
                $this->denyUnless($date>=$source->issue_date && $date<=$source->valid_until);
                $link=['issue_date'=>$date,'valid_until'=>$source->valid_until];
            } elseif ($kind==='sales_order') {
                [$source,,$items]=$this->source($company,'quote',$sourceId,'synthetic_accepted','customer_acceptance_simulated');
                $this->denyUnless($date>=$source->issue_date && $date<=$source->valid_until);
                $link=['quote_id'=>$sourceId,'order_date'=>$date];
            } else {
                [$source,,$items]=$this->source($company,'sales_order',$sourceId,'synthetic_released','released');
                $this->source($company,'quote',(int)$source->quote_id,'synthetic_accepted','customer_acceptance_simulated');
                $this->denyUnless($date>=$source->order_date);
                $link=['sales_order_id'=>$sourceId,'delivery_date'=>$date];
            }
            if ($kind==='proforma_invoice') {
                $this->denyUnless(!DB::table($table)->where('company_id',$company)->where('number',$prefix.$sourceId)->exists());
            } else {
                $linkKey=$kind==='sales_order'?'quote_id':'sales_order_id';
                $this->denyUnless(!DB::table($table)->where('company_id',$company)->where($linkKey,$sourceId)->exists());
            }
            [$totals,$lines]=$this->compute($items);
            $header=$kind!=='delivery_note'?$totals+['currency'=>'EUR']:[];
            $id=DB::table($table)->insertGetId($header+$link+['company_id'=>$company,'partner_id'=>$source->partner_id,
                'number'=>$prefix.$sourceId,'status'=>'synthetic_draft','created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->writeLines($kind,$lt,$fk,$id,$lines);
            $this->event($company,$actor,$kind,$id,'draft_created',['sourceId'=>$sourceId,'syntheticOnly'=>true]);
            return $this->previewLocked($company,$kind,$id);
        });
    }
    /** Synthetic screen-mark evidence; never creates a receipt, verifies identity or signs a legal document. */
    private function screenMark(array $strokes): array
    {
        $this->denyUnless(array_is_list($strokes) && count($strokes)>=1 && count($strokes)<=16);
        $count=0;$distance=0;
        foreach ($strokes as $stroke) {
            $this->denyUnless(is_array($stroke) && array_is_list($stroke) && count($stroke)>=2);
            $previous=null;
            foreach ($stroke as $point) {
                $this->denyUnless(is_array($point) && array_is_list($point) && count($point)===2 &&
                    is_int($point[0]) && is_int($point[1]) && min($point)>=0 && max($point)<=1000);
                if ($previous!==null) $distance+=abs($point[0]-$previous[0])+abs($point[1]-$previous[1]);
                $previous=$point;
                $this->denyUnless(++$count<=512);
            }
        }
        $this->denyUnless($distance>=80);
        return $strokes;
    }

    private function evidenceDocument(int $company,int $delivery): array
    {
        $source=$this->handoffLocked($company,$delivery,true);
        $units=array_map(fn($i)=>$i['unit']??'kos',$source['items']);
        $note=DB::table('delivery_notes')->where('company_id',$company)->where('id',$delivery)->first();
        return ['companyId'=>$company,'deliveryId'=>$delivery,'number'=>$note->number,
            'salesOrderId'=>$source['salesOrderId'],'date'=>$source['deliveryDate'],
            'quantities'=>array_column($source['items'],'quantity'),'sourceFingerprint'=>$source['sourceFingerprint']]
            +(in_array('m²',$units,true)?['units'=>$units]:[]);
    }

    private function screenEvidenceLocked(int $company,int $delivery,array $document): ?array
    {
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','delivery_note')
            ->where('entity_id',(string)$delivery)->where('event_type','synthetic_commercial.screen_mark_recorded')->limit(2)->get();
        $this->denyUnless($events->count()<=1);
        $event=$events->first();
        if (!$event) return null;
        $meta=json_decode($event->metadata,true,16,JSON_THROW_ON_ERROR);
        $this->denyUnless(is_array($meta) && ($meta['document']??null)===$document &&
            ($meta['actorId']??null)===(int)$event->actor_user_id && is_array($meta['strokes']??null));
        $this->screenMark($meta['strokes']);
        $hash=$meta['evidenceSha256']??null;unset($meta['evidenceSha256']);
        $this->denyUnless(is_string($hash) && hash_equals($hash,hash('sha256',json_encode($meta,JSON_THROW_ON_ERROR))));
        return $meta+['evidenceSha256'=>$hash];
    }

    public function screenEvidence(int $company,int $actor,int $delivery): array
    {
        return $this->transaction($company,$actor,['orders.read','orders.write'],function() use($company,$delivery) {
            $document=$this->evidenceDocument($company,$delivery);
            return ['companyId'=>$company,'deliveryId'=>$delivery,'syntheticOnly'=>true,'document'=>$document,
                'evidence'=>$this->screenEvidenceLocked($company,$delivery,$document),'receiptSigned'=>false,'qualified'=>false];
        });
    }

    public function recordScreenEvidence(int $company,int $actor,int $delivery,string $expected,array $strokes): array
    {
        return $this->transaction($company,$actor,['orders.read','orders.write'],function() use($company,$actor,$delivery,$expected,$strokes) {
            $document=$this->evidenceDocument($company,$delivery);
            $this->denyUnless(hash_equals($document['sourceFingerprint'],$expected));
            $strokes=$this->screenMark($strokes);
            $prior=$this->screenEvidenceLocked($company,$delivery,$document);
            if ($prior!==null) {
                $this->denyUnless($prior['actorId']===$actor && $prior['strokes']===$strokes);
                $evidence=$prior;
            } else {
                $evidence=['format'=>'finai-synthetic-screen-mark-v1','document'=>$document,'actorId'=>$actor,
                    'recordedAt'=>now()->utc()->format('Y-m-d\TH:i:s\Z'),'strokes'=>$strokes,
                    'syntheticOnly'=>true,'receiptSigned'=>false,'qualified'=>false];
                $evidence['evidenceSha256']=hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR));
                $this->event($company,$actor,'delivery_note',$delivery,'screen_mark_recorded',$evidence);
            }
            return ['companyId'=>$company,'deliveryId'=>$delivery,'syntheticOnly'=>true,'document'=>$document,
                'evidence'=>$evidence,'receiptSigned'=>false,'qualified'=>false];
        });
    }

    /** Existing single-line contract remains byte-for-byte compatible. */
    public function inventorySourceProof(int $company,int $actor,string $kind,int $id): array
    {
        $proof=$this->inventoryBatchSourceProof($company,$actor,$kind,$id);
        $this->denyUnless(count($proof['items'])===1 && !isset($proof['mrpMapping']));
        return ['companyId'=>$company,'kind'=>$kind,'documentId'=>$id,'item'=>$proof['items'][0],
            'sourceFingerprint'=>$proof['sourceFingerprint'],'syntheticOnly'=>true];
    }

    public function inventoryBatchSourceProof(int $company,int $actor,string $kind,int $id): array
    {
        $this->denyUnless(in_array($kind,['purchase_order','delivery_note','sales_order'],true) && $id>0);
        $permission=$kind==='purchase_order'?'procurement.read':'orders.read';
        return $this->transaction($company,$actor,[$permission],function() use($company,$kind,$id) {
            if (in_array($kind,['purchase_order','sales_order'],true)) {
                [$row,$lines,$items]=$this->source($company,$kind,$id,'synthetic_released','released');
                $this->verifyDerived($company,$kind,$row,$lines,$items);
                $fingerprint=$this->releaseFingerprint($company,$kind,$row,$lines);
            } else {
                $source=$this->handoffLocked($company,$id);
                $items=$source['items'];$fingerprint=$source['sourceFingerprint'];
            }
            $this->denyUnless(array_is_list($items) && count($items)>=1 && count($items)<=100);
            $this->denyUnless(array_column($items,'unit')===[]);
            $proof=['companyId'=>$company,'kind'=>$kind,'documentId'=>$id,'items'=>$items,
                'sourceFingerprint'=>$fingerprint,'syntheticOnly'=>true];
            if ($kind==='purchase_order' && ($mrp=$this->mrpProof($company,$kind,$row,$items))!==null)
                $proof['mrpMapping']=[['product'=>$mrp['productId'],'warehouse'=>$mrp['warehouseId'],'location'=>$mrp['locationId']]];
            return $proof;
        });
    }

    /** DMS source proof: existing read permission plus write permission for archival. */
    public function archiveSourceProof(int $company,int $actor,string $kind,int $id,bool $write): array
    {
        if (in_array($kind,['quote_released','quote_accepted','proforma_invoice'],true)) {
            return $this->transaction($company,$actor,$write?['quotes.read','quotes.write']:['quotes.read'],function() use($company,$kind,$id,$write) {
                $base=$kind==='proforma_invoice'?$kind:'quote';
                $state=$kind==='quote_accepted'?'synthetic_accepted':'synthetic_released';
                $event=$kind==='quote_accepted'?'customer_acceptance_simulated':'released';
                $current=DB::table('quotes')->where('company_id',$company)->where('id',$id)->value('status');
                if ($kind==='quote_released' && $current==='synthetic_accepted') {
                    // Historic released evidence may be read, never generated retrospectively.
                    $this->denyUnless(!$write);
                    [$row,$lines,$items]=$this->source($company,'quote',$id,'synthetic_accepted','customer_acceptance_simulated');
                    $release=$this->latest($company,'quote',$id,'released');
                    $accept=$this->latest($company,'quote',$id,'customer_acceptance_simulated');
                    $meta=$release?json_decode($release->metadata,true,16,JSON_THROW_ON_ERROR):[];
                    $fingerprint=$meta['fingerprint']??null;
                    $this->denyUnless($release!==null && $accept!==null && (int)$release->id<(int)$accept->id &&
                        ($meta['policyVersion']??null)===DocumentApprovalPolicy::forCompany($company)['version'] &&
                        is_string($fingerprint) && preg_match('/^[a-f0-9]{64}$/D',$fingerprint)===1);
                    return ['companyId'=>$company,'kind'=>$kind,'documentId'=>$id,'items'=>$items,
                        'sourceFingerprint'=>$fingerprint,'syntheticOnly'=>true,'historicalOnly'=>true];
                }
                [$row,$lines,$items]=$this->source($company,$base,$id,$state,$event);
                $this->verifyDerived($company,$base,$row,$lines,$items);
                return ['companyId'=>$company,'kind'=>$kind,'documentId'=>$id,'items'=>$items,
                    'sourceFingerprint'=>$this->releaseFingerprint($company,$base,$row,$lines),'syntheticOnly'=>true];
            });
        }
        $this->denyUnless(in_array($kind,['purchase_order','sales_order','delivery_note'],true));
        $read=$kind==='purchase_order'?'procurement.read':'orders.read';
        $permissions=$write?[$read,$this->mapping($kind)[4]]:[$read];
        return $this->transaction($company,$actor,$permissions,
            fn()=>$this->inventoryBatchSourceProof($company,$actor,$kind,$id));
    }

    /** A reviewed handoff, not an invoice, actual receipt or financial event. */
    public function invoiceHandoff(int $company,int $actor,int $delivery): array
    {
        return $this->transaction($company,$actor,['orders.read','invoices.write'],fn()=>$this->handoffLocked($company,$delivery));
    }

    /** Internal invoice verification; returns no additional data to an HTTP caller. */
    public function invoiceSourceProof(int $company,int $actor,int $delivery,string $permission): array
    {
        $this->denyUnless(in_array($permission,['invoices.write','invoices.approve','invoices.read'],true));
        return $this->transaction($company,$actor,[$permission],fn()=>$this->handoffLocked($company,$delivery));
    }

    private function handoffLocked(int $company,int $delivery,bool $fieldReview=false): array
    {
            [$note,$noteLines]=$this->source($company,'delivery_note',$delivery,'synthetic_released','released');
            $this->verifyDerived($company,'delivery_note',$note,$noteLines,[]);
            [$order,,$items]=$this->source($company,'sales_order',(int)$note->sales_order_id,'synthetic_released','released');
            [$quote]=$this->source($company,'quote',(int)$order->quote_id,'synthetic_accepted','customer_acceptance_simulated');
            [$items,,$partial]=$this->deliveryItems($company,$note,$noteLines,$order,$items);
            if (!$fieldReview) $this->denyUnless(array_column($items,'unit')===[]);
            [$totals]=$this->compute($items);
            $parts=[$note,$noteLines,$order,$quote];
            $crm=$this->crmQuoteProof($company,'quote',$quote);
            if ($crm!==null) $parts[]=$crm;
            if ($partial) $parts[]=$this->partialProof($company,'delivery_note',$delivery);
            return ['companyId'=>$company,'quoteId'=>(int)$quote->id,'salesOrderId'=>(int)$order->id,
                'deliveryNoteId'=>$delivery,'partnerId'=>(int)$note->partner_id,'items'=>$items,'totals'=>$totals,
                'deliveryDate'=>(string)$note->delivery_date,'partial'=>$partial,'sourceFingerprint'=>hash('sha256',json_encode($parts,JSON_THROW_ON_ERROR)),
                'syntheticOnly'=>true,'invoiceCreated'=>false,'receiptSigned'=>false,'sent'=>false,'posted'=>false]+
                ($crm===null?[]:['crmSource'=>$crm[1]]);
    }
}
