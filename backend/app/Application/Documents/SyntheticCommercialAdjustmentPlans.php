<?php

namespace App\Application\Documents;

use App\Application\CRM\CrmQaDatabase;
use App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue;
use Illuminate\Support\Facades\DB;

/** Source-bound QA planning evidence; never creates a fiscal document or bank/stock event. */
final class SyntheticCommercialAdjustmentPlans
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Synthetic commercial plan refused.');
    }
    private function hash(array $value): string
    {
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
    }
    private function validDate(string $date): void
    {
        $this->require(preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date)===1 &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
    }
    private function source(int $company,int $actor,string $kind,int $id,bool $write): array
    {
        $this->require(in_array($kind,['proforma_invoice','issued_invoice'],true) && $id>0);
        $source=$kind==='issued_invoice'?
            app(SyntheticPolicyInvoiceIssue::class)->archiveSourceProof($company,$actor,$id,$write):
            app(SyntheticCommercialDocumentChain::class)->archiveSourceProof($company,$actor,$kind,$id,$write);
        $table=$kind==='issued_invoice'?'issued_invoices':'quotes';
        $row=DB::table($table)->where('company_id',$company)->where('id',$id)->first();
        $this->require($row!==null);
        $date=(string)$row->issue_date;$this->validDate($date);
        return ['companyId'=>$company,'sourceKind'=>$kind,'sourceId'=>$id,'sourceFingerprint'=>$source['sourceFingerprint'],
            'date'=>$date,'until'=>$kind==='proforma_invoice'?(string)$row->valid_until:null,
            'partnerId'=>(int)$row->partner_id,'items'=>$source['items']];
    }
    private function amounts(array $item,int $quantity): array
    {
        $n=$quantity*$item['unitCents'];$t=intdiv($n*$item['taxPermille']+500,1000);
        return ['netCents'=>$n,'taxCents'=>$t,'grossCents'=>$n+$t];
    }
    private function initial(array $source): array
    {
        $gross=0;$quantities=[];
        foreach ($source['items'] as $i=>$item) {
            $gross+=$this->amounts($item,$item['quantity'])['grossCents'];
            $quantities[]=$item['quantity'];
        }
        return ['remainingQuantities'=>$quantities,'remainingAdvanceCents'=>$gross,'recurringPlanned'=>false];
    }
    /** One shared capacity for credit/return plans; cumulative tax rounding closes exactly. */
    private function project(array $source,array $state,array $input): array
    {
        $kind=$input['kind']??null;$date=$input['date']??null;
        $this->require(is_string($date));$this->validDate($date);
        $this->require($date>=$source['date']);
        $output=[];
        if ($kind==='advance') {
            $amount=$input['grossCents']??null;
            $this->require(count($input)===3 && $source['sourceKind']==='proforma_invoice' &&
                $date<=$source['until'] && is_int($amount) && $amount>0 && $amount<=$state['remainingAdvanceCents']);
            $state['remainingAdvanceCents']-=$amount;
            $output=['requestedGrossCents'=>$amount,'paymentConfirmed'=>false,'taxCalculated'=>false];
        } elseif (in_array($kind,['credit','return'],true)) {
            $qty=$input['quantities']??null;
            $this->require(count($input)===3 && $source['sourceKind']==='issued_invoice' && is_array($qty) &&
                array_is_list($qty) && count($qty)===count($source['items']));
            $net=$tax=0;$lines=[];
            foreach ($qty as $i=>$q) {
                $left=$state['remainingQuantities'][$i];
                $this->require(is_int($q) && $q>=0 && $q<=$left);
                $item=$source['items'][$i];
                $before=$this->amounts($item,$left);$after=$this->amounts($item,$left-$q);
                $n=$before['netCents']-$after['netCents'];$t=$before['taxCents']-$after['taxCents'];
                $state['remainingQuantities'][$i]-=$q;$net+=$n;$tax+=$t;
                if ($q>0) $lines[]=['lineNo'=>$i+1,'quantity'=>$q,'netCents'=>-$n,'taxCents'=>-$t,'grossCents'=>-($n+$t)];
            }
            $this->require($lines!==[]);
            $output=['lines'=>$lines,'netCents'=>-$net,'taxCents'=>-$tax,'grossCents'=>-($net+$tax),'stockMovementAllowed'=>false];
        } elseif ($kind==='recurring') {
            $count=$input['months']??null;
            $this->require(count($input)===3 && $source['sourceKind']==='issued_invoice' && $date>$source['date'] &&
                is_int($count) && $count>=1 && $count<=12 && !$state['recurringPlanned']);
            $anchor=new \DateTimeImmutable($date);$day=(int)$anchor->format('j');
            $first=$anchor->modify('first day of this month');$dates=[];
            for ($i=0;$i<$count;$i++) {
                $month=$first->modify('+'.$i.' months');
                $d=$month->setDate((int)$month->format('Y'),(int)$month->format('n'),min($day,(int)$month->format('t')))->format('Y-m-d');
                $this->validDate($d);$dates[]=$d;
            }
            $totals=$this->initial($source);
            $state['recurringPlanned']=true;
            $output=['dates'=>$dates,'perOccurrenceGrossCents'=>$totals['remainingAdvanceCents'],'schedulerEnabled'=>false];
        } else $this->require(false);
        return [$state,$output];
    }
    private function history(int $company,array $source): array
    {
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_commercial_plan')
            ->where('entity_id',$source['sourceKind'].'-'.$source['sourceId'])->where('event_type','synthetic_commercial.plan_saved')
            ->orderBy('id')->limit(101)->get();
        $this->require($events->count()<=100);
        $state=$this->initial($source);$prior=null;$revision=0;$refs=[];
        foreach ($events as $event) {
            $m=json_decode($event->metadata,true,24,JSON_THROW_ON_ERROR);
            $reference=$m['reference']??null;$input=$m['input']??null;
            $this->require(is_string($reference) && preg_match('/^SYN-PLAN-[0-9]{1,12}$/D',$reference)===1 &&
                !isset($refs[$reference]) && is_array($input));
            [$next,$output]=$this->project($source,$state,$input);
            $expected=$this->evidence($source,$reference,$input,$next,$output,++$revision,$prior);
            $this->require($m===$expected);
            $refs[$reference]=$m;$prior=$m['snapshot'];$state=$next;
        }
        return [$state,$revision,$prior,$refs];
    }
    private function evidence(array $source,string $reference,array $input,array $state,array $output,int $revision,?string $prior): array
    {
        $body=['companyId'=>$source['companyId'],'sourceKind'=>$source['sourceKind'],'sourceId'=>$source['sourceId'],
            'sourceFingerprint'=>$source['sourceFingerprint'],'partnerId'=>$source['partnerId'],'reference'=>$reference,
            'input'=>$input,'result'=>$output,'capacity'=>$state,'revision'=>$revision,'previous'=>$prior,
            'syntheticOnly'=>true,'invoiceCreated'=>false,'posted'=>false,'paid'=>false,'sent'=>false];
        return $body+['snapshot'=>$this->hash($body)];
    }
    public function plan(int $company,int $actor,string $sourceKind,int $sourceId,string $reference,array $input,string $action='preview',?string $expected=null): array
    {
        $this->require(CrmQaDatabase::allowed() && config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            preg_match('/^SYN-PLAN-[0-9]{1,12}$/D',$reference)===1 && in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$actor,$sourceKind,$sourceId,$reference,$input,$action,$expected) {
            $source=$this->source($company,$actor,$sourceKind,$sourceId,$action==='apply');
            [$state,$revision,$prior,$refs]=$this->history($company,$source);
            if (isset($refs[$reference])) {
                $saved=$refs[$reference];
                $this->require($saved['input']===$input && ($action==='preview'||hash_equals($saved['snapshot'],$expected)));
                return $saved+['replayed'=>true];
            }
            $this->require($revision<100);
            [$next,$output]=$this->project($source,$state,$input);
            $result=$this->evidence($source,$reference,$input,$next,$output,$revision+1,$prior);
            if ($action==='apply') {
                $this->require(hash_equals($result['snapshot'],$expected));
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_commercial_plan',
                    'entity_id'=>$sourceKind.'-'.$sourceId,'event_type'=>'synthetic_commercial.plan_saved',
                    'metadata'=>json_encode($result,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            }
            return $result+['replayed'=>false];
        },1);
    }

    /** Recompute a saved recurrence, never materialize an unsaved preview. */
    public function recurringOccurrence(int $company,int $actor,int $sourceId,string $reference,int $index,bool $write): array
    {
        $this->require(CrmQaDatabase::allowed() && config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            $sourceId>0 && $sourceId<=99999999 && $index>=1 && $index<=12);
        return DB::transaction(function() use($company,$actor,$sourceId,$reference,$index,$write) {
            $source=$this->source($company,$actor,'issued_invoice',$sourceId,$write);
            [,,,$refs]=$this->history($company,$source);
            $plan=$refs[$reference]??null;
            $this->require(is_array($plan) && ($plan['input']['kind']??null)==='recurring' &&
                isset($plan['result']['dates'][$index-1]));
            $date=$plan['result']['dates'][$index-1];
            $row=DB::table('issued_invoices')->where('company_id',$company)->where('id',$sourceId)->first();
            $due=(string)$row->due_date;$this->validDate($due);
            $this->require($due>=$source['date']);
            $term=(new \DateTimeImmutable($source['date']))->diff(new \DateTimeImmutable($due))->days;
            $this->require(is_int($term) && $term<=365);
            $nextDue=(new \DateTimeImmutable($date))->modify('+'.$term.' days')->format('Y-m-d');
            $this->validDate($nextDue);
            return ['sourceInvoiceId'=>$sourceId,'planReference'=>$reference,'planSnapshot'=>$plan['snapshot'],
                'sourceFingerprint'=>$source['sourceFingerprint'],'occurrence'=>$index,
                'reference'=>'SYN-OUT-97'.str_pad((string)$sourceId,8,'0',STR_PAD_LEFT).str_pad((string)$index,2,'0',STR_PAD_LEFT),
                'partnerId'=>$source['partnerId'],'issueDate'=>$date,'dueDate'=>$nextDue,'items'=>$source['items']];
        },1);
    }
}
