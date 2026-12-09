<?php

namespace App\Application\IssuedInvoices;

use App\Domain\Documents\DocumentApprovalPolicy;
use App\Application\Documents\SyntheticCommercialDocumentChain;
use App\Domain\IssuedInvoices\IssuedInvoiceValidator;
use Illuminate\Support\Facades\DB;

/** Application-only pilot. No public route, outbound delivery or ledger posting. */
final class SyntheticPolicyInvoiceIssue
{
    public function __construct(private IssueInvoice $issue) {}

    private function guard(int $companyId,int $actorId,string $permission): void
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_issued_invoice_policy_enabled',false))
            throw new \DomainException('Synthetic invoice issue is disabled.');
        if (!DB::table('company_user as m')
            ->join('companies as c','c.id','=','m.company_id')
            ->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')
            ->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')
            ->where('m.company_id',$companyId)->where('m.user_id',$actorId)
            ->where('m.status','active')->where('c.active',true)->where('u.active',true)
            ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
            ->where(function($q): void {
                $q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at');
            })->exists()) throw new \DomainException('Invoice action not permitted.');
    }

    private function snapshot(int $companyId,int $invoiceId,int $actorId,string $permission): array
    {
        if (!DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first())
            throw new \DomainException('Company unavailable.');
        // Establish the consistent read only after acquiring the company lock.
        $this->guard($companyId,$actorId,$permission);
        $policy=DocumentApprovalPolicy::forCompany($companyId);
        $invoice=DB::table('issued_invoices')->where('company_id',$companyId)
            ->where('id',$invoiceId)->lockForUpdate()->first();
        if (!$invoice || $invoice->status!=='draft' || $invoice->number!==null ||
            $invoice->journal_id!==null || $invoice->sent_at!==null || $invoice->paid_at!==null ||
            $invoice->issued_by!==null || $invoice->issued_at!==null || $invoice->currency!=='EUR' ||
            !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->external_ref) ||
            !DB::table('partners')->where('id',$invoice->partner_id)->where('company_id',$companyId)->exists())
            throw new \DomainException('Only linked synthetic drafts are allowed.');
        $this->syntheticPartner($companyId,(int)$invoice->partner_id);
        IssuedInvoiceValidator::assertReadyToIssue((array)$invoice);
        $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)
            ->orderBy('line_no')->limit(101)->lockForUpdate()->get();
        if ($lines->count()<1 || $lines->count()>100)
            throw new \DomainException('Invalid synthetic line count.');
        foreach ($lines as $line) {
            if ($line->description!=='Synthetic invoice line' || $line->tax_code_id!==null ||
                $line->revenue_account_id!==null || $line->cost_center_id!==null)
                throw new \DomainException('Non-synthetic invoice line.');
        }
        IssuedInvoiceValidator::assertTotals((array)$invoice,$lines->map(fn($l)=>(array)$l));
        $sourceProof=$this->verifyLinkedSource($companyId,$actorId,$permission,$invoice,$lines);
        $recurring=$this->verifyRecurringDraft($companyId,$actorId,$invoice,$lines);
        $year=(int)substr((string)$invoice->issue_date,0,4);
        $sequence=DB::table('invoice_sequences')->where('company_id',$companyId)
            ->where('key','sales_invoice')->where('year',$year)->lockForUpdate()->first();
        if (!$sequence || $sequence->prefix!=='SYN-OUT-' || (int)$sequence->next_number<1 ||
            (int)$sequence->next_number>999999999999 || (int)$sequence->padding<1 || (int)$sequence->padding>12)
            throw new \DomainException('Dedicated synthetic sequence required.');
        $snapshotParts=[$policy,$invoice,$lines,DB::table('audit_logs')->where('company_id',$companyId)
            ->where('entity_type','issued_invoice')->where('entity_id',(string)$invoiceId)
            ->whereIn('event_type',['synthetic_issued_invoice.draft_created','synthetic_issued_invoice.draft_edited'])->max('id')];
        if ($sourceProof!==null) $snapshotParts[]=$sourceProof;
        if ($recurring!==null) $snapshotParts[]=$recurring;
        return [
            'requiresApproval'=>DocumentApprovalPolicy::requiresApproval('issued_invoice',$policy['defaultMode'],$policy['overrides']),
            'policyVersion'=>$policy['version'],
            'snapshot'=>hash('sha256',json_encode($snapshotParts,JSON_THROW_ON_ERROR)),
        ];
    }

    public function preview(int $companyId,int $invoiceId,int $actorId): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(fn()=>$this->snapshot($companyId,$invoiceId,$actorId,'invoices.write'),1);
    }

    /** Approvers can inspect the exact snapshot independently of writer permission. */
    public function approvalPreview(int $companyId,int $invoiceId,int $actorId): array
    {
        $this->guard($companyId,$actorId,'invoices.approve');
        return DB::transaction(fn()=>$this->snapshot($companyId,$invoiceId,$actorId,'invoices.approve'),1);
    }

    public function approve(int $companyId,int $invoiceId,int $actorId,string $expected): void
    {
        $this->guard($companyId,$actorId,'invoices.approve');
        DB::transaction(function() use($companyId,$invoiceId,$actorId,$expected): void {
            $s=$this->snapshot($companyId,$invoiceId,$actorId,'invoices.approve');
            if (!$s['requiresApproval'] || !hash_equals($s['snapshot'],$expected))
                throw new \DomainException('Approval not required or draft changed.');
            $last=$this->lastApproval($companyId,$invoiceId);
            if ($last && (int)$last->actor_user_id===$actorId &&
                (json_decode($last->metadata,true)['snapshot']??null)===$expected)
                return;
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$actorId,
                'event_type'=>'synthetic_issued_invoice.approved','entity_type'=>'issued_invoice',
                'entity_id'=>(string)$invoiceId,'metadata'=>json_encode($s,JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
        },1);
    }

    /** Fixed synthetic partner marker; no addresses, contact data or actual delivery. */
    private function syntheticPartner(int $companyId,int $partnerId): void
    {
        if (!DB::table('partners')->where('company_id',$companyId)->where('id',$partnerId)
            ->where('name','Synthetic issued invoice partner')->where('status','active')
            ->whereNull('tax_number')->whereNull('vat_id')->whereNull('registration_number')->exists())
            throw new \DomainException('Dedicated synthetic partner required.');
    }

    private function lockCompany(int $companyId,int $actorId): void
    {
        if (!DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first())
            throw new \DomainException('Company unavailable.');
        $this->guard($companyId,$actorId,'invoices.write');
    }

    private function draftValues(int $companyId,int $partnerId,string $reference,string $issueDate,string $dueDate,array $items): array
    {
        $this->syntheticPartner($companyId,$partnerId);
        if (!preg_match('/^SYN-OUT-[0-9]{1,12}$/D',$reference) || count($items)<1 || count($items)>100 || !array_is_list($items))
            throw new \DomainException('Invalid synthetic draft.');
        foreach ([$issueDate,$dueDate] as $date) {
            if (!preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date) ||
                !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))
                throw new \DomainException('Invalid date.');
        }
        if ($dueDate<$issueDate) throw new \DomainException('Due date precedes issue date.');
        $money=static fn(int $c): string=>intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);
        $net=$tax=0; $lines=[];
        foreach ($items as $i=>$item) {
            if (!is_array($item) || count($item)!==3 || !isset($item['quantity'],$item['unitCents'],$item['taxPermille']) ||
                !is_int($item['quantity']) || $item['quantity']<1 || $item['quantity']>10000 ||
                !is_int($item['unitCents']) || $item['unitCents']<1 || $item['unitCents']>100000000 ||
                !in_array($item['taxPermille'],[0,95,220],true))
                throw new \DomainException('Invalid synthetic item.');
            $n=$item['quantity']*$item['unitCents'];
            $t=intdiv($n*$item['taxPermille']+500,1000);
            $net+=$n;$tax+=$t;
            $lines[]=['line_no'=>$i+1,'description'=>'Synthetic invoice line','quantity'=>$item['quantity'],
                'unit_price'=>$money($item['unitCents']),'discount_percent'=>0,'net_amount'=>$money($n),
                'tax_rate'=>$money($item['taxPermille']*10),'tax_amount'=>$money($t),'gross_amount'=>$money($n+$t),
                'created_at'=>now(),'updated_at'=>now()];
        }
        return [['partner_id'=>$partnerId,'external_ref'=>$reference,'issue_date'=>$issueDate,'due_date'=>$dueDate,
            'currency'=>'EUR','net_amount'=>$money($net),'tax_amount'=>$money($tax),'gross_amount'=>$money($net+$tax)],$lines];
    }

    private function record(int $companyId,int $actorId,int $invoiceId,string $event,array $metadata): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$companyId,'actor_user_id'=>$actorId,
            'event_type'=>$event,'entity_type'=>'issued_invoice','entity_id'=>(string)$invoiceId,
            'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }

    public function createDraft(int $companyId,int $actorId,int $partnerId,string $reference,string $issueDate,string $dueDate,array $items): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$actorId,$partnerId,$reference,$issueDate,$dueDate,$items): array {
            $this->lockCompany($companyId,$actorId);
            if (preg_match('/^SYN-OUT-97[0-9]{10}$/D',(string)$reference)) throw new \DomainException('Reserved recurrence reference.');
            [$header,$lines]=$this->draftValues($companyId,$partnerId,$reference,$issueDate,$dueDate,$items);
            if (DB::table('issued_invoices')->where('company_id',$companyId)->where('external_ref',$reference)->exists())
                throw new \DomainException('Synthetic draft reference already exists.');
            $id=DB::table('issued_invoices')->insertGetId($header+['company_id'=>$companyId,'created_by'=>$actorId,
                'status'=>'draft','created_at'=>now(),'updated_at'=>now()]);
            DB::table('issued_invoice_lines')->insert(array_map(fn($line)=>$line+['issued_invoice_id'=>$id],$lines));
            $this->record($companyId,$actorId,$id,'synthetic_issued_invoice.draft_created',['syntheticOnly'=>true]);
            return ['invoiceId'=>$id,'syntheticOnly'=>true,'status'=>'draft']+
                $this->snapshot($companyId,$id,$actorId,'invoices.write');
        },1);
    }

    /** Convert a verified whole delivery exactly once; no client-supplied item values. */
    public function createFromDelivery(int $companyId,int $actorId,int $deliveryId,string $reference,string $issueDate,string $dueDate): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$actorId,$deliveryId,$reference,$issueDate,$dueDate): array {
            $this->lockCompany($companyId,$actorId);
            if (preg_match('/^SYN-OUT-97[0-9]{10}$/D',(string)$reference)) throw new \DomainException('Reserved recurrence reference.');
            $source=app(SyntheticCommercialDocumentChain::class)->invoiceHandoff($companyId,$actorId,$deliveryId);
            [$header,$lines]=$this->draftValues($companyId,$source['partnerId'],$reference,$issueDate,$dueDate,$source['items']);
            if ($issueDate<$source['deliveryDate'] ||
                DB::table('issued_invoices')->where('company_id',$companyId)->where('external_ref',$reference)->exists())
                throw new \DomainException('Invalid invoice date/reference.');
            $this->verifyUniqueDeliveryInvoice($companyId,$source,null);
            foreach ($source['totals'] as $field=>$value)
                if ($header[$field]!==$value) throw new \DomainException('Source totals differ.');
            $id=DB::table('issued_invoices')->insertGetId($header+['company_id'=>$companyId,
                'sales_order_id'=>$source['salesOrderId'],'service_date'=>$source['deliveryDate'],
                'created_by'=>$actorId,'status'=>'draft','created_at'=>now(),'updated_at'=>now()]);
            DB::table('issued_invoice_lines')->insert(array_map(fn($line)=>$line+['issued_invoice_id'=>$id],$lines));
            $this->record($companyId,$actorId,$id,'synthetic_issued_invoice.draft_created',['syntheticOnly'=>true]);
            $this->record($companyId,$actorId,$id,'synthetic_issued_invoice.source_linked',[
                'quoteId'=>$source['quoteId'],'salesOrderId'=>$source['salesOrderId'],'deliveryNoteId'=>$deliveryId,
                'sourceFingerprint'=>$source['sourceFingerprint']]);
            return ['invoiceId'=>$id,'syntheticOnly'=>true,'status'=>'draft','sourceLinked'=>true]+
                $this->snapshot($companyId,$id,$actorId,'invoices.write');
        },1);
    }

    private function sourceLink(int $companyId,int $invoiceId): ?object
    {
        $events=DB::table('audit_logs')->where('company_id',$companyId)->where('entity_type','issued_invoice')
            ->where('entity_id',(string)$invoiceId)->where('event_type','synthetic_issued_invoice.source_linked')
            ->limit(2)->get();
        if ($events->count()>1) throw new \DomainException('Ambiguous invoice source.');
        return $events->first();
    }

    /** Existing order link stays intact; audit links distinguish individual synthetic deliveries. */
    private function verifyUniqueDeliveryInvoice(int $companyId,array $source,?int $selfId): void
    {
        $rows=DB::table('issued_invoices')->where('sales_order_id',$source['salesOrderId'])
            ->orderBy('id')->limit(101)->lockForUpdate()->get();
        if ($rows->count()>100) throw new \DomainException('Too many linked invoices.');
        $seen=[];
        foreach ($rows as $row) {
            if ((int)$row->company_id!==$companyId || !in_array($row->status,['draft','issued'],true) ||
                $row->journal_id!==null || $row->sent_at!==null || $row->paid_at!==null ||
                !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$row->external_ref))
                throw new \DomainException('Unexpected linked invoice.');
            $link=$this->sourceLink($companyId,(int)$row->id);
            $meta=$link?json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR):[];
            $delivery=$meta['deliveryNoteId']??null;
            if (!is_int($delivery) || $delivery<1 || ($meta['salesOrderId']??null)!==$source['salesOrderId'] ||
                ($meta['quoteId']??null)!==$source['quoteId'] || isset($seen[$delivery]) ||
                !DB::table('delivery_notes')->where('company_id',$companyId)->where('id',$delivery)
                    ->where('sales_order_id',$source['salesOrderId'])->where('status','synthetic_released')->exists())
                throw new \DomainException('Invalid or duplicate delivery link.');
            $seen[$delivery]=true;
            if ((int)$row->id===$selfId) {
                if ($delivery!==$source['deliveryNoteId']) throw new \DomainException('Invoice delivery differs.');
            } elseif (!$source['partial'] || $delivery===$source['deliveryNoteId'])
                throw new \DomainException('Delivery already invoiced.');
        }
    }

    private function verifyLinkedSource(int $companyId,int $actorId,string $permission,object $invoice,iterable $lines): ?string
    {
        $link=$this->sourceLink($companyId,(int)$invoice->id);
        $order=$invoice->sales_order_id??null;
        if ($link===null && $order===null) return null;
        if ($link===null || $order===null) throw new \DomainException('Missing linked source proof.');
        $meta=json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR);
        if (!is_int($meta['deliveryNoteId']??null) || $meta['deliveryNoteId']<1)
            throw new \DomainException('Invalid linked source.');
        $source=app(SyntheticCommercialDocumentChain::class)->invoiceSourceProof($companyId,$actorId,$meta['deliveryNoteId'],$permission);
        if (($meta['quoteId']??null)!==$source['quoteId'] || ($meta['salesOrderId']??null)!==$source['salesOrderId'] ||
            ($meta['sourceFingerprint']??null)!==$source['sourceFingerprint'] || (int)$order!==$source['salesOrderId'] ||
            (int)$invoice->partner_id!==$source['partnerId'] || (string)$invoice->service_date!==$source['deliveryDate'] ||
            (string)$invoice->issue_date<$source['deliveryDate'])
            throw new \DomainException('Invoice source changed.');
        [$header,$expected]=$this->draftValues($companyId,(int)$invoice->partner_id,$invoice->external_ref,
            (string)$invoice->issue_date,(string)$invoice->due_date,$source['items']);
        foreach (['net_amount','tax_amount','gross_amount'] as $field)
            if (abs((float)$header[$field]-(float)$invoice->$field)>0.00001)
                throw new \DomainException('Linked invoice totals changed.');
        if (count($lines)!==count($expected)) throw new \DomainException('Linked invoice line count changed.');
        foreach ($lines as $i=>$line) {
            if ((int)$line->line_no!==$expected[$i]['line_no'] || $line->description!=='Synthetic invoice line' ||
                $line->tax_code_id!==null || $line->revenue_account_id!==null || $line->cost_center_id!==null)
                throw new \DomainException('Linked invoice line changed.');
            foreach (['quantity','unit_price','discount_percent','tax_rate','net_amount','tax_amount','gross_amount'] as $field)
                if (abs((float)$line->$field-(float)$expected[$i][$field])>0.00001)
                    throw new \DomainException('Linked invoice item changed.');
        }
        $this->verifyUniqueDeliveryInvoice($companyId,$source,(int)$invoice->id);
        return hash('sha256',json_encode([$link->id,$meta,$source['sourceFingerprint']],JSON_THROW_ON_ERROR));
    }

    public function editDraft(int $companyId,int $invoiceId,int $actorId,string $expected,int $partnerId,string $issueDate,string $dueDate,array $items): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$invoiceId,$actorId,$expected,$partnerId,$issueDate,$dueDate,$items): array {
            $s=$this->snapshot($companyId,$invoiceId,$actorId,'invoices.write');
            if (!hash_equals($s['snapshot'],$expected)) throw new \DomainException('Invoice or policy changed.');
            $invoice=DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->first();
            if (($invoice->sales_order_id??null)!==null || $this->sourceLink($companyId,$invoiceId)!==null ||
                preg_match('/^SYN-OUT-97[0-9]{10}$/D',(string)$invoice->external_ref))
                throw new \DomainException('Linked drafts cannot be edited in this pilot.');
            $this->syntheticPartner($companyId,(int)$invoice->partner_id);
            [$header,$lines]=$this->draftValues($companyId,$partnerId,$invoice->external_ref,$issueDate,$dueDate,$items);
            DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->update($header+['updated_at'=>now()]);
            DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->delete();
            DB::table('issued_invoice_lines')->insert(array_map(fn($line)=>$line+['issued_invoice_id'=>$invoiceId],$lines));
            // Audit revision participates in every subsequent approval fingerprint.
            $this->record($companyId,$actorId,$invoiceId,'synthetic_issued_invoice.draft_edited',['previousSnapshot'=>$expected]);
            return ['invoiceId'=>$invoiceId,'syntheticOnly'=>true,'status'=>'draft']+
                $this->snapshot($companyId,$invoiceId,$actorId,'invoices.write');
        },1);
    }

    /** Read-only invoicing overview, restricted to writers with order read access. */
    public function orderInvoiceProgress(int $companyId,int $actorId,int $orderId): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$actorId,$orderId): array {
            $this->lockCompany($companyId,$actorId);
            $progress=app(SyntheticCommercialDocumentChain::class)->deliveryProgress($companyId,$actorId,$orderId);
            $rows=DB::table('issued_invoices')->where('sales_order_id',$orderId)->orderBy('id')->limit(101)->lockForUpdate()->get();
            if ($rows->count()>100) throw new \DomainException('Too many linked invoices.');
            $invoices=[];$drafts=0;$issued=0;
            foreach ($rows as $row) {
                if ((int)$row->company_id!==$companyId || !in_array($row->status,['draft','issued'],true) ||
                    $row->journal_id!==null || $row->sent_at!==null || $row->paid_at!==null ||
                    $row->currency!=='EUR' || !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$row->external_ref))
                    throw new \DomainException('Unexpected linked invoice.');
                $id=(int)$row->id;
                $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$id)->orderBy('line_no')->limit(101)->lockForUpdate()->get();
                if ($lines->count()<1 || $lines->count()>100) throw new \DomainException('Invalid invoice lines.');
                $this->syntheticPartner($companyId,(int)$row->partner_id);
                if ($this->verifyLinkedSource($companyId,$actorId,'invoices.write',$row,$lines)===null)
                    throw new \DomainException('Missing linked source proof.');
                $link=$this->sourceLink($companyId,$id);
                $meta=json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR);
                $delivery=$meta['deliveryNoteId'];
                if (!in_array($delivery,$progress['deliveryIds'],true)) throw new \DomainException('Unexpected delivery.');
                if ($row->status==='draft') {
                    if ($row->number!==null || $row->issued_at!==null || $row->issued_by!==null)
                        throw new \DomainException('Invalid draft.');
                    $drafts++;
                } else {
                    $proof=DB::table('audit_logs')->where('company_id',$companyId)->where('entity_type','issued_invoice')
                        ->where('entity_id',(string)$id)->where('event_type','synthetic_issued_invoice.policy_issued')->orderByDesc('id')->first();
                    $issuedMeta=$proof?json_decode($proof->metadata,true,16,JSON_THROW_ON_ERROR):[];
                    if (($issuedMeta['issuedFingerprint']??null)!==$this->issuedFingerprint($row,$lines) ||
                        !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$row->number))
                        throw new \DomainException('Issued proof mismatch.');
                    $issued++;
                }
                $invoices[]=['invoiceId'=>$id,'deliveryId'=>$delivery,'status'=>$row->status,'reference'=>$row->external_ref,'number'=>$row->number];
            }
            $releasedCount=DB::table('delivery_notes')->where('company_id',$companyId)->where('sales_order_id',$orderId)
                ->where('status','synthetic_released')->count();
            if ($releasedCount<$drafts+$issued) throw new \DomainException('Invoice count mismatch.');
            return ['companyId'=>$companyId,'salesOrderId'=>$orderId,'syntheticOnly'=>true,'releasedDeliveries'=>$releasedCount,
                'draftInvoices'=>$drafts,'issuedInvoices'=>$issued,'withoutInvoice'=>$releasedCount-$drafts-$issued,'invoices'=>$invoices];
        },1);
    }

    private function issuedFingerprint(object $invoice,iterable $lines): string
    {
        return hash('sha256',json_encode([$invoice,$lines],JSON_THROW_ON_ERROR));
    }

    /** No transport, address lookup, queue, sent_at update or actual send. */
    public function simulateDelivery(int $companyId,int $invoiceId,int $actorId): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$invoiceId,$actorId): array {
            $this->lockCompany($companyId,$actorId);
            $invoice=DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->lockForUpdate()->first();
            if (!$invoice || $invoice->status!=='issued' || $invoice->sent_at!==null || $invoice->journal_id!==null ||
                $invoice->currency!=='EUR' || !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->number) ||
                !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->external_ref))
                throw new \DomainException('Only unsent synthetic issued invoices are allowed.');
            $this->syntheticPartner($companyId,(int)$invoice->partner_id);
            $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->orderBy('line_no')->limit(101)->lockForUpdate()->get();
            if ($lines->count()<1 || $lines->count()>100) throw new \DomainException('Invalid synthetic lines.');
            if (preg_match('/^SYN-OUT-97[0-9]{10}$/D',(string)$invoice->external_ref))
                throw new \DomainException('Recurring delivery not enabled.');
            $this->verifyLinkedSource($companyId,$actorId,'invoices.write',$invoice,$lines);
            $proof=DB::table('audit_logs')->where('company_id',$companyId)->where('entity_type','issued_invoice')
                ->where('entity_id',(string)$invoiceId)->where('event_type','synthetic_issued_invoice.policy_issued')->orderByDesc('id')->first();
            $metadata=$proof?json_decode($proof->metadata,true,16,JSON_THROW_ON_ERROR):[];
            $policy=DocumentApprovalPolicy::forCompany($companyId);
            if (($metadata['policyVersion']??null)!==$policy['version'] ||
                ($metadata['issuedFingerprint']??null)!==$this->issuedFingerprint($invoice,$lines))
                throw new \DomainException('Issued document or policy changed; renewed review required.');
            $previous=DB::table('invoice_deliveries')->where('issued_invoice_id',$invoiceId)->lockForUpdate()->get();
            if ($previous->count()>0) {
                if ($previous->count()!==1 || $previous->first()->channel!=='synthetic' ||
                    $previous->first()->status!=='simulated' || $previous->first()->recipient!==null)
                    throw new \DomainException('Unexpected delivery history.');
                $delivery=(int)$previous->first()->id;
            } else {
                $delivery=DB::table('invoice_deliveries')->insertGetId(['issued_invoice_id'=>$invoiceId,
                    'channel'=>'synthetic','status'=>'simulated','recipient'=>null,'attempted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
                $this->record($companyId,$actorId,$invoiceId,'synthetic_issued_invoice.delivery_simulated',['deliveryId'=>$delivery]);
            }
            return ['invoiceId'=>$invoiceId,'deliveryId'=>$delivery,'syntheticOnly'=>true,'status'=>'simulated','sent'=>false,'posted'=>false];
        },1);
    }

    /** Narrow, bounded synthetic workspace; no real partner details. */
    public function workspace(int $companyId,int $actorId,string $permission): array
    {
        if (!in_array($permission,['invoices.write','invoices.approve'],true))
            throw new \DomainException('Invalid workspace permission.');
        $this->guard($companyId,$actorId,$permission);
        return DB::transaction(function() use($companyId,$actorId,$permission): array {
            if (!DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first())
                throw new \DomainException('Company unavailable.');
            $this->guard($companyId,$actorId,$permission);
            $partners=DB::table('partners')->where('company_id',$companyId)
                ->where('name','Synthetic issued invoice partner')->where('status','active')
                ->whereNull('tax_number')->whereNull('vat_id')->whereNull('registration_number')
                ->orderBy('id')->limit(50)->pluck('id')->map(fn($id)=>(int)$id)->all();
            $rows=DB::table('issued_invoices')->where('company_id',$companyId)->whereIn('partner_id',$partners)
                ->whereIn('status',['draft','issued'])->where('currency','EUR')
                ->whereNull('journal_id')->whereNull('sent_at')->whereNull('paid_at')
                ->where('external_ref','like','SYN-OUT-%')->orderByDesc('id')->limit(100)->get();
            $data=[];
            foreach ($rows as $row) {
                if (!preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$row->external_ref) ||
                    ($row->status==='issued' && !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$row->number)) ||
                    ($row->status==='draft' && $row->number!==null)) continue;
                $data[]=['invoiceId'=>(int)$row->id,'reference'=>$row->external_ref,'status'=>$row->status,
                    'number'=>$row->number,'partnerId'=>(int)$row->partner_id];
            }
            return ['companyId'=>$companyId,'syntheticOnly'=>true,'partnerIds'=>$partners,'invoices'=>$data];
        },1);
    }

    /** Return only bounded reviewed synthetic draft fields to the browser. */
    public function draftDetail(int $companyId,int $invoiceId,int $actorId,string $permission): array
    {
        if (!in_array($permission,['invoices.write','invoices.approve'],true))
            throw new \DomainException('Invalid workspace permission.');
        $this->guard($companyId,$actorId,$permission);
        return DB::transaction(function() use($companyId,$invoiceId,$actorId,$permission): array {
            $s=$this->snapshot($companyId,$invoiceId,$actorId,$permission);
            $invoice=DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->first();
            $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->orderBy('line_no')->limit(101)->get();
            $items=[];
            foreach ($lines as $line) {
                $quantity=(float)$line->quantity;$unit=(float)$line->unit_price*100;$rate=(float)$line->tax_rate*10;
                if ($quantity<1 || $quantity>10000 || $quantity!==floor($quantity) ||
                    $unit<1 || $unit>100000000 || abs($unit-round($unit))>0.00001 ||
                    !in_array((int)round($rate),[0,95,220],true) || abs($rate-round($rate))>0.00001 ||
                    (float)$line->discount_percent!==0.0)
                    throw new \DomainException('Draft is not editable in this pilot.');
                $items[]=['quantity'=>(int)$quantity,'unitCents'=>(int)round($unit),'taxPermille'=>(int)round($rate)];
            }
            [$header,$computed]=$this->draftValues($companyId,(int)$invoice->partner_id,$invoice->external_ref,
                (string)$invoice->issue_date,(string)$invoice->due_date,$items);
            foreach (['net_amount','tax_amount','gross_amount'] as $field)
                if (abs((float)$header[$field]-(float)$invoice->$field)>0.00001)
                    throw new \DomainException('Draft amounts differ from pilot calculation.');
            foreach ($lines as $i=>$line)
                foreach (['net_amount','tax_amount','gross_amount'] as $field)
                    if (abs((float)$computed[$i][$field]-(float)$line->$field)>0.00001)
                        throw new \DomainException('Draft line amounts differ from pilot calculation.');
            $approval=$this->lastApproval($companyId,$invoiceId);
            $approved=$approval && (json_decode($approval->metadata,true)['snapshot']??null)===$s['snapshot'];
            return $s+['companyId'=>$companyId,'invoiceId'=>$invoiceId,'syntheticOnly'=>true,'status'=>'draft',
                'reference'=>$invoice->external_ref,'partnerId'=>(int)$invoice->partner_id,'issueDate'=>(string)$invoice->issue_date,
                'dueDate'=>(string)$invoice->due_date,'items'=>$items,'approvalRecorded'=>(bool)$approved,
                'sourceLinked'=>($invoice->sales_order_id??null)!==null,
                'net'=>$header['net_amount'],'tax'=>$header['tax_amount'],'gross'=>$header['gross_amount']];
        },1);
    }

    private function lastApproval(int $companyId,int $invoiceId): ?object
    {
        return DB::table('audit_logs')->where('company_id',$companyId)
            ->where('entity_type','issued_invoice')->where('entity_id',(string)$invoiceId)
            ->where('event_type','synthetic_issued_invoice.approved')->orderByDesc('id')->first();
    }

    public function issue(int $companyId,int $invoiceId,int $actorId,string $expected): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$invoiceId,$actorId,$expected): array {
            $s=$this->snapshot($companyId,$invoiceId,$actorId,'invoices.write');
            if (!hash_equals($s['snapshot'],$expected))
                throw new \DomainException('Invoice or policy changed.');
            if ($s['requiresApproval']) {
                $approval=$this->lastApproval($companyId,$invoiceId);
                if (!$approval || (json_decode($approval->metadata,true)['snapshot']??null)!==$expected)
                    throw new \DomainException('Current internal approval required.');
                $this->guard($companyId,(int)$approval->actor_user_id,'invoices.approve');
            }
            $this->issue->execute($invoiceId,$actorId);
            $issued=DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->first();
            $issuedLines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->orderBy('line_no')->get();
            $s['issuedFingerprint']=$this->issuedFingerprint($issued,$issuedLines);
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$actorId,
                'event_type'=>'synthetic_issued_invoice.policy_issued','entity_type'=>'issued_invoice',
                'entity_id'=>(string)$invoiceId,'metadata'=>json_encode($s,JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
            return ['invoiceId'=>$invoiceId,'syntheticOnly'=>true,'status'=>'issued',
                'number'=>DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->value('number'),
                'sent'=>false,'posted'=>false];
        },1);
    }

    /** Read-only issued CRM evidence; preserves the policy and original source proof. */
    public function crmIssuedProof(int $companyId,int $invoiceId,int $actorId): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        if (!\App\Application\CRM\CrmQaDatabase::allowed())
            throw new \DomainException('Only isolated CRM invoice QA is allowed.');
        return DB::transaction(function() use($companyId,$invoiceId,$actorId) {
            $this->lockCompany($companyId,$actorId);
            $invoice=DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->first();
            if (!$invoice || $invoice->status!=='issued' || $invoice->currency!=='EUR' ||
                $invoice->journal_id!==null || $invoice->sent_at!==null || $invoice->paid_at!==null ||
                $invoice->issued_at===null || $invoice->issued_by===null ||
                !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->number) ||
                !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->external_ref))
                throw new \DomainException('Invalid issued CRM evidence.');
            $this->syntheticPartner($companyId,(int)$invoice->partner_id);
            $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->orderBy('line_no')->limit(101)->get();
            if ($lines->count()<1 || $lines->count()>100)
                throw new \DomainException('Invalid CRM invoice lines.');
            $linked=$this->verifyLinkedSource($companyId,$actorId,'invoices.write',$invoice,$lines);
            $link=$this->sourceLink($companyId,$invoiceId);
            if ($linked===null || $link===null)
                throw new \DomainException('Missing invoice source.');
            $meta=json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR);
            $source=app(SyntheticCommercialDocumentChain::class)->invoiceSourceProof($companyId,$actorId,$meta['deliveryNoteId'],'invoices.write');
            if (!isset($source['crmSource']))
                throw new \DomainException('Invoice has no CRM origin.');
            $events=DB::table('audit_logs')->where('company_id',$companyId)->where('entity_type','issued_invoice')
                ->where('entity_id',(string)$invoiceId)->where('event_type','synthetic_issued_invoice.policy_issued')->limit(2)->get();
            $proof=$events->first();
            $p=$proof?json_decode($proof->metadata,true,16,JSON_THROW_ON_ERROR):[];
            $policy=DocumentApprovalPolicy::forCompany($companyId);
            if ($events->count()!==1 || (int)$proof->actor_user_id!==(int)$invoice->issued_by ||
                ($p['policyVersion']??null)!==$policy['version'] ||
                ($p['issuedFingerprint']??null)!==$this->issuedFingerprint($invoice,$lines))
                throw new \DomainException('Issued CRM proof changed.');
            return ['companyId'=>$companyId,'invoiceId'=>$invoiceId,'invoiceNumber'=>$invoice->number,
                'issueDate'=>(string)$invoice->issue_date,'dueDate'=>(string)$invoice->due_date,
                'partnerId'=>(int)$invoice->partner_id,'issuedBy'=>(int)$invoice->issued_by,'source'=>$source,'issuedFingerprint'=>$p['issuedFingerprint'],
                'linkedFingerprint'=>$linked,'syntheticOnly'=>true,'sent'=>false,'posted'=>false];
        },1);
    }

    /** DMS accepts only policy-issued, source-linked, unpaid and unsent synthetic invoices. */
    public function archiveSourceProof(int $companyId,int $actorId,int $invoiceId,bool $write): array
    {
        if (!\App\Application\CRM\CrmQaDatabase::allowed())
            throw new \DomainException('Only isolated invoice archive QA is allowed.');
        $this->guard($companyId,$actorId,'invoices.read');
        if ($write) $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$actorId,$invoiceId,$write) {
            if (!DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first())
                throw new \DomainException('Company unavailable.');
            $this->guard($companyId,$actorId,'invoices.read');
            if ($write) $this->guard($companyId,$actorId,'invoices.write');
            $invoice=DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->lockForUpdate()->first();
            if (!$invoice || $invoice->status!=='issued' || $invoice->currency!=='EUR' ||
                $invoice->journal_id!==null || $invoice->sent_at!==null || $invoice->paid_at!==null ||
                $invoice->issued_at===null || $invoice->issued_by===null ||
                !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->number) ||
                !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->external_ref))
                throw new \DomainException('Invalid issued archive evidence.');
            $this->syntheticPartner($companyId,(int)$invoice->partner_id);
            $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->orderBy('line_no')->limit(101)->lockForUpdate()->get();
            if ($lines->count()<1 || $lines->count()>100)
                throw new \DomainException('Invalid invoice lines.');
            $linked=$this->verifyLinkedSource($companyId,$actorId,'invoices.read',$invoice,$lines);
            $link=$this->sourceLink($companyId,$invoiceId);
            if ($linked===null || $link===null) throw new \DomainException('Missing invoice source.');
            $meta=json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR);
            $source=app(SyntheticCommercialDocumentChain::class)->invoiceSourceProof($companyId,$actorId,$meta['deliveryNoteId'],'invoices.read');
            $events=DB::table('audit_logs')->where('company_id',$companyId)->where('entity_type','issued_invoice')
                ->where('entity_id',(string)$invoiceId)->where('event_type','synthetic_issued_invoice.policy_issued')->limit(2)->get();
            $proof=$events->first();
            $p=$proof?json_decode($proof->metadata,true,16,JSON_THROW_ON_ERROR):[];
            $policy=DocumentApprovalPolicy::forCompany($companyId);
            if ($events->count()!==1 || (int)$proof->actor_user_id!==(int)$invoice->issued_by ||
                ($p['policyVersion']??null)!==$policy['version'] ||
                ($p['issuedFingerprint']??null)!==$this->issuedFingerprint($invoice,$lines))
                throw new \DomainException('Issued archive proof changed.');
            return ['companyId'=>$companyId,'kind'=>'issued_invoice','documentId'=>$invoiceId,
                'items'=>$source['items'],'sourceFingerprint'=>hash('sha256',json_encode([$p['issuedFingerprint'],$linked],JSON_THROW_ON_ERROR)),
                'syntheticOnly'=>true];
        },1);
    }

    private function verifyRecurringDraft(int $company,int $actor,object $row,iterable $lines): ?string
    {
        $reserved=preg_match('/^SYN-OUT-97[0-9]{10}$/D',(string)$row->external_ref)===1;
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','issued_invoice')
            ->where('entity_id',(string)$row->id)->where('event_type','synthetic_issued_invoice.recurring_linked')->limit(2)->get();
        if (!$reserved && $events->isEmpty()) return null;
        if (!$reserved || $events->count()!==1 || $row->sales_order_id!==null || $row->service_date!==null)
            throw new \DomainException('Recurring source missing or ambiguous.');
        $meta=json_decode($events->first()->metadata,true,24,JSON_THROW_ON_ERROR);
        if (!is_int($meta['sourceInvoiceId']??null) || $meta['sourceInvoiceId']===(int)$row->id ||
            !is_string($meta['planReference']??null) || !is_int($meta['occurrence']??null))
            throw new \DomainException('Invalid recurring source.');
        $proof=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class)
            ->recurringOccurrence($company,$actor,$meta['sourceInvoiceId'],$meta['planReference'],$meta['occurrence'],false);
        if ($meta!==$proof || $row->external_ref!==$proof['reference'])
            throw new \DomainException('Recurring proof changed.');
        [$header,$expected]=$this->draftValues($company,$proof['partnerId'],$proof['reference'],$proof['issueDate'],$proof['dueDate'],$proof['items']);
        foreach (['partner_id','external_ref','issue_date','due_date','currency'] as $field)
            if ((string)$row->$field!==(string)$header[$field]) throw new \DomainException('Recurring header changed.');
        foreach (['net_amount','tax_amount','gross_amount'] as $field)
            if (abs((float)$row->$field-(float)$header[$field])>0.00001) throw new \DomainException('Recurring total changed.');
        if (count($lines)!==count($expected)) throw new \DomainException('Recurring line count changed.');
        foreach ($lines as $i=>$line) {
            if ((int)$line->line_no!==$expected[$i]['line_no'] || $line->description!==$expected[$i]['description'])
                throw new \DomainException('Recurring line changed.');
            foreach (['quantity','unit_price','discount_percent','tax_rate','net_amount','tax_amount','gross_amount'] as $field)
                if (abs((float)$line->$field-(float)$expected[$i][$field])>0.00001)
                    throw new \DomainException('Recurring amount changed.');
        }
        if (DB::table('issued_invoices')->where('company_id',$company)->where('external_ref',$proof['reference'])->count()!==1)
            throw new \DomainException('Duplicate recurring occurrence.');
        return hash('sha256',json_encode([$events->first()->id,$proof],JSON_THROW_ON_ERROR));
    }

    /** Explicit creation of a single saved recurrence. No scheduler or automatic issue. */
    public function createRecurringDraft(int $company,int $actor,int $sourceId,string $planReference,int $index,string $planSnapshot): array
    {
        $this->guard($company,$actor,'invoices.write');
        return DB::transaction(function() use($company,$actor,$sourceId,$planReference,$index,$planSnapshot) {
            $this->lockCompany($company,$actor);
            $proof=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class)
                ->recurringOccurrence($company,$actor,$sourceId,$planReference,$index,true);
            if (!hash_equals($proof['planSnapshot'],$planSnapshot)) throw new \DomainException('Recurring plan changed.');
            if (DB::table('issued_invoices')->where('company_id',$company)->where('external_ref',$proof['reference'])->exists())
                throw new \DomainException('Recurring occurrence already exists.');
            [$header,$lines]=$this->draftValues($company,$proof['partnerId'],$proof['reference'],$proof['issueDate'],$proof['dueDate'],$proof['items']);
            $id=DB::table('issued_invoices')->insertGetId($header+['company_id'=>$company,'created_by'=>$actor,
                'status'=>'draft','created_at'=>now(),'updated_at'=>now()]);
            DB::table('issued_invoice_lines')->insert(array_map(fn($line)=>$line+['issued_invoice_id'=>$id],$lines));
            $this->record($company,$actor,$id,'synthetic_issued_invoice.draft_created',['syntheticOnly'=>true]);
            $this->record($company,$actor,$id,'synthetic_issued_invoice.recurring_linked',$proof);
            return ['invoiceId'=>$id,'syntheticOnly'=>true,'status'=>'draft','recurringSource'=>true]+
                $this->snapshot($company,$id,$actor,'invoices.write');
        },1);
    }

    /** Verified delivery identity for a stock return, never a caller-selected product mapping. */
    public function returnDeliveryProof(int $company,int $actor,int $invoiceId): array
    {
        return DB::transaction(function() use($company,$actor,$invoiceId) {
            $invoice=$this->archiveSourceProof($company,$actor,$invoiceId,false);
            $link=$this->sourceLink($company,$invoiceId);
            $meta=json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR);
            $delivery=app(SyntheticCommercialDocumentChain::class)
                ->invoiceSourceProof($company,$actor,$meta['deliveryNoteId'],'invoices.read');
            if ($delivery['partial'] || $delivery['items']!==$invoice['items'])
                throw new \DomainException('Only complete source deliveries are supported for return QA.');
            return ['invoice'=>$invoice,'delivery'=>$delivery];
        },1);
    }
}
