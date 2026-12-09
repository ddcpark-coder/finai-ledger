<?php

namespace App\Application\Procurement;

use App\Application\CRM\CrmQaDatabase;
use App\Application\Inventory\SyntheticWarehouseTransfer;
use App\Application\Documents\SyntheticCommercialDocumentChain;
use App\Domain\Accounting\BalanceCalculator;
use Illuminate\Support\Facades\DB;

/** Separate bounded QA match; never calls the legacy aggregate matching or receipt writer. */
final class SyntheticPurchaseInvoiceMatch
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Synthetic purchase match refused.');
    }
    private function permission(int $company,int $actor,string $permission): void
    {
        $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
            ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
            ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
            ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
    }
    private function units(mixed $value,int $scale): int
    {
        $s=(string)$value;
        $this->require(preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,4})?$/D',$s)===1);
        [$whole,$fraction]=array_pad(explode('.',$s,2),2,'');
        $digits=strlen((string)$scale)-1;
        $this->require(strlen(rtrim($fraction,'0'))<=$digits);
        return (int)$whole*$scale+(int)str_pad(substr($fraction,0,$digits),$digits,'0');
    }
    public function match(int $company,int $actor,int $orderId,int $invoiceId,string $action='preview',?string $expected=null): array
    {
        $this->require(CrmQaDatabase::allowed() && config('finai.synthetic_commercial_chain_enabled',false) &&
            $orderId>0 && $invoiceId>0 && in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$actor,$orderId,$invoiceId,$action,$expected) {
            $this->require(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first()!==null);
            $this->permission($company,$actor,'invoices.read');
            if ($action==='apply') $this->permission($company,$actor,'procurement.write');
            $receipt=app(SyntheticWarehouseTransfer::class)->qaPurchaseReceiptEvidence($company,$actor,$orderId);
            $order=DB::table('purchase_orders')->where('company_id',$company)->where('id',$orderId)->first();
            $invoice=DB::table('incoming_invoices')->where('company_id',$company)->where('id',$invoiceId)->first();
            $this->require($order!==null && $invoice!==null && (int)$invoice->partner_id===(int)$order->partner_id &&
                $invoice->status==='synthetic_purchase_review' && $invoice->source_type==='synthetic_purchase_qa' &&
                $invoice->currency==='EUR' && $invoice->journal_id===null && $invoice->approved_by===null && $invoice->approved_at===null &&
                preg_match('/^SYN-PUR-INV-[0-9]{1,12}$/D',(string)$invoice->invoice_number)===1);
            foreach ([$invoice->issue_date,$invoice->due_date] as $date)
                $this->require(is_string($date) && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date)===1 &&
                    checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
            $this->require($invoice->issue_date>=$order->order_date && $invoice->due_date>=$invoice->issue_date &&
                DB::table('incoming_invoices')->where('company_id',$company)->where('partner_id',$invoice->partner_id)
                    ->where('invoice_number',$invoice->invoice_number)->count()===1);
            $doc=DB::table('documents')->where('company_id',$company)->where('id',$invoice->document_id)
                ->where('kind','synthetic_purchase_invoice')->where('original_name','synthetic-only.pdf')
                ->where('storage_path','synthetic-only/no-real-file')->first();
            $this->require($doc!==null && DB::table('incoming_invoices')->where('document_id',$doc->id)->count()===1);
            $items=$receipt['source']['items'];
            $lines=DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$invoiceId)->orderBy('line_no')->limit(101)->get();
            $this->require(count($lines)===count($items));
            $net=$tax=0;$orderedNet=$orderedTax=0;$details=[];$variance=false;$incomplete=false;
            foreach ($items as $i=>$item) {
                $line=$lines[$i];$q=$this->units($line->quantity,1);$u=$this->units($line->unit_price,100);$rate=$this->units($line->tax_rate,10);
                $this->require($q>0 && $q<=10000 && $u>0 && $u<=100000000 && in_array($rate,[0,95,220],true) &&
                    (int)$line->line_no===$i+1 && $line->description==='Synthetic purchase invoice line' &&
                    $line->tax_code_id===null && $line->suggested_account_id===null && $line->cost_center_id===null);
                $n=$q*$u;$t=intdiv($n*$rate+500,1000);$on=$item['quantity']*$item['unitCents'];$ot=intdiv($on*$item['taxPermille']+500,1000);
                $this->require($this->units($line->net_amount,100)===$n && $this->units($line->tax_amount,100)===$t &&
                    $this->units($line->gross_amount,100)===$n+$t);
                $net+=$n;$tax+=$t;$orderedNet+=$on;$orderedTax+=$ot;
                $different=$q!==$item['quantity'] || $u!==$item['unitCents'] || $rate!==$item['taxPermille'];
                $variance=$variance||$different;$incomplete=$incomplete||$receipt['received'][$i]!==$item['quantity'];
                $details[]=['lineNo'=>$i+1,'orderedQuantity'=>$item['quantity'],'receivedQuantity'=>$receipt['received'][$i],
                    'invoicedQuantity'=>$q,'orderedNetCents'=>$on,'invoiceNetCents'=>$n,'invoiceTaxCents'=>$t,'variance'=>$different];
            }
            $this->require($this->units($invoice->net_amount,100)===$net && $this->units($invoice->tax_amount,100)===$tax &&
                $this->units($invoice->gross_amount,100)===$net+$tax);
            $status=$variance?'variance':($incomplete?'awaiting_receipts':'matched');
            $body=['companyId'=>$company,'orderId'=>$orderId,'invoiceId'=>$invoiceId,'partnerId'=>(int)$order->partner_id,
                'status'=>$status,'lines'=>$details,'netCents'=>$net,'taxCents'=>$tax,'grossCents'=>$net+$tax,
                'netVarianceCents'=>$net-$orderedNet,'grossVarianceCents'=>$net+$tax-$orderedNet-$orderedTax,
                'receiptSnapshot'=>$receipt['snapshot'],'invoiceFingerprint'=>hash('sha256',json_encode([$invoice,$doc,$lines],JSON_THROW_ON_ERROR)),
                'syntheticOnly'=>true,'postingAllowed'=>false,'paymentAllowed'=>false,'stockChanged'=>false];
            $snapshot=hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));
            $rows=DB::table('purchase_invoice_matches')->where(fn($q)=>$q->where('purchase_order_id',$orderId)->orWhere('incoming_invoice_id',$invoiceId))
                ->limit(2)->get();
            if ($rows->isNotEmpty()) {
                $old=$rows->first();
                $this->require($rows->count()===1 && (int)$old->purchase_order_id===$orderId && (int)$old->incoming_invoice_id===$invoiceId &&
                    $old->status==='synthetic_matched' && json_decode($old->details_json,true,32,JSON_THROW_ON_ERROR)===$body+['snapshot'=>$snapshot]);
                $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_purchase_match')
                    ->where('entity_id',(string)$old->id)->where('event_type','synthetic_purchase.matched')->limit(2)->get();
                $this->require($events->count()===1 && (int)$events->first()->actor_user_id===(int)$old->reviewed_by &&
                    json_decode($events->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['snapshot'=>$snapshot]);
                if ($action==='apply') $this->require(hash_equals($snapshot,$expected));
                return $body+['snapshot'=>$snapshot,'matchId'=>(int)$old->id,'replayed'=>true];
            }
            if ($action==='preview') return $body+['snapshot'=>$snapshot,'matchId'=>null,'replayed'=>false];
            $this->require($status==='matched' && hash_equals($snapshot,$expected));
            $id=DB::table('purchase_invoice_matches')->insertGetId(['purchase_order_id'=>$orderId,'incoming_invoice_id'=>$invoiceId,
                'status'=>'synthetic_matched','quantity_variance'=>0,'price_variance'=>0,'total_variance'=>0,
                'details_json'=>json_encode($body+['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),
                'reviewed_by'=>$actor,'reviewed_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_purchase_match',
                'entity_id'=>(string)$id,'event_type'=>'synthetic_purchase.matched','metadata'=>json_encode(['snapshot'=>$snapshot]),'created_at'=>now()]);
            return $body+['snapshot'=>$snapshot,'matchId'=>$id,'replayed'=>false];
        },1);
    }
}
