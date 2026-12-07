<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\SyntheticEslogInvoice;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Canonical incoming tables, QA-only states. No file I/O, approval or posting. */
final class SyntheticEslogIntake
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or conflicting synthetic e-SLOG intake.');
    }

    private function authorize(int $company,int $actor): object
    {
        $this->require(app()->environment('local','testing') && config('finai.synthetic_eslog_intake_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:');
        $c=DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first();
        $this->require($c!==null && $c->tax_number===null && $c->country_code==='SI');
        foreach (['invoices.read','invoices.write'] as $permission) {
            $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
                ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
                ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
                ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
                ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
        }
        return $c;
    }

    private function decimal(int $n,int $scale=2): string
    {
        $p=10**$scale;
        return intdiv($n,$p).'.'.str_pad((string)($n%$p),$scale,'0',STR_PAD_LEFT);
    }

    /** Allocate exact category totals by largest remainder; ties by line number. */
    private function lines(array $invoice): array
    {
        $lines=$invoice['lines'];
        foreach ($invoice['byRate'] as $rate=>$bucket) {
            $rank=[];$floor=0;
            foreach ($lines as $i=>$line) {
                if ($line['ratePermille']!==$rate) continue;
                $p=$line['netCents']*$rate;
                $lines[$i]['taxCents']=intdiv($p,1000);$floor+=$lines[$i]['taxCents'];
                $rank[]=['index'=>$i,'remainder'=>$p%1000,'no'=>$line['lineNo']];
            }
            usort($rank,fn($a,$b)=>$b['remainder']<=>$a['remainder'] ?: $a['no']<=>$b['no']);
            $extra=$bucket['vatCents']-$floor;
            $this->require($extra>=0 && $extra<=count($rank));
            for ($i=0;$i<$extra;$i++) $lines[$rank[$i]['index']]['taxCents']++;
        }
        foreach ($lines as &$line) $line['grossCents']=$line['netCents']+$line['taxCents'];
        unset($line);
        $this->require(array_sum(array_column($lines,'taxCents'))===$invoice['vatCents'] &&
            array_sum(array_column($lines,'grossCents'))===$invoice['grossCents']);
        return $lines;
    }

    private function plan(int $company,int $actor,object $c,string $xml): array
    {
        $invoice=SyntheticEslogInvoice::parse($xml);
        $this->require($c->name===$invoice['buyer']['name']);
        $partners=DB::table('partners')->where('company_id',$company)->where('name',$invoice['seller']['name'])
            ->limit(2)->get();
        $this->require($partners->count()===1);
        $p=$partners->first();
        $this->require($p->status==='active' && $p->country_code==='SI' && $p->currency==='EUR' &&
            $p->tax_number===null && $p->vat_id===null && $p->registration_number===null);
        $body=['companyId'=>$company,'actorId'=>$actor,'partnerId'=>(int)$p->id,'xmlSha256'=>hash('sha256',$xml),
            'sizeBytes'=>strlen($xml),'invoice'=>$invoice,'allocatedLines'=>$this->lines($invoice),
            'syntheticOnly'=>true,'reviewRequired'=>true,'postingAllowed'=>false,'submissionAllowed'=>false];
        return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
    }

    /** Validate all canonical persisted fields before returning an exact replay. */
    private function replay(array $plan,object $row,object $doc): array
    {
        $i=$plan['invoice'];$id=(int)$row->id;
        $this->require((int)$doc->company_id===$plan['companyId'] && (int)$doc->uploaded_by===$plan['actorId'] &&
            $doc->sha256===$plan['xmlSha256'] && (int)$doc->size_bytes===$plan['sizeBytes'] &&
            $doc->storage_disk==='synthetic_eslog_qa' && $doc->storage_path==='no-file/'.$plan['xmlSha256'] &&
            $doc->kind==='incoming_invoice' && $doc->original_name===$i['reference'].'.xml' &&
            $doc->mime_type==='application/xml' && $doc->status==='qa_only' &&
            (int)$row->company_id===$plan['companyId'] && (int)$row->partner_id===$plan['partnerId'] &&
            (int)$row->document_id===(int)$doc->id && $row->source_type==='synthetic_eslog_qa' &&
            $row->status==='qa_received' && $row->journal_id===null && $row->approved_by===null && $row->approved_at===null &&
            $row->invoice_number===$i['reference'] && $row->issue_date===$i['issueDate'] &&
            $row->service_date===$i['deliveryDate'] && $row->due_date===$i['dueDate'] && $row->currency==='EUR' &&
            $this->equalDecimal($row->net_amount,$i['netCents']) && $this->equalDecimal($row->tax_amount,$i['vatCents']) &&
            $this->equalDecimal($row->gross_amount,$i['grossCents']));
        $lines=DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$id)->orderBy('line_no')->limit(101)->get();
        $this->require($lines->count()===count($plan['allocatedLines']));
        foreach ($lines as $n=>$line) {
            $l=$plan['allocatedLines'][$n];
            $this->require((int)$line->line_no===$l['lineNo'] && $line->description===$l['description'] &&
                $this->equalDecimal($line->quantity,$l['quantityMilli'],3) && $this->equalDecimal($line->unit_price,$l['unitPriceCents']) &&
                $this->equalDecimal($line->net_amount,$l['netCents']) && $this->equalDecimal($line->tax_rate,$l['ratePermille'],1) &&
                $this->equalDecimal($line->tax_amount,$l['taxCents']) && $this->equalDecimal($line->gross_amount,$l['grossCents']) &&
                $line->tax_code_id===null && $line->suggested_account_id===null && $line->cost_center_id===null);
        }
        $e=DB::table('document_extractions')->where('document_id',$doc->id)->limit(2)->get();
        $this->require($e->count()===1 && $e[0]->provider==='synthetic_eslog_qa' && $e[0]->status==='completed' &&
            json_decode($e[0]->extracted_fields,true,512,JSON_THROW_ON_ERROR)===$plan);
        $this->require(!DB::table('accounting_proposals')->where('incoming_invoice_id',$id)->exists());
        return ['status'=>'already_imported','invoiceId'=>$id,'documentId'=>(int)$doc->id,'plan'=>$plan];
    }

    private function equalDecimal(mixed $value,int $expected,int $scale=2): bool
    {
        $s=(string)$value;
        if ($value===null || !preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,4}))?$/D',$s,$m)) return false;
        $fraction=str_pad($m[2]??'',4,'0');
        if (trim(substr($fraction,$scale),'0')!=='') return false;
        return (int)$m[1]*(10**$scale)+(int)substr($fraction,0,$scale)===$expected;
    }

    public function intake(int $company,int $actor,string $xml,string $action='preview',?string $expected=null): array
    {
        // Check before entering a transaction, including before XML parsing.
        $this->require(app()->environment('local','testing') && config('finai.synthetic_eslog_intake_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:' && in_array($action,['preview','apply'],true));
        return DB::transaction(function() use($company,$actor,$xml,$action,$expected) {
            $c=$this->authorize($company,$actor);$plan=$this->plan($company,$actor,$c,$xml);$i=$plan['invoice'];
            if ($action==='apply') $this->require(is_string($expected) && hash_equals($plan['snapshot'],$expected));
            $docs=DB::table('documents')->where('company_id',$company)->where('sha256',$plan['xmlSha256'])->limit(2)->get();
            $rows=DB::table('incoming_invoices')->where('company_id',$company)
                ->where(fn($q)=>$q->where(fn($q)=>$q->where('partner_id',$plan['partnerId'])->where('invoice_number',$i['reference']))
                    ->orWhereIn('document_id',$docs->pluck('id')->all()))->limit(2)->get();
            if ($docs->isNotEmpty() || $rows->isNotEmpty()) {
                $this->require($docs->count()===1 && $rows->count()===1);
                return $this->replay($plan,$rows[0],$docs[0]);
            }
            if ($action==='preview') return ['status'=>'ready_for_review','plan'=>$plan];
            $now=now();
            $doc=DB::table('documents')->insertGetId(['company_id'=>$company,'uploaded_by'=>$actor,
                'kind'=>'incoming_invoice','original_name'=>$i['reference'].'.xml','mime_type'=>'application/xml',
                'size_bytes'=>$plan['sizeBytes'],'sha256'=>$plan['xmlSha256'],'storage_disk'=>'synthetic_eslog_qa',
                'storage_path'=>'no-file/'.$plan['xmlSha256'],'status'=>'qa_only','created_at'=>$now,'updated_at'=>$now]);
            $id=DB::table('incoming_invoices')->insertGetId(['company_id'=>$company,'document_id'=>$doc,'partner_id'=>$plan['partnerId'],
                'invoice_number'=>$i['reference'],'issue_date'=>$i['issueDate'],'service_date'=>$i['deliveryDate'],'due_date'=>$i['dueDate'],
                'currency'=>'EUR','net_amount'=>$this->decimal($i['netCents']),'tax_amount'=>$this->decimal($i['vatCents']),
                'gross_amount'=>$this->decimal($i['grossCents']),'status'=>'qa_received','source_type'=>'synthetic_eslog_qa',
                'created_at'=>$now,'updated_at'=>$now]);
            foreach ($plan['allocatedLines'] as $l) DB::table('incoming_invoice_lines')->insert([
                'incoming_invoice_id'=>$id,'line_no'=>$l['lineNo'],'description'=>$l['description'],
                'quantity'=>$this->decimal($l['quantityMilli'],3),'unit_price'=>$this->decimal($l['unitPriceCents']),
                'net_amount'=>$this->decimal($l['netCents']),'tax_rate'=>$this->decimal($l['ratePermille'],1),
                'tax_amount'=>$this->decimal($l['taxCents']),'gross_amount'=>$this->decimal($l['grossCents']),
                'created_at'=>$now,'updated_at'=>$now]);
            DB::table('document_extractions')->insert(['document_id'=>$doc,'provider'=>'synthetic_eslog_qa','status'=>'completed',
                'extracted_fields'=>json_encode($plan,JSON_THROW_ON_ERROR),'started_at'=>$now,'finished_at'=>$now,
                'created_at'=>$now,'updated_at'=>$now]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>'synthetic_eslog.imported',
                'entity_type'=>'incoming_invoice','entity_id'=>(string)$id,
                'metadata'=>json_encode(['snapshot'=>$plan['snapshot'],'xmlSha256'=>$plan['xmlSha256']],JSON_THROW_ON_ERROR),'created_at'=>$now]);
            return ['status'=>'imported','invoiceId'=>$id,'documentId'=>$doc,'plan'=>$plan];
        },1);
    }
}
