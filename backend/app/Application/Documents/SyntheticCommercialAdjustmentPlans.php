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

    private function ledgerCents(mixed $value): int
    {
        $s=(string)$value;
        $this->require(preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',$s)===1);
        return \App\Domain\Accounting\BalanceCalculator::toCents($s);
    }

    /** Read independent, posted QA journal evidence; never post or allocate a payment. */
    public function journalEvidence(int $company,int $actor,string $sourceKind,int $sourceId,string $reference,bool $allowDraft=false): array
    {
        $this->require(CrmQaDatabase::allowed() && config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            preg_match('/^SYN-PLAN-[0-9]{1,12}$/D',$reference)===1);
        return DB::transaction(function() use($company,$actor,$sourceKind,$sourceId,$reference,$allowDraft) {
            $source=$this->source($company,$actor,$sourceKind,$sourceId,false);
            \App\Application\Accounting\LedgerPostingGuard::requireWriter($company,$actor);
            // The source read guard also enforces active membership, verified user and privileged MFA.
            [,,,$refs]=$this->history($company,$source);
            $plan=$refs[$reference]??null;
            $kind=$plan['input']['kind']??null;
            $this->require(is_array($plan) && in_array($kind,['advance','credit','return'],true));
            $saved=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_commercial_plan')
                ->where('entity_id',$sourceKind.'-'.$sourceId)->where('event_type','synthetic_commercial.plan_saved')
                ->orderBy('id')->limit(101)->get()->filter(fn($r)=>(json_decode($r->metadata,true,24,JSON_THROW_ON_ERROR)['reference']??null)===$reference);
            $this->require($saved->count()===1);
            $event=$saved->first();
            $documentRef='SYN-ADJ-PLAN-'.$event->id;
            $party='SYN-PART-'.$source['partnerId'];
            $date=$plan['input']['date'];
            $output=$plan['result'];
            if ($kind==='advance') {
                $amount=$output['requestedGrossCents'];
                $expected=[['synthetic_bank',$amount,0,null],['synthetic_customer_advance',0,$amount,$party]];
            } else {
                $amount=-$output['grossCents'];
                $expected=[['synthetic_revenue',-$output['netCents'],0,null]];
                if ($output['taxCents']!==0) $expected[]=['synthetic_vat_output',-$output['taxCents'],0,null];
                $expected[]=['synthetic_receivable',0,$amount,$party];
            }
            $body=['companyId'=>$company,'sourceKind'=>$sourceKind,'sourceId'=>$sourceId,'planReference'=>$reference,
                'planSnapshot'=>$plan['snapshot'],'documentRef'=>$documentRef,'kind'=>$kind,'amountCents'=>$amount,
                'expectedLines'=>array_map(fn($l)=>['accountType'=>$l[0],'debitCents'=>$l[1],'creditCents'=>$l[2],'counterparty'=>$l[3]],$expected),
                'syntheticOnly'=>true,'bankConfirmed'=>false,'taxFiled'=>false,'stockMovementAllowed'=>false,
                'postingAllowed'=>false,'paymentAllowed'=>false,'invoiceCreated'=>false];
            $journals=DB::table('journals')->where('company_id',$company)->where('document_ref',$documentRef)
                ->limit(2)->lockForUpdate()->get();
            if ($journals->isEmpty()) {
                $body+=['status'=>'awaiting_journal','journalId'=>null,'journalFingerprint'=>null];
                return $body+['snapshot'=>$this->hash($body)];
            }
            $this->require($journals->count()===1);
            $journal=$journals->first();
            $draft=$journal->status==='draft';
            $this->require((($draft && $allowDraft && $journal->posted_by===null && $journal->posted_at===null) ||
                ($journal->status==='posted' && $journal->posted_by!==null && $journal->posted_at!==null &&
                (int)$journal->posted_by!==(int)$event->actor_user_id && (int)$journal->posted_by!==(int)$journal->created_by)) &&
                $journal->reversal_of_id===null &&
                $journal->description==='Synthetic isolated journal' && $journal->posting_date===$date &&
                preg_match('/^SYN-ADJ-[0-9]{1,12}$/D',$journal->number)===1 &&
                !DB::table('journals')->where('reversal_of_id',$journal->id)->exists());
            $period=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
                ->where('p.id',$journal->accounting_period_id)->where('y.id',$journal->fiscal_year_id)->where('y.company_id',$company)
                ->where('p.starts_on','<=',$date)->where('p.ends_on','>=',$date)->where('y.starts_on','<=',$date)
                ->where('y.ends_on','>=',$date)->first(['p.id']);
            $this->require($period!==null);
            $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
                ->where('entity_id',(string)$journal->id)->where('event_type','journal.posted')->limit(2)->get();
            if ($draft) $this->require($audit->isEmpty());
            else $this->require($audit->count()===1 && (int)$audit->first()->actor_user_id===(int)$journal->posted_by &&
                json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$journal->number,'period_id'=>(int)$journal->accounting_period_id]);
            $lines=\App\Application\Accounting\LedgerPostingGuard::journalEntries($company,(int)$journal->id);
            $this->require(count($lines)===count($expected));
            $actual=[];
            foreach ($lines as $i=>$line) {
                $a=DB::table('accounts')->where('company_id',$company)->where('id',$line->account_id)->first();
                $this->require($a!==null && preg_match('/^[0-9]{3,8}$/D',$a->code)===1 && $a->name==='Synthetic account '.$a->code &&
                    (int)$line->line_no===$i+1 && $line->tax_code_id===null && $line->cost_center_id===null &&
                    $line->open_item_ref===null && $line->description===null);
                $actual[]=[$a->type,$this->ledgerCents($line->debit),$this->ledgerCents($line->credit),$line->counterparty_ref];
            }
            $this->require($actual===$expected);
            $body+=['status'=>$draft?'draft_prepared':'matched_synthetic_journal','journalId'=>(int)$journal->id,
                'journalFingerprint'=>$this->hash([(array)$journal,$lines,$draft?null:(int)$audit->first()->id])];
            return $body+['snapshot'=>$this->hash($body)];
        },1);
    }

    /** Document origin is the saved plan event, not arbitrary caller-provided invoice data. */
    public function adjustmentDocumentProof(int $company,int $actor,int $planEventId,bool $write): array
    {
        $this->require(CrmQaDatabase::allowed() && config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            $planEventId>0);
        return DB::transaction(function() use($company,$actor,$planEventId,$write) {
            $event=DB::table('audit_logs')->where('company_id',$company)->where('id',$planEventId)
                ->where('entity_type','synthetic_commercial_plan')->where('event_type','synthetic_commercial.plan_saved')->first();
            $this->require($event!==null);
            $plan=json_decode($event->metadata,true,24,JSON_THROW_ON_ERROR);
            $sourceKind=$plan['sourceKind']??null;$sourceId=$plan['sourceId']??null;$reference=$plan['reference']??null;
            $this->require(is_string($sourceKind) && is_int($sourceId) && is_string($reference) &&
                $event->entity_id===$sourceKind.'-'.$sourceId);
            $source=$this->source($company,$actor,$sourceKind,$sourceId,$write);
            [,,,$refs]=$this->history($company,$source);
            $this->require(isset($refs[$reference]) && $refs[$reference]===$plan);
            $workflow=$this->journalWorkflow($company,$actor,$planEventId);
            $journal=$workflow['evidence'];
            $this->require($journal['status']==='matched_synthetic_journal' &&
                $journal['documentRef']==='SYN-ADJ-PLAN-'.$planEventId &&
                $journal['planSnapshot']===$plan['snapshot']);
            $kind=$plan['input']['kind'];$result=$plan['result'];
            return ['companyId'=>$company,'kind'=>'adjustment_document','documentId'=>$planEventId,
                'adjustmentKind'=>$kind,'sourceKind'=>$sourceKind,'sourceId'=>$sourceId,'partnerId'=>$source['partnerId'],
                'reference'=>$reference,'date'=>$plan['input']['date'],'planSnapshot'=>$plan['snapshot'],
                'journalId'=>$journal['journalId'],'journalFingerprint'=>$journal['journalFingerprint'],
                'sourceFingerprint'=>$this->hash([$source['sourceFingerprint'],$plan['snapshot'],$journal['snapshot']]),
                'grossCents'=>$kind==='advance'?$result['requestedGrossCents']:$result['grossCents'],
                'netCents'=>$kind==='advance'?null:$result['netCents'],'taxCents'=>$kind==='advance'?null:$result['taxCents'],
                'lines'=>$kind==='advance'?[]:$result['lines'],'syntheticOnly'=>true,'bankConfirmed'=>false,
                'taxFiled'=>false,'stockMovementAllowed'=>false,'invoiceCreated'=>false,'sent'=>false];
        },1);
    }

    private function workflowEvent(int $company,int $eventId): object
    {
        $event=DB::table('audit_logs')->where('company_id',$company)->where('id',$eventId)
            ->where('entity_type','synthetic_commercial_plan')->where('event_type','synthetic_commercial.plan_saved')->first();
        $this->require($event!==null);
        return $event;
    }
    private function approvalPermission(int $company,int $actor): void
    {
        $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
            ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)->whereNotNull('u.email_verified_at')
            ->where('p.key','invoices.approve')
            ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
    }
    private function draftIdentity(object $j,array $lines): string
    {
        return $this->hash([(int)$j->id,(int)$j->company_id,(int)$j->fiscal_year_id,(int)$j->accounting_period_id,
            $j->number,$j->document_ref,$j->posting_date,$j->description,(int)$j->created_by,$lines]);
    }
    /** Explicit managed adjustment journal preparation, optional approval and readback. */
    public function journalWorkflow(int $company,int $actor,int $eventId,string $action='preview',?string $expected=null): array
    {
        $this->require(CrmQaDatabase::allowed() && config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            config('finai.synthetic_open_item_settlement_enabled',false) && $eventId>0 && $eventId<=999999999999 &&
            in_array($action,['preview','prepare','approve'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$actor,$eventId,$action,$expected) {
            $event=$this->workflowEvent($company,$eventId);
            $plan=json_decode($event->metadata,true,24,JSON_THROW_ON_ERROR);
            $kind=$plan['sourceKind']??null;$id=$plan['sourceId']??null;$ref=$plan['reference']??null;
            $this->require(is_string($kind) && is_int($id) && is_string($ref) && $event->entity_id===$kind.'-'.$id);
            $source=$this->source($company,$actor,$kind,$id,$action==='prepare');
            $evidence=$this->journalEvidence($company,$actor,$kind,$id,$ref,true);
            $this->require($evidence['documentRef']==='SYN-ADJ-PLAN-'.$eventId && $evidence['planSnapshot']===$plan['snapshot']);
            $policy=\App\Domain\Documents\DocumentApprovalPolicy::forCompany($company);
            $type=$evidence['kind']==='advance'?'advance_invoice':'credit_note';
            $approvalRequired=\App\Domain\Documents\DocumentApprovalPolicy::requiresApproval($type,$policy['defaultMode'],$policy['overrides']);
            $body=['companyId'=>$company,'eventId'=>$eventId,'kind'=>$evidence['kind'],'documentType'=>$type,
                'policy'=>$policy,'requiresApproval'=>$approvalRequired,'evidence'=>$evidence,
                'preparedSnapshot'=>null,'approved'=>false,'syntheticOnly'=>true,'paymentAllowed'=>false,'postingAllowed'=>false];
            $date=$plan['input']['date'];$number='SYN-ADJ-'.$eventId;
            $jid=$evidence['journalId'];
            if ($jid!==null) {
                $journal=DB::table('journals')->where('company_id',$company)->where('id',$jid)->first();
                $this->require($journal!==null && $journal->number===$number);
                $identity=$this->draftIdentity($journal,\App\Application\Accounting\LedgerPostingGuard::journalEntries($company,$jid));
                $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_adjustment_workflow')
                    ->where('entity_id',(string)$jid)->where('event_type','synthetic_adjustment.prepared')->limit(2)->get();
                $prepared=['eventId'=>$eventId,'planSnapshot'=>$plan['snapshot'],'policy'=>$policy,'draftIdentity'=>$identity];
                $this->require($records->count()===1 && (int)$records->first()->actor_user_id===(int)$journal->created_by &&
                    json_decode($records->first()->metadata,true,24,JSON_THROW_ON_ERROR)===$prepared);
                $body['preparedSnapshot']=$this->hash($prepared);
                $approvals=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_adjustment_workflow')
                    ->where('entity_id',(string)$jid)->where('event_type','synthetic_adjustment.approved')->limit(2)->get();
                $this->require($approvals->count()<=1);
                if ($approvals->isNotEmpty()) {
                    $approval=$approvals->first();$approver=(int)$approval->actor_user_id;
                    $this->require($approvalRequired && $approver!==(int)$journal->created_by && $approver!==(int)$event->actor_user_id &&
                        json_decode($approval->metadata,true,16,JSON_THROW_ON_ERROR)===['preparedSnapshot'=>$body['preparedSnapshot']]);
                    $this->approvalPermission($company,$approver);
                    $body['approved']=true;
                }
                if ($evidence['status']==='matched_synthetic_journal')
                    $this->require(!$approvalRequired||$body['approved']);
            }
            $snapshot=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            if ($action==='prepare') {
                $this->require($evidence['status']==='awaiting_journal' &&
                    !DB::table('journals')->where('company_id',$company)->where('number',$number)->exists());
                $periods=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
                    ->where('y.company_id',$company)->where('p.starts_on','<=',$date)->where('p.ends_on','>=',$date)
                    ->where('y.starts_on','<=',$date)->where('y.ends_on','>=',$date)->limit(2)->get(['p.id','p.fiscal_year_id']);
                $this->require($periods->count()===1);$period=$periods->first();
                \App\Application\Accounting\LedgerPostingGuard::openPeriod($company,(int)$period->fiscal_year_id,(int)$period->id);
                $lines=[];
                foreach ($evidence['expectedLines'] as $i=>$line) {
                    $accounts=DB::table('accounts')->where('company_id',$company)->where('type',$line['accountType'])
                        ->where('active',true)->where('postable',true)->limit(2)->get();
                    $this->require($accounts->count()===1);$account=$accounts->first();
                    $this->require(preg_match('/^[0-9]{3,8}$/D',$account->code)===1 && $account->name==='Synthetic account '.$account->code);
                    $money=static fn(int $n):string=>intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
                    $lines[]=['line_no'=>$i+1,'account_id'=>$account->id,'debit'=>$money($line['debitCents']),
                        'credit'=>$money($line['creditCents']),'counterparty_ref'=>$line['counterparty'],'created_at'=>now(),'updated_at'=>now()];
                }
                $jid=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$period->fiscal_year_id,
                    'accounting_period_id'=>$period->id,'number'=>$number,'document_ref'=>$evidence['documentRef'],
                    'posting_date'=>$date,'description'=>'Synthetic isolated journal','status'=>'draft',
                    'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                DB::table('journal_entries')->insert(array_map(fn($l)=>$l+['journal_id'=>$jid],$lines));
                $journal=DB::table('journals')->where('id',$jid)->first();
                $identity=$this->draftIdentity($journal,\App\Application\Accounting\LedgerPostingGuard::journalEntries($company,$jid));
                $meta=['eventId'=>$eventId,'planSnapshot'=>$plan['snapshot'],'policy'=>$policy,'draftIdentity'=>$identity];
                $auditType='synthetic_adjustment.prepared';
            } else {
                $this->require($evidence['status']==='draft_prepared' && $approvalRequired && !$body['approved'] &&
                    $actor!==(int)$journal->created_by && $actor!==(int)$event->actor_user_id);
                $this->approvalPermission($company,$actor);
                $meta=['preparedSnapshot'=>$body['preparedSnapshot']];$auditType='synthetic_adjustment.approved';
            }
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_adjustment_workflow',
                'entity_id'=>(string)$jid,'event_type'=>$auditType,'metadata'=>json_encode($meta,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            return $this->journalWorkflow($company,$actor,$eventId);
        },1);
    }

    /** Invoked by the existing posting service before writing a reserved adjustment journal. */
    public function assertAdjustmentPostingAllowed(object $journal,int $actor): void
    {
        $this->require($journal->status==='draft' && $actor!==(int)$journal->created_by &&
            preg_match('/^SYN-ADJ-PLAN-([1-9][0-9]{0,11})$/D',(string)$journal->document_ref,$m)===1);
        $company=(int)$journal->company_id;$eventId=(int)$m[1];
        $event=$this->workflowEvent($company,$eventId);
        $this->require($actor!==(int)$event->actor_user_id);
        $proof=$this->journalWorkflow($company,$actor,$eventId);
        $this->require($proof['evidence']['status']==='draft_prepared' && $proof['evidence']['journalId']===(int)$journal->id &&
            (!$proof['requiresApproval']||$proof['approved']));
    }

    /** QA-only proportional VAT projection for one uniform-rate source. No fiscal document or tax posting. */
    public function advanceTaxProjection(int $company,int $actor,int $eventId,int $previousGross): array
    {
        $this->require(CrmQaDatabase::allowed() && $previousGross>=0);
        return DB::transaction(function() use($company,$actor,$eventId,$previousGross) {
            $proof=$this->adjustmentDocumentProof($company,$actor,$eventId,false);
            $this->require($proof['adjustmentKind']==='advance' && $proof['sourceKind']==='proforma_invoice');
            $source=$this->source($company,$actor,'proforma_invoice',$proof['sourceId'],false);
            $rates=array_values(array_unique(array_column($source['items'],'taxPermille')));
            $this->require(count($rates)===1 && in_array($rates[0],[0,95,220],true));
            $net=$vat=0;
            foreach ($source['items'] as $item) {
                $a=$this->amounts($item,$item['quantity']);$net+=$a['netCents'];$vat+=$a['taxCents'];
            }
            $gross=$net+$vat;$amount=$proof['grossCents'];
            // Bound multiplication to integer-safe values; round cumulative proportional VAT.
            $this->require($gross>0 && $gross<=1000000000 && $amount>0 && $previousGross+$amount<=$gross);
            $before=intdiv($previousGross*$vat+intdiv($gross,2),$gross);
            $after=intdiv(($previousGross+$amount)*$vat+intdiv($gross,2),$gross);
            $tax=$after-$before;
            return ['ratePermille'=>$rates[0],'sourceGrossCents'=>$gross,'sourceNetCents'=>$net,'sourceTaxCents'=>$vat,
                'previousGrossCents'=>$previousGross,'cumulativeGrossCents'=>$previousGross+$amount,
                'grossCents'=>$amount,'netCents'=>$amount-$tax,'taxCents'=>$tax,
                'method'=>'synthetic_source_proportional_cumulative','syntheticOnly'=>true,'taxFiled'=>false,'taxPosted'=>false];
        },1);
    }
}
