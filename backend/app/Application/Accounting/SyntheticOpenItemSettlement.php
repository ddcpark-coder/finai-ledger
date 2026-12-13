<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\BalanceCalculator;
use Illuminate\Support\Facades\DB;

/** Read and allocate synthetic posted entries, without changing financial tables. */
final class SyntheticOpenItemSettlement
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Invalid or unavailable synthetic open item settlement.');
    }

    private function transaction(int $company,int $actor,callable $fn): mixed
    {
        $this->require(app()->environment('local','testing') && config('database.default')==='sqlite' &&
            DB::connection()->getDriverName()==='sqlite' && config('finai.synthetic_open_item_settlement_enabled',false));
        return DB::transaction(function() use($company,$actor,$fn) {
            $this->require(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first()!==null);
            LedgerPostingGuard::requireWriter($company,$actor);
            // Preserve administrator MFA requirement in this synthetic service.
            $this->require(DB::table('company_user as m')->join('roles as r','r.id','=','m.role_id')
                ->join('users as u','u.id','=','m.user_id')->where('m.company_id',$company)->where('m.user_id',$actor)
                ->where('m.status','active')->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])
                    ->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
            return $fn();
        },1);
    }

    private function date(string $s): string
    {
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return $s;
    }

    private function cents(mixed $v): int
    {
        $s=(string)$v;
        $this->require((bool)preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',$s));
        return BalanceCalculator::toCents($s);
    }

    private function hash(array $p): string
    {
        return hash('sha256',json_encode($p,JSON_THROW_ON_ERROR));
    }

    private function entry(int $company,int $id,string $kind): array
    {
        $e=DB::table('journal_entries')->where('id',$id)->lockForUpdate()->first();
        $this->require($e!==null);
        $j=DB::table('journals')->where('id',$e->journal_id)->where('company_id',$company)
            ->where('status','posted')->lockForUpdate()->first();
        $this->require($j!==null && $j->reversal_of_id===null && $j->posted_by!==null && $j->posted_at!==null &&
            $j->description==='Synthetic isolated journal' &&
            (bool)preg_match($kind==='source'?'/^SYN-INV-[0-9]{1,12}$/D':'/^SYN-PAY-[0-9]{1,12}$/D',$j->number) &&
            !DB::table('journals')->where('reversal_of_id',$j->id)->exists());
        if ($kind==='payment') $this->require(!str_starts_with((string)$j->document_ref,'SYN-ADJ-PLAN-') &&
            !str_starts_with((string)$j->document_ref,'SYN-ADV-CLR-') &&
            !DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_clearing')
                ->where('entity_id',(string)$j->id)->where('event_type','synthetic_advance.clearing_prepared')->exists() &&
            !DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_adjustment_workflow')
                ->where('entity_id',(string)$j->id)->where('event_type','synthetic_adjustment.prepared')->exists());
        $account=DB::table('accounts')->where('id',$e->account_id)->where('company_id',$company)->where('active',true)
            ->where('postable',true)->where('requires_open_item',true)->first();
        $this->require($account!==null && (bool)preg_match('/^[0-9]{3,8}$/D',$account->code) &&
            $account->name==='Synthetic account '.$account->code &&
            in_array($account->type,['synthetic_receivable','synthetic_payable'],true) &&
            is_string($e->counterparty_ref) && (bool)preg_match('/^SYN-PART-[0-9]{1,12}$/D',$e->counterparty_ref));
        $d=$this->cents($e->debit);$c=$this->cents($e->credit);
        $this->require(($d>0 && $c===0)||($c>0 && $d===0));
        $receivable=$account->type==='synthetic_receivable';
        $this->require(($d>0)===($kind==='source'?$receivable:!$receivable));
        $lines=LedgerPostingGuard::journalEntries($company,(int)$j->id);
        $this->require(count($lines)<=100);
        foreach ($lines as $line) {
            $a=DB::table('accounts')->where('id',$line->account_id)->where('company_id',$company)->first();
            $this->require($a!==null && (bool)preg_match('/^[0-9]{3,8}$/D',$a->code) &&
                $a->name==='Synthetic account '.$a->code);
            $this->cents($line->debit);$this->cents($line->credit);
        }
        $this->require($kind==='source'?is_string($e->open_item_ref) &&
            (bool)preg_match('/^SYN-OI-[0-9]{1,12}$/D',$e->open_item_ref):$e->open_item_ref===null);
        $data=['id'=>$id,'journalId'=>(int)$j->id,'journalNumber'=>$j->number,'postingDate'=>$this->date($j->posting_date),
            'yearId'=>(int)$j->fiscal_year_id,'periodId'=>(int)$j->accounting_period_id,
            'accountId'=>(int)$e->account_id,'counterparty'=>$e->counterparty_ref,'itemReference'=>$e->open_item_ref,
            'direction'=>$receivable?'receivable':'payable','amountCents'=>$d+$c];
        return $data+['snapshot'=>$this->hash($data)];
    }

    private function item(int $company,int $id): array
    {
        $r=DB::table('open_items')->where('company_id',$company)->where('id',$id)->lockForUpdate()->first();
        $this->require($r!==null && $r->currency==='EUR' && $r->status==='open' &&
            is_string($r->reference) && (bool)preg_match('/^SYN-OI-[0-9]{1,12}$/D',$r->reference) &&
            is_string($r->due_date));
        $e=$this->entry($company,(int)$r->source_journal_entry_id,'source');
        $amount=$this->cents($r->original_amount);
        $this->require($amount>0 && $amount===$this->cents($r->open_amount) && $amount===$e['amountCents'] &&
            (int)$r->account_id===$e['accountId'] && $r->counterparty_ref===$e['counterparty'] &&
            $r->reference===$e['itemReference'] && $this->date($r->due_date)>=$e['postingDate'] &&
            DB::table('open_items')->where('source_journal_entry_id',$r->source_journal_entry_id)->count()===1);
        $data=['id'=>$id,'reference'=>$r->reference,'dueDate'=>$r->due_date,'source'=>$e,'originalCents'=>$amount];
        return $data+['snapshot'=>$this->hash($data)];
    }

    private function history(int $company,string $field,int $id,array $source,string $key): array
    {
        $rows=DB::table('qa_open_item_allocations')->where('company_id',$company)->where($field,$id)
            ->orderBy('id')->limit(101)->lockForUpdate()->get();
        $this->require($rows->count()<=100);
        $used=0;$snapshots=[];$latestDate=null;$active=0;
        foreach ($rows as $r) {
            $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
            $this->require(is_array($p) && ($p['companyId']??null)===$company &&
                ($p['reference']??null)===$r->reference && ($p['item']['id']??null)===(int)$r->open_item_id &&
                ($p['payment']['id']??null)===(int)$r->payment_entry_id &&
                ($p[$key]['snapshot']??null)===$source['snapshot'] &&
                ($p['amountCents']??null)===(int)$r->cents && (int)$r->cents>0 &&
                $this->hash($p)===$r->snapshot);
            $snapshots[]=$r->snapshot;
            $date=$this->date($p['effectiveDate']??$p['payment']['postingDate']);
            $rev=$this->reversal($company,$r);
            if ($rev!==null) {
                $snapshots[]=$rev['snapshot'];
                $date=$rev['effectiveDate'];
            } else {
                // Both sides must still be valid, even when viewing only one side.
                $other=$key==='item'?$this->entry($company,(int)$r->payment_entry_id,'payment'):
                    $this->item($company,(int)$r->open_item_id);
                $this->require(($p[$key==='item'?'payment':'item']['snapshot']??null)===$other['snapshot']);
                $used+=(int)$r->cents;$active++;
            }
            if ($latestDate===null || $date>$latestDate) $latestDate=$date;
        }
        $count=$rows->count();
        if ($key==='item') {
            $corrections=$this->correctionHistory($company,$source);
            $used+=$corrections['used'];$count+=$corrections['count'];$active+=$corrections['active'];
            $snapshots=array_merge($snapshots,$corrections['snapshots']);
            if ($corrections['latestDate']!==null && ($latestDate===null || $corrections['latestDate']>$latestDate))
                $latestDate=$corrections['latestDate'];
            $advances=$this->advanceClearingHistory($company,$source);
            $used+=$advances['used'];$count+=$advances['count'];$active+=$advances['active'];
            $snapshots=array_merge($snapshots,$advances['snapshots']);
            if ($advances['latestDate']!==null && ($latestDate===null || $advances['latestDate']>$latestDate))
                $latestDate=$advances['latestDate'];
        }
        $limit=$source['originalCents']??$source['amountCents'];
        $this->require($used<=$limit && $count<=100);
        return ['used'=>$used,'remaining'=>$limit-$used,'snapshots'=>$snapshots,'count'=>$count,
            'active'=>$active,'latestDate'=>$latestDate];
    }

    /** Preview/apply one partial allocation, not an actual bank reconciliation or posting. */
    public function allocate(int $company,int $actor,int $itemId,int $paymentId,int $amount,string $reference,
        string $action,?string $expected=null,?string $effectiveDate=null,?int $yearId=null,?int $periodId=null): array
    {
        $this->require(($effectiveDate===null && $yearId===null && $periodId===null) ||
            ($effectiveDate!==null && $yearId!==null && $periodId!==null));
        if ($effectiveDate!==null) $this->date($effectiveDate);
        $this->require($amount>0 && $amount<=1000000000000 &&
            (bool)preg_match('/^SYN-SET-[0-9]{1,12}$/D',$reference) &&
            in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$paymentId,$amount,$reference,$action,$expected,$effectiveDate,$yearId,$periodId) {
            $item=$this->item($company,$itemId);$payment=$this->entry($company,$paymentId,'payment');
            $this->require($item['source']['accountId']===$payment['accountId'] &&
                $item['source']['counterparty']===$payment['counterparty'] &&
                $payment['postingDate']>=$item['source']['postingDate']);
            $ih=$this->history($company,'open_item_id',$itemId,$item,'item');
            $ph=$this->history($company,'payment_entry_id',$paymentId,$payment,'payment');
            $prior=DB::table('qa_open_item_allocations')->where('company_id',$company)->where('reference',$reference)->first();
            if ($prior) {
                $this->require($action==='apply' && (int)$prior->actor_id===$actor &&
                    (int)$prior->open_item_id===$itemId && (int)$prior->payment_entry_id===$paymentId &&
                    (int)$prior->cents===$amount && hash_equals($prior->snapshot,$expected));
                $old=json_decode($prior->plan,true,32,JSON_THROW_ON_ERROR);
                $this->require(($old['effectiveDate']??null)===$effectiveDate &&
                    ($old['yearId']??null)===$yearId && ($old['periodId']??null)===$periodId);
                return $old+['snapshot'=>$prior->snapshot,'replayed'=>true,
                    'reversed'=>$this->reversal($company,$prior)!==null];
            }
            $date=$effectiveDate??$payment['postingDate'];
            $period=LedgerPostingGuard::openPeriod($company,$yearId??$payment['yearId'],$periodId??$payment['periodId']);
            $this->require($date>=$period->starts_on && $date<=$period->ends_on && $date>=$payment['postingDate'] &&
                $date>=($ih['latestDate']??$date) && $date>=($ph['latestDate']??$date) &&
                $amount<=$ih['remaining'] && $amount<=$ph['remaining'] &&
                $ih['count']<100 && $ph['count']<100);
            $body=['companyId'=>$company,'reference'=>$reference,'item'=>$item,'payment'=>$payment,'amountCents'=>$amount,
                'itemHistory'=>$ih['snapshots'],'paymentHistory'=>$ph['snapshots'],
                'itemRemainingCents'=>$ih['remaining']-$amount,'paymentRemainingCents'=>$ph['remaining']-$amount,
                'syntheticOnly'=>true,'posted'=>false];
            if ($effectiveDate!==null) $body+=['effectiveDate'=>$effectiveDate,'yearId'=>$yearId,'periodId'=>$periodId];
            $snapshot=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            DB::table('qa_open_item_allocations')->insert(['company_id'=>$company,'reference'=>$reference,'open_item_id'=>$itemId,
                'payment_entry_id'=>$paymentId,'cents'=>$amount,'snapshot'=>$snapshot,'plan'=>json_encode($body,JSON_THROW_ON_ERROR),
                'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>'synthetic_open_item.allocated',
                'entity_type'=>'synthetic_open_item','entity_id'=>$reference,'metadata'=>json_encode(['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),
                'created_at'=>now()]);
            return $body+['snapshot'=>$snapshot,'replayed'=>false];
        });
    }

    private function reversal(int $company,object $allocation): ?array
    {
        $r=DB::table('qa_open_item_reversals')->where('allocation_id',$allocation->id)->lockForUpdate()->first();
        if (!$r) return null;
        $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && (int)$r->company_id===$company && ($p['companyId']??null)===$company &&
            ($p['allocationId']??null)===(int)$allocation->id && ($p['allocationSnapshot']??null)===$allocation->snapshot &&
            ($p['reference']??null)===$r->reference && ($p['effectiveDate']??null)===$r->effective_date &&
            ($p['amountCents']??null)===(int)$allocation->cents && $this->hash($p)===$r->snapshot);
        $this->date($p['effectiveDate']);
        return $p+['snapshot'=>$r->snapshot];
    }

    /** Reverse a complete allocation; preserve original evidence and both financial sources. */
    public function reverseAllocation(int $company,int $actor,string $allocationReference,string $reference,
        string $date,int $year,int $period,string $action,?string $expected=null): array
    {
        $this->date($date);
        $this->require((bool)preg_match('/^SYN-SET-[0-9]{1,12}$/D',$allocationReference) &&
            (bool)preg_match('/^SYN-REV-[0-9]{1,12}$/D',$reference) &&
            in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,function() use($company,$actor,$allocationReference,$reference,$date,$year,$period,$action,$expected) {
            $a=DB::table('qa_open_item_allocations')->where('company_id',$company)->where('reference',$allocationReference)->lockForUpdate()->first();
            $this->require($a!==null);
            $item=$this->item($company,(int)$a->open_item_id);
            $payment=$this->entry($company,(int)$a->payment_entry_id,'payment');
            $ih=$this->history($company,'open_item_id',$item['id'],$item,'item');
            $ph=$this->history($company,'payment_entry_id',$payment['id'],$payment,'payment');
            $old=$this->reversal($company,$a);
            if ($old!==null) {
                $row=DB::table('qa_open_item_reversals')->where('allocation_id',$a->id)->first();
                $this->require($action==='apply' && (int)$row->actor_id===$actor &&
                    $old['reference']===$reference && $old['effectiveDate']===$date &&
                    $old['yearId']===$year && $old['periodId']===$period && hash_equals($old['snapshot'],$expected));
                return $old+['replayed'=>true];
            }
            $this->require(!DB::table('qa_open_item_reversals')->where('company_id',$company)->where('reference',$reference)->exists());
            $p=LedgerPostingGuard::openPeriod($company,$year,$period);
            $this->require($date>=$p->starts_on && $date<=$p->ends_on && $date>=$payment['postingDate'] &&
                $date>=($ih['latestDate']??$date) && $date>=($ph['latestDate']??$date));
            $amount=(int)$a->cents;
            $this->require($ih['used']>=$amount && $ph['used']>=$amount);
            $body=['companyId'=>$company,'reference'=>$reference,'allocationId'=>(int)$a->id,
                'allocationReference'=>$allocationReference,'allocationSnapshot'=>$a->snapshot,'effectiveDate'=>$date,
                'yearId'=>$year,'periodId'=>$period,'amountCents'=>$amount,'itemSnapshot'=>$item['snapshot'],
                'paymentSnapshot'=>$payment['snapshot'],'itemHistory'=>$ih['snapshots'],'paymentHistory'=>$ph['snapshots'],
                'itemRemainingCents'=>$ih['remaining']+$amount,'paymentRemainingCents'=>$ph['remaining']+$amount,
                'syntheticOnly'=>true,'posted'=>false];
            $snapshot=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            DB::table('qa_open_item_reversals')->insert(['company_id'=>$company,'allocation_id'=>$a->id,
                'reference'=>$reference,'effective_date'=>$date,'snapshot'=>$snapshot,'plan'=>json_encode($body,JSON_THROW_ON_ERROR),
                'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>'synthetic_open_item.reversed',
                'entity_type'=>'synthetic_open_item','entity_id'=>$reference,'metadata'=>json_encode(['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),
                'created_at'=>now()]);
            return $body+['snapshot'=>$snapshot,'replayed'=>false];
        });
    }

    /** Complete bounded settlement evidence for one QA closing cut-off. Reversed allocations must be reallocated before cut-off. */
    public function yearEndEvidence(int $company,int $actor,array $itemIds,array $paymentIds,string $start,string $end): array
    {
        $this->date($start);$this->date($end);
        $this->require(DB::connection()->getDatabaseName()===':memory:' && $start<=$end);
        foreach ([$itemIds,$paymentIds] as $ids) {
            $this->require(array_is_list($ids) && count($ids)<=100 && count(array_unique($ids,SORT_REGULAR))===count($ids));
            foreach ($ids as $id) $this->require(is_int($id) && $id>0);
        }
        return $this->transaction($company,$actor,function() use($company,$itemIds,$paymentIds,$start,$end) {
            $items=[];$payments=[];$remaining=[];$used=[];$correctionEvidence=[];$clearingEvidence=[];$reversalEvidence=[];
            foreach ($itemIds as $id) {
                $i=$this->item($company,$id);
                $this->require($i['source']['postingDate']>=$start && $i['source']['postingDate']<=$end);
                $correction=$this->correctionHistory($company,$i);$clearing=$this->advanceClearingHistory($company,$i);
                $this->require(($correction['latestDate']===null||$correction['latestDate']<=$end) &&
                    ($clearing['latestDate']===null||$clearing['latestDate']<=$end));
                foreach ($correction['details'] as $detail) {
                    $this->require($detail['effectiveDate']>=$start && ($detail['reversal']===null||$detail['reversal']['date']<=$end));
                    $correctionEvidence[]=['itemId'=>$id]+$detail;
                }
                foreach ($clearing['details'] as $detail) {
                    $this->require($detail['effectiveDate']>=$start &&
                        ($detail['reversal']===null||$detail['reversal']['date']<=$end));
                    $clearingEvidence[]=['itemId'=>$id]+$detail;
                }
                $items[$id]=$i;$remaining[$id]=$i['originalCents']-$correction['used']-$clearing['used'];
                $this->require($remaining[$id]>=0);
            }
            foreach ($paymentIds as $id) {
                $p=$this->entry($company,$id,'payment');
                $this->require($p['postingDate']>=$start && $p['postingDate']<=$end);
                $payments[$id]=$p;$used[$id]=0;
            }
            $rows=DB::table('qa_open_item_allocations')->where('company_id',$company)->orderBy('id')->limit(201)->get();
            $this->require($rows->count()<=200);
            $evidence=[];
            foreach ($rows as $a) {
                $iid=(int)$a->open_item_id;$pid=(int)$a->payment_entry_id;
                $i=$items[$iid]??null;$p=$payments[$pid]??null;
                $this->require($i!==null && $p!==null && $i['source']['accountId']===$p['accountId'] &&
                    $i['source']['counterparty']===$p['counterparty'] && $i['source']['direction']===$p['direction'] &&
                    $p['postingDate']>=$i['source']['postingDate']);
                $plan=json_decode($a->plan,true,32,JSON_THROW_ON_ERROR);
                $this->require(is_array($plan) && $this->hash($plan)===$a->snapshot &&
                    ($plan['companyId']??null)===$company && ($plan['reference']??null)===$a->reference &&
                    ($plan['item']??null)===$i && ($plan['payment']??null)===$p &&
                    ($plan['amountCents']??null)===(int)$a->cents && (int)$a->cents>0);
                $date=$this->date($plan['effectiveDate']??$p['postingDate']);
                $this->require($date>=$p['postingDate'] && $date<=$end);
                $year=$plan['yearId']??$p['yearId'];$period=$plan['periodId']??$p['periodId'];
                $cal=DB::table('accounting_periods as ap')->join('fiscal_years as fy','fy.id','=','ap.fiscal_year_id')
                    ->where('fy.company_id',$company)->where('fy.id',$year)->where('ap.id',$period)
                    ->where('ap.starts_on','<=',$date)->where('ap.ends_on','>=',$date)->exists();
                $this->require($cal);
                $rev=$this->reversal($company,$a);
                if ($rev===null) {
                    $remaining[$iid]-=(int)$a->cents;$used[$pid]+=(int)$a->cents;
                    $this->require($remaining[$iid]>=0 && $used[$pid]<=$p['amountCents']);
                } else {
                    $this->require(($rev['allocationReference']??null)===$a->reference &&
                        ($rev['itemSnapshot']??null)===$i['snapshot'] && ($rev['paymentSnapshot']??null)===$p['snapshot'] &&
                        ($rev['syntheticOnly']??null)===true && ($rev['posted']??null)===false &&
                        $rev['effectiveDate']>=$date && $rev['effectiveDate']<=$end &&
                        is_int($rev['yearId']??null) && is_int($rev['periodId']??null));
                    $this->require(DB::table('accounting_periods as ap')->join('fiscal_years as fy','fy.id','=','ap.fiscal_year_id')
                        ->where('fy.company_id',$company)->where('fy.id',$rev['yearId'])->where('ap.id',$rev['periodId'])
                        ->where('ap.starts_on','<=',$rev['effectiveDate'])->where('ap.ends_on','>=',$rev['effectiveDate'])->exists());
                    $reversalEvidence[]=['allocationId'=>(int)$a->id,'allocationSnapshot'=>$a->snapshot,
                        'reference'=>$rev['reference'],'effectiveDate'=>$rev['effectiveDate'],'yearId'=>$rev['yearId'],
                        'periodId'=>$rev['periodId'],'cents'=>(int)$a->cents,'snapshot'=>$rev['snapshot']];
                }
                $evidence[]=['allocationId'=>(int)$a->id,'itemId'=>$iid,'paymentEntryId'=>$pid,'effectiveDate'=>$date,
                    'cents'=>(int)$a->cents,'snapshot'=>$a->snapshot];
                if ($rev!==null) $evidence[count($evidence)-1]['reversalSnapshot']=$rev['snapshot'];
            }
            foreach ($items as $id=>$i) {
                $h=$this->history($company,'open_item_id',$id,$i,'item');
                $this->require($remaining[$id]===$h['remaining'] && ($h['latestDate']===null || $h['latestDate']<=$end));
            }
            foreach ($payments as $id=>$p) {
                $h=$this->history($company,'payment_entry_id',$id,$p,'payment');
                $this->require($used[$id]===$p['amountCents'] && $h['remaining']===0 &&
                    $h['latestDate']!==null && $h['latestDate']<=$end);
            }
            $this->require(DB::table('qa_open_item_reversals')->where('company_id',$company)->count()===count($reversalEvidence));
            // No silently omitted non-bank settlement records in this bounded company-wide evidence.
            foreach ([
                ['synthetic_adjustment_receivable','synthetic_adjustment.receivable_applied',count($correctionEvidence)],
                ['synthetic_advance_clearing','synthetic_advance.clearing_applied',count($clearingEvidence)],
            ] as [$type,$event,$count]) $this->require(DB::table('audit_logs')->where('company_id',$company)
                ->where('entity_type',$type)->where('event_type',$event)->count()===$count);
            $result=['remainingByItem'=>$remaining,'payments'=>array_values($payments),'allocations'=>$evidence,
                'syntheticOnly'=>true,'posted'=>false];
            if ($correctionEvidence!==[] || $clearingEvidence!==[]) $result+=['corrections'=>$correctionEvidence,'advanceClearings'=>$clearingEvidence];
            if ($reversalEvidence!==[]) $result['allocationReversals']=$reversalEvidence;
            return $result;
        });
    }

    /** Read-only payment reconciliation: explicit verified payment entry IDs, no bank connection. */
    public function paymentReconciliation(int $company,int $actor,array $ids): array
    {
        $this->require(array_is_list($ids) && count($ids)<=100 && count(array_unique($ids,SORT_REGULAR))===count($ids));
        return $this->transaction($company,$actor,function() use($company,$ids) {
            $rows=[];$totals=['receivable'=>['paymentCents'=>0,'allocatedCents'=>0,'unallocatedCents'=>0],
                'payable'=>['paymentCents'=>0,'allocatedCents'=>0,'unallocatedCents'=>0]];
            foreach ($ids as $id) {
                $this->require(is_int($id) && $id>0);
                $payment=$this->entry($company,$id,'payment');
                $h=$this->history($company,'payment_entry_id',$id,$payment,'payment');
                $amounts=['paymentCents'=>$payment['amountCents'],'allocatedCents'=>$h['used'],'unallocatedCents'=>$h['remaining']];
                foreach ($amounts as $key=>$v) $totals[$payment['direction']][$key]+=$v;
                $rows[]=['id'=>$id,'reference'=>$payment['journalNumber'],'direction'=>$payment['direction'],
                    'postingDate'=>$payment['postingDate'],'activeAllocations'=>$h['active'],
                    'status'=>$h['remaining']===0?'matched':($h['used']>0?'partial':'unmatched')]+$amounts;
            }
            return ['companyId'=>$company,'rows'=>$rows,'totals'=>$totals,'syntheticOnly'=>true,'posted'=>false];
        });
    }

    /** Strict opt-in synthetic bank pilot; reuse settlement tenant and MFA boundary. */
    private function bankTransaction(int $company,int $actor,bool $write,callable $fn,bool $verifiedAdvanceRead=false): mixed
    {
        $this->require(config('finai.synthetic_bank_statement_enabled',false) &&
            DB::connection()->getDriverName()==='sqlite' && (DB::connection()->getDatabaseName()===':memory:' ||
                (!$write && $verifiedAdvanceRead && \App\Application\CRM\CrmQaDatabase::allowed())));
        return $this->transaction($company,$actor,function() use($company,$actor,$write,$fn) {
            foreach ($write?['bank.read','bank.reconcile']:['bank.read'] as $permission) {
                $this->require(DB::table('company_user as m')->join('permission_role as pr','pr.role_id','=','m.role_id')
                    ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                    ->where('m.user_id',$actor)->where('m.status','active')->where('p.key',$permission)->exists());
            }
            return $fn();
        });
    }

    private function bankAccount(int $company,int $account): array
    {
        $r=DB::table('accounts')->where('id',$account)->where('company_id',$company)->where('active',true)
            ->where('postable',true)->where('requires_open_item',false)->where('type','synthetic_bank')->first();
        $this->require($r!==null && (bool)preg_match('/^[0-9]{3,8}$/D',$r->code) && $r->name==='Synthetic account '.$r->code);
        return ['id'=>$account,'code'=>$r->code];
    }

    /** Deliberately narrow normalized CSV, not a real bank's CSV or ISO 20022 adapter. */
    private function bankRows(string $csv): array
    {
        $this->require(strlen($csv)<=65536);
        $csv=str_replace("\r\n","\n",$csv);
        if (str_ends_with($csv,"\n")) $csv=substr($csv,0,-1);
        $lines=explode("\n",$csv);
        $this->require(array_shift($lines)==='transaction,date,partner,item_reference,amount_cents,currency' &&
            count($lines)>=1 && count($lines)<=200);
        $rows=[];$seen=[];
        foreach ($lines as $line) {
            $fields=explode(',',$line);
            $this->require(count($fields)===6);
            [$ref,$date,$partner,$item,$amount,$currency]=$fields;
            $this->require((bool)preg_match('/^SYN-BTX-[0-9]{1,12}$/D',$ref) && !isset($seen[$ref]) &&
                (bool)preg_match('/^SYN-PART-[0-9]{1,12}$/D',$partner) &&
                ($item==='' || (bool)preg_match('/^SYN-OI-[0-9]{1,12}$/D',$item)) &&
                (bool)preg_match('/^-?[1-9][0-9]{0,11}$/D',$amount) && $currency==='EUR');
            $rows[]=['reference'=>$ref,'date'=>$this->date($date),'partner'=>$partner,'itemReference'=>$item===''?null:$item,
                'signedCents'=>(int)$amount,'currency'=>'EUR'];
            $seen[$ref]=true;
        }
        return $rows;
    }

    private function bankStatementStored(int $company,object $row): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && ($p['companyId']??null)===$company &&
            ($p['reference']??null)===$row->reference && ($p['account']??null)===$this->bankAccount($company,(int)$row->account_id) &&
            $this->hash($p)===$row->snapshot && is_array($p['rows']??null) && count($p['rows'])>=1 && count($p['rows'])<=200);
        $stored=DB::table('qa_bank_transactions')->where('company_id',$company)->where('statement_id',$row->id)
            ->orderBy('id')->limit(201)->get();
        $this->require($stored->count()===count($p['rows']));
        foreach ($stored as $i=>$tx) {
            $data=['companyId'=>$company,'accountId'=>(int)$row->account_id,'statementSnapshot'=>$row->snapshot]+$p['rows'][$i];
            $this->require((int)$tx->account_id===(int)$row->account_id && $tx->reference===$data['reference'] &&
                json_decode($tx->plan,true,32,JSON_THROW_ON_ERROR)===$data && $this->hash($data)===$tx->snapshot);
        }
        return $p;
    }

    /** Convert the bounded synthetic XML subset into the same canonical CSV import. */
    public function importBankCamt053(int $company,int $actor,int $account,string $reference,string $xml,
        string $action,?string $expected=null): array
    {
        return $this->bankTransaction($company,$actor,true,function() use($company,$actor,$account,$reference,$xml,$action,$expected) {
            $bank=$this->bankAccount($company,$account);
            $csv=\App\Domain\Accounting\SyntheticCamt053::toCsv($xml,$reference,$bank['code']);
            return $this->importBankStatement($company,$actor,$account,$reference,$csv,$action,$expected);
        });
    }

    public function importBankStatement(int $company,int $actor,int $account,string $reference,string $csv,
        string $action,?string $expected=null): array
    {
        $this->require((bool)preg_match('/^SYN-BST-[0-9]{1,12}$/D',$reference) &&
            in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->bankTransaction($company,$actor,true,function() use($company,$actor,$account,$reference,$csv,$action,$expected) {
            $bank=$this->bankAccount($company,$account);$rows=$this->bankRows($csv);
            $body=['companyId'=>$company,'reference'=>$reference,'account'=>$bank,'rows'=>$rows,'syntheticOnly'=>true,'posted'=>false];
            $snapshot=$this->hash($body);
            $old=DB::table('qa_bank_statements')->where('company_id',$company)->where('reference',$reference)->lockForUpdate()->first();
            if ($old) {
                $this->require($action==='apply' && (int)$old->actor_id===$actor &&
                    hash_equals($snapshot,$expected) && $this->bankStatementStored($company,$old)===$body);
                return $body+['snapshot'=>$snapshot,'replayed'=>true];
            }
            foreach ($rows as $tx) $this->require(!DB::table('qa_bank_transactions')->where('company_id',$company)
                ->where('account_id',$account)->where('reference',$tx['reference'])->exists());
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            $id=DB::table('qa_bank_statements')->insertGetId(['company_id'=>$company,'account_id'=>$account,
                'reference'=>$reference,'snapshot'=>$snapshot,'plan'=>json_encode($body,JSON_THROW_ON_ERROR),
                'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            foreach ($rows as $tx) {
                $data=['companyId'=>$company,'accountId'=>$account,'statementSnapshot'=>$snapshot]+$tx;
                DB::table('qa_bank_transactions')->insert(['company_id'=>$company,'account_id'=>$account,
                    'statement_id'=>$id,'reference'=>$tx['reference'],'snapshot'=>$this->hash($data),'plan'=>json_encode($data,JSON_THROW_ON_ERROR)]);
            }
            $this->bankAudit($company,$actor,$reference,'imported',$snapshot);
            return $body+['snapshot'=>$snapshot,'replayed'=>false];
        });
    }

    private function bankAudit(int $company,int $actor,string $reference,string $event,string $snapshot): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,
            'event_type'=>'synthetic_bank.'.$event,'entity_type'=>'synthetic_bank','entity_id'=>$reference,
            'metadata'=>json_encode(['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }

    private function bankTx(int $company,int $account,string $reference): array
    {
        $r=DB::table('qa_bank_transactions')->where('company_id',$company)->where('account_id',$account)
            ->where('reference',$reference)->lockForUpdate()->first();
        $this->require($r!==null);
        $statement=DB::table('qa_bank_statements')->where('company_id',$company)->where('id',$r->statement_id)->first();
        $this->require($statement!==null);
        $this->bankStatementStored($company,$statement);
        $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(($p['companyId']??null)===$company && ($p['accountId']??null)===$account &&
            ($p['reference']??null)===$reference && $this->hash($p)===$r->snapshot);
        return ['id'=>(int)$r->id,'data'=>$p,'snapshot'=>$r->snapshot];
    }

    private function bankPayment(int $company,array $tx,int $paymentId): array
    {
        $this->require(!$this->advanceBankMarker($company,$tx['id']));
        $p=$this->entry($company,$paymentId,'payment');$d=$tx['data'];$signed=$d['signedCents'];
        $this->require($p['amountCents']===abs($signed) && $p['counterparty']===$d['partner'] &&
            $p['postingDate']===$d['date'] && ($signed>0)===($p['direction']==='receivable'));
        // Prove the bank side of the already posted synthetic two-line payment.
        $lines=DB::table('journal_entries')->where('journal_id',$p['journalId'])->orderBy('line_no')->get();
        $this->require($lines->count()===2);
        $other=$lines->first(fn($line)=>(int)$line->id!==$paymentId);
        $this->require($other!==null && (int)$other->account_id===$d['accountId'] &&
            $this->cents($other->debit)===max(0,$signed) && $this->cents($other->credit)===max(0,-$signed));
        return $p;
    }

    private function bankLinkEvidence(int $company,object $row): array
    {
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && (int)$row->company_id===$company && ($p['companyId']??null)===$company &&
            ($p['transactionId']??null)===(int)$row->transaction_id &&
            ($p['payment']['id']??null)===(int)$row->payment_entry_id && $this->hash($p)===$row->snapshot);
        return $p;
    }

    private function bankLinkRevocation(int $company,object $row): ?array
    {
        $r=DB::table('qa_bank_link_revocations')->where('link_id',$row->id)->first();
        if (!$r) return null;
        $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && (int)$r->company_id===$company && ($p['companyId']??null)===$company &&
            ($p['linkId']??null)===(int)$row->id && ($p['linkSnapshot']??null)===$row->snapshot &&
            ($p['reference']??null)===$r->reference && ($p['effectiveDate']??null)===$r->effective_date &&
            ($p['actorId']??null)===(int)$r->actor_id && $this->hash($p)===$r->snapshot);
        $this->date($p['effectiveDate']);
        return $p+['snapshot'=>$r->snapshot];
    }

    private function bankLinkHistory(int $company,string $field,int $id): array
    {
        $rows=DB::table('qa_bank_payment_links')->where($field,$id)->orderBy('id')->limit(21)->lockForUpdate()->get();
        $this->require($rows->count()<=20);
        $active=null;$snapshots=[];$latestDate=null;
        foreach ($rows as $r) {
            $p=$this->bankLinkEvidence($company,$r);$rev=$this->bankLinkRevocation($company,$r);
            $snapshots[]=$r->snapshot;
            $date=$this->date($p['effectiveDate']??$p['payment']['postingDate']);
            if ($rev!==null) {
                $this->require($rev['effectiveDate']>=$date);
                $snapshots[]=$rev['snapshot'];$date=$rev['effectiveDate'];
            } else {
                $this->require($active===null);$active=$r;
            }
            if ($latestDate===null || $date>$latestDate) $latestDate=$date;
        }
        return ['active'=>$active,'snapshots'=>$snapshots,'latestDate'=>$latestDate,'count'=>$rows->count()];
    }

    private function bankLinkStored(int $company,array $tx): ?array
    {
        $h=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
        $r=$h['active'];
        if (!$r) return null;
        $p=$this->bankLinkEvidence($company,$r);
        $payment=$this->bankPayment($company,$tx,(int)$r->payment_entry_id);
        $ph=$this->bankLinkHistory($company,'payment_entry_id',$payment['id']);
        $this->require($ph['active']!==null && (int)$ph['active']->id===(int)$r->id &&
            ($p['transactionSnapshot']??null)===$tx['snapshot'] && ($p['payment']??null)===$payment);
        return $p+['snapshot'=>$r->snapshot];
    }

    /** Explicit human confirmation; no ledger or open-item mutation. */
    public function linkBankPayment(int $company,int $actor,int $account,string $reference,int $paymentId,
        string $action,?string $expected=null,?string $effectiveDate=null,?int $yearId=null,?int $periodId=null): array
    {
        $this->require(($effectiveDate===null && $yearId===null && $periodId===null) ||
            ($effectiveDate!==null && $yearId!==null && $periodId!==null));
        if ($effectiveDate!==null) $this->date($effectiveDate);
        $this->require(in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->bankTransaction($company,$actor,true,function() use($company,$actor,$account,$reference,$paymentId,$action,$expected,$effectiveDate,$yearId,$periodId) {
            $tx=$this->bankTx($company,$account,$reference);$payment=$this->bankPayment($company,$tx,$paymentId);
            $th=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
            $ph=$this->bankLinkHistory($company,'payment_entry_id',$paymentId);
            $old=$this->bankLinkStored($company,$tx);
            if ($old!==null) {
                $r=$th['active'];
                $this->require($action==='apply' && (int)$r->actor_id===$actor &&
                    hash_equals($old['snapshot'],$expected) && $old['payment']===$payment &&
                    ($old['effectiveDate']??null)===$effectiveDate && ($old['yearId']??null)===$yearId &&
                    ($old['periodId']??null)===$periodId);
                return $old+['replayed'=>true];
            }
            $this->require($ph['active']===null && $th['count']<20 && $ph['count']<20);
            $body=['companyId'=>$company,'transactionId'=>$tx['id'],'transactionSnapshot'=>$tx['snapshot'],
                'payment'=>$payment,'syntheticOnly'=>true,'posted'=>false];
            if ($th['count']>0 || $ph['count']>0 || $effectiveDate!==null) {
                $this->require($effectiveDate!==null && $effectiveDate>=$payment['postingDate'] &&
                    $effectiveDate>=($th['latestDate']??$effectiveDate) && $effectiveDate>=($ph['latestDate']??$effectiveDate));
                $period=LedgerPostingGuard::openPeriod($company,$yearId,$periodId);
                $this->require($effectiveDate>=$period->starts_on && $effectiveDate<=$period->ends_on);
                $body+=['effectiveDate'=>$effectiveDate,'yearId'=>$yearId,'periodId'=>$periodId,
                    'transactionHistory'=>$th['snapshots'],'paymentHistory'=>$ph['snapshots']];
            }
            $snapshot=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            DB::table('qa_bank_payment_links')->insert(['company_id'=>$company,'transaction_id'=>$tx['id'],
                'payment_entry_id'=>$paymentId,'snapshot'=>$snapshot,'plan'=>json_encode($body,JSON_THROW_ON_ERROR),
                'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->bankAudit($company,$actor,$reference,'linked',$snapshot);
            return $body+['snapshot'=>$snapshot,'replayed'=>false];
        });
    }

    /** Correct the evidence link only. Active settlements must be reversed first. */
    public function revokeBankPaymentLink(int $company,int $actor,int $account,string $transaction,string $reference,
        string $date,int $year,int $period,string $action,?string $expected=null): array
    {
        $this->date($date);
        $this->require((bool)preg_match('/^SYN-BREV-[0-9]{1,12}$/D',$reference) &&
            in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->bankTransaction($company,$actor,true,function() use($company,$actor,$account,$transaction,$reference,$date,$year,$period,$action,$expected) {
            $tx=$this->bankTx($company,$account,$transaction);
            $prior=DB::table('qa_bank_link_revocations')->where('company_id',$company)->where('reference',$reference)->first();
            if ($prior) {
                $r=DB::table('qa_bank_payment_links')->where('id',$prior->link_id)->first();
                $this->require($r!==null && (int)$r->transaction_id===$tx['id']);
                $this->bankLinkEvidence($company,$r);
                $old=$this->bankLinkRevocation($company,$r);
                $this->require($old!==null && $action==='apply' && $old['actorId']===$actor &&
                    $old['effectiveDate']===$date && $old['yearId']===$year && $old['periodId']===$period &&
                    hash_equals($old['snapshot'],$expected));
                return $old+['replayed'=>true];
            }
            $link=$this->bankLinkStored($company,$tx);$this->require($link!==null);
            $th=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
            $payment=$link['payment'];$ph=$this->bankLinkHistory($company,'payment_entry_id',$payment['id']);
            $alloc=$this->history($company,'payment_entry_id',$payment['id'],$payment,'payment');
            $p=LedgerPostingGuard::openPeriod($company,$year,$period);
            $this->require($alloc['active']===0 && $date>=$p->starts_on && $date<=$p->ends_on &&
                $date>=$th['latestDate'] && $date>=$ph['latestDate'] && $date>=($alloc['latestDate']??$date));
            $body=['companyId'=>$company,'actorId'=>$actor,'reference'=>$reference,
                'linkId'=>(int)$th['active']->id,'linkSnapshot'=>$link['snapshot'],'transactionSnapshot'=>$tx['snapshot'],
                'paymentSnapshot'=>$payment['snapshot'],'effectiveDate'=>$date,'yearId'=>$year,'periodId'=>$period,
                'transactionHistory'=>$th['snapshots'],'paymentHistory'=>$ph['snapshots'],'allocationHistory'=>$alloc['snapshots'],
                'syntheticOnly'=>true,'posted'=>false];
            $snapshot=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            DB::table('qa_bank_link_revocations')->insert(['company_id'=>$company,'link_id'=>$body['linkId'],
                'reference'=>$reference,'effective_date'=>$date,'snapshot'=>$snapshot,'plan'=>json_encode($body,JSON_THROW_ON_ERROR),
                'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $this->bankAudit($company,$actor,$reference,'link_revoked',$snapshot);
            return $body+['snapshot'=>$snapshot,'replayed'=>false];
        });
    }

    /** Read immutable link and revocation evidence; never reconstruct past financial balances. */
    public function bankPaymentLinkHistory(int $company,int $actor,int $account,string $reference): array
    {
        return $this->bankTransaction($company,$actor,false,function() use($company,$account,$reference) {
            $tx=$this->bankTx($company,$account,$reference);
            $h=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
            $rows=DB::table('qa_bank_payment_links')->where('transaction_id',$tx['id'])->orderBy('id')->limit(21)->get();
            $this->require($rows->count()===$h['count']);
            $events=[];
            foreach ($rows as $r) {
                $p=$this->bankLinkEvidence($company,$r);
                $this->require($p['transactionSnapshot']===$tx['snapshot']);
                $rev=$this->bankLinkRevocation($company,$r);
                $events[]=['link'=>$p+['snapshot'=>$r->snapshot],'revocation'=>$rev,
                    'status'=>$rev!==null?'revoked':'active'];
            }
            $active=$this->bankLinkStored($company,$tx);
            return ['companyId'=>$company,'reference'=>$reference,'events'=>$events,
                'activeSnapshot'=>$active['snapshot']??null,'syntheticOnly'=>true,'posted'=>false];
        });
    }

    /** Exact-reference suggestions, never apply a settlement automatically. */
    public function bankOpenItemSuggestions(int $company,int $actor,int $account,string $reference,array $ids): array
    {
        $this->require(array_is_list($ids) && count($ids)<=100 && count(array_unique($ids,SORT_REGULAR))===count($ids));
        return $this->bankTransaction($company,$actor,false,function() use($company,$account,$reference,$ids) {
            $tx=$this->bankTx($company,$account,$reference);$link=$this->bankLinkStored($company,$tx);
            $this->require($link!==null);
            $payment=$link['payment'];$ph=$this->history($company,'payment_entry_id',$payment['id'],$payment,'payment');
            $matches=[];
            foreach ($ids as $id) {
                $this->require(is_int($id) && $id>0);
                $item=$this->item($company,$id);
                if ($item['reference']!==$tx['data']['itemReference'] ||
                    $item['source']['accountId']!==$payment['accountId'] ||
                    $item['source']['counterparty']!==$payment['counterparty'] ||
                    $item['source']['postingDate']>$payment['postingDate']) continue;
                $ih=$this->history($company,'open_item_id',$id,$item,'item');
                $amount=min($ih['remaining'],$ph['remaining']);
                if ($amount>0) $matches[]=['itemId'=>$id,'reference'=>$item['reference'],'remainingCents'=>$ih['remaining'],
                    'suggestedCents'=>$amount,'itemSnapshot'=>$item['snapshot'],'requiresConfirmation'=>true];
            }
            return ['companyId'=>$company,'transactionReference'=>$reference,'paymentId'=>$payment['id'],
                'paymentRemainingCents'=>$ph['remaining'],'matches'=>$matches,'syntheticOnly'=>true,'posted'=>false];
        });
    }

    /** Unbooked candidate discovery. Confirmation is review evidence, not a financial assignment. */
    private function bankReviewProposal(int $company,int $actor,array $tx,string $asOf): ?array
    {
        $d=$tx['data'];$ref=$d['itemReference'];$signed=$d['signedCents'];
        if ($this->advanceBankMarker($company,$tx['id']) || $ref===null || $d['date']>$asOf || $this->bankLinkStored($company,$tx)!==null) return null;
        $type=$signed>0?'synthetic_receivable':'synthetic_payable';
        // Never break an ambiguous reference tie by amount or query order.
        $ids=DB::table('open_items as i')->join('accounts as a','a.id','=','i.account_id')
            ->where('i.company_id',$company)->where('a.company_id',$company)->where('i.currency','EUR')
            ->where('i.status','open')->where('i.reference',$ref)->where('i.counterparty_ref',$d['partner'])
            ->where('a.type',$type)->where('a.active',true)->where('a.postable',true)
            ->where('a.requires_open_item',true)->orderBy('i.id')->limit(2)->pluck('i.id');
        if ($ids->count()!==1) return null;
        $item=$this->item($company,(int)$ids[0]);
        $h=$this->history($company,'open_item_id',$item['id'],$item,'item');
        $amount=abs($signed);
        if ($item['source']['postingDate']>$d['date'] || ($h['latestDate']!==null && $h['latestDate']>$asOf) ||
            $amount>$h['remaining']) return null;
        return ['companyId'=>$company,'actorId'=>$actor,'transactionId'=>$tx['id'],'transactionSnapshot'=>$tx['snapshot'],
            'asOf'=>$asOf,'itemId'=>$item['id'],'itemSnapshot'=>$item['snapshot'],'itemReference'=>$ref,
            'itemHistory'=>$h['snapshots'],'direction'=>$item['source']['direction'],'amountCents'=>$amount,
            'openBalanceCents'=>$h['remaining'],'projectedRemainingCents'=>$h['remaining']-$amount,
            'syntheticOnly'=>true,'reviewOnly'=>true,'reserved'=>false,'posted'=>false];
    }

    private function bankReviewStored(int $company,array $tx): ?array
    {
        $r=DB::table('qa_bank_item_reviews')->where('transaction_id',$tx['id'])->first();
        if (!$r) return null;
        $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && (int)$r->company_id===$company && ($p['companyId']??null)===$company &&
            ($p['actorId']??null)===(int)$r->actor_id && ($p['itemId']??null)===(int)$r->open_item_id &&
            ($p['transactionId']??null)===$tx['id'] && ($p['transactionSnapshot']??null)===$tx['snapshot'] &&
            $this->hash($p)===$r->snapshot);
        return $p+['snapshot'=>$r->snapshot];
    }

    public function reviewUnbookedBankItem(int $company,int $actor,int $account,string $reference,string $asOf,
        string $action,?string $expected=null): array
    {
        $this->date($asOf);
        $this->require(in_array($action,['preview','confirm'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->bankTransaction($company,$actor,$action==='confirm',function() use($company,$actor,$account,$reference,$asOf,$action,$expected) {
            $tx=$this->bankTx($company,$account,$reference);
            $old=$this->bankReviewStored($company,$tx);
            if ($old!==null) {
                if ($action==='confirm') {
                    $this->require($old['actorId']===$actor && $old['asOf']===$asOf && hash_equals($old['snapshot'],$expected));
                    return ['status'=>'review_confirmed','evidence'=>$old,'replayed'=>true,'posted'=>false];
                }
                $fresh=$this->bankReviewProposal($company,$old['actorId'],$tx,$asOf);
                $lh=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
                $matches=$lh['count']===0 && $asOf>=$old['asOf'] && $fresh!==null && $fresh['itemId']===$old['itemId'] &&
                    $fresh['itemSnapshot']===$old['itemSnapshot'] && $fresh['itemHistory']===$old['itemHistory'];
                return ['status'=>$matches?'review_confirmed':'historical_review','evidence'=>$old,'posted'=>false];
            }
            $p=$this->bankReviewProposal($company,$actor,$tx,$asOf);
            if ($action==='preview') return $p===null?['status'=>'no_proposal','posted'=>false]:
                ['status'=>'proposal_available','proposal'=>$p+['snapshot'=>$this->hash($p)],'posted'=>false];
            $this->require($p!==null && hash_equals($this->hash($p),$expected));
            DB::table('qa_bank_item_reviews')->insert(['company_id'=>$company,'transaction_id'=>$tx['id'],
                'open_item_id'=>$p['itemId'],'actor_id'=>$actor,'snapshot'=>$expected,
                'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
            $this->bankAudit($company,$actor,$reference,'item_review_confirmed',$expected);
            return ['status'=>'review_confirmed','evidence'=>$p+['snapshot'=>$expected],'replayed'=>false,'posted'=>false];
        });
    }

    /** Conservative collision guard, not a proof of absence of a real-world duplicate. */
    private function bankJournalCollision(int $company,array $tx): bool
    {
        $d=$tx['data'];$amount=abs($d['signedCents']);
        if (DB::table('journals')->where('company_id',$company)->where('document_ref',$d['reference'])->exists()) return true;
        $rows=DB::table('journal_entries as e')->join('journals as j','j.id','=','e.journal_id')
            ->where('j.company_id',$company)->where('e.account_id',$d['accountId'])
            ->where('j.posting_date',$d['date'])->limit(201)->get(['e.debit','e.credit']);
        // If the bounded search cannot prove a clear result, refuse a proposal.
        if ($rows->count()>200) return true;
        foreach ($rows as $r) {
            $debit=$this->cents($r->debit);$credit=$this->cents($r->credit);
            if ($debit===($d['signedCents']>0?$amount:0) && $credit===($d['signedCents']<0?$amount:0)) return true;
        }
        return false;
    }

    private function bankJournalPlan(int $company,int $actor,array $tx,string $asOf,int $year,int $period): ?array
    {
        $review=$this->bankReviewStored($company,$tx);
        $lh=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
        if ($review===null || $lh['count']!==0 || $asOf<$review['asOf']) return null;
        $fresh=$this->bankReviewProposal($company,$review['actorId'],$tx,$asOf);
        if ($fresh===null || $fresh['itemId']!==$review['itemId'] || $fresh['itemSnapshot']!==$review['itemSnapshot'] ||
            $fresh['itemHistory']!==$review['itemHistory'] || $this->bankJournalCollision($company,$tx)) return null;
        $item=$this->item($company,$review['itemId']);
        $bank=$this->bankAccount($company,$tx['data']['accountId']);
        $date=$tx['data']['date'];$p=LedgerPostingGuard::openPeriod($company,$year,$period);
        $this->require($date>=$p->starts_on && $date<=$p->ends_on);
        $account=DB::table('accounts')->where('company_id',$company)->where('id',$item['source']['accountId'])->first();
        $this->require($account!==null && $account->active && $account->postable && $account->requires_open_item &&
            (bool)preg_match('/^[0-9]{3,8}$/D',$account->code) && $account->name==='Synthetic account '.$account->code);
        $amount=$fresh['amountCents'];$in=$fresh['direction']==='receivable';
        $lines=[
            ['accountId'=>$bank['id'],'accountCode'=>$bank['code'],'role'=>'bank','debitCents'=>$in?$amount:0,'creditCents'=>$in?0:$amount],
            ['accountId'=>(int)$account->id,'accountCode'=>$account->code,'role'=>$fresh['direction'],
                'debitCents'=>$in?0:$amount,'creditCents'=>$in?$amount:0,'counterpartyRef'=>$item['source']['counterparty'],
                'openItemId'=>$item['id'],'openItemReference'=>$item['reference']],
        ];
        $debit=array_sum(array_column($lines,'debitCents'));$credit=array_sum(array_column($lines,'creditCents'));
        $this->require($debit===$credit && $debit===$amount && $amount>0);
        return ['companyId'=>$company,'actorId'=>$actor,'transactionId'=>$tx['id'],'transactionSnapshot'=>$tx['snapshot'],
            'reviewSnapshot'=>$review['snapshot'],'itemSnapshot'=>$item['snapshot'],'itemHistory'=>$fresh['itemHistory'],
            'documentReference'=>$tx['data']['reference'],'asOf'=>$asOf,'postingDate'=>$date,'yearId'=>$year,'periodId'=>$period,
            'periodStartsOn'=>$p->starts_on,'periodEndsOn'=>$p->ends_on,'currency'=>'EUR','lines'=>$lines,
            'totalDebitCents'=>$debit,'totalCreditCents'=>$credit,'projectedRemainingCents'=>$fresh['projectedRemainingCents'],
            'syntheticOnly'=>true,'reviewOnly'=>true,'postingAllowed'=>false,'reserved'=>false,'posted'=>false];
    }

    /** Preview/confirm evidence only; never insert a journal, reserve a balance or post. */
    public function proposeBankJournal(int $company,int $actor,int $account,string $reference,string $asOf,int $year,int $period,
        string $action,?string $expected=null): array
    {
        $this->date($asOf);
        $this->require(in_array($action,['preview','confirm'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->bankTransaction($company,$actor,$action==='confirm',function() use($company,$actor,$account,$reference,$asOf,$year,$period,$action,$expected) {
            $tx=$this->bankTx($company,$account,$reference);
            $old=DB::table('qa_bank_journal_proposals')->where('transaction_id',$tx['id'])->first();
            if ($old!==null) {
                $stored=json_decode($old->plan,true,32,JSON_THROW_ON_ERROR);
                $this->require(is_array($stored) && (int)$old->company_id===$company &&
                    ($stored['companyId']??null)===$company && ($stored['actorId']??null)===(int)$old->actor_id &&
                    ($stored['transactionId']??null)===$tx['id'] && ($stored['transactionSnapshot']??null)===$tx['snapshot'] &&
                    $this->hash($stored)===$old->snapshot);
                if ($action==='confirm') {
                    $this->require((int)$old->actor_id===$actor && $stored['asOf']===$asOf &&
                        $stored['yearId']===$year && $stored['periodId']===$period && hash_equals($old->snapshot,$expected));
                    return ['status'=>'historical_confirmation','evidence'=>$stored+['snapshot'=>$old->snapshot],
                        'replayed'=>true,'postingAllowed'=>false,'posted'=>false];
                }
                // Compare the exact historical input again; a closed period or stale source does not erase evidence.
                $current=null;
                if ($asOf>=$stored['asOf'] && $year===$stored['yearId'] && $period===$stored['periodId']) {
                    try {
                        $current=$this->bankJournalPlan($company,(int)$old->actor_id,$tx,$asOf,$year,$period);
                        if ($current!==null) $current['asOf']=$stored['asOf'];
                    } catch (\DomainException) { $current=null; }
                }
                return ['status'=>$current!==null && $this->hash($current)===$old->snapshot?'confirmed_review':'historical_confirmation',
                    'evidence'=>$stored+['snapshot'=>$old->snapshot],'postingAllowed'=>false,'posted'=>false];
            }
            $p=$this->bankJournalPlan($company,$actor,$tx,$asOf,$year,$period);
            if ($action==='preview') return $p===null?['status'=>'no_proposal','postingAllowed'=>false,'posted'=>false]:
                ['status'=>'proposal_available','proposal'=>$p+['snapshot'=>$this->hash($p)],'postingAllowed'=>false,'posted'=>false];
            $this->require($p!==null && hash_equals($this->hash($p),$expected));
            DB::table('qa_bank_journal_proposals')->insert(['company_id'=>$company,'transaction_id'=>$tx['id'],
                'actor_id'=>$actor,'snapshot'=>$expected,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),
                'created_at'=>now(),'updated_at'=>now()]);
            $this->bankAudit($company,$actor,$reference,'journal_proposal_confirmed',$expected);
            return ['status'=>'confirmed_review','evidence'=>$p+['snapshot'=>$expected],'replayed'=>false,
                'postingAllowed'=>false,'posted'=>false];
        });
    }

    public function bankStatementOverview(int $company,int $actor,string $reference,?string $asOf=null): array
    {
        if ($asOf!==null) $this->date($asOf);
        return $this->bankTransaction($company,$actor,false,function() use($company,$actor,$reference,$asOf) {
            $r=DB::table('qa_bank_statements')->where('company_id',$company)->where('reference',$reference)->first();
            $this->require($r!==null);$p=$this->bankStatementStored($company,$r);
            $totals=['inflowCents'=>0,'outflowCents'=>0,'linkedInflowCents'=>0,'linkedOutflowCents'=>0,
                'unlinkedInflowCents'=>0,'unlinkedOutflowCents'=>0];$rows=[];
            $reviewTotals=['allocatedInflowCents'=>0,'allocatedOutflowCents'=>0,
                'unassignedInflowCents'=>0,'unassignedOutflowCents'=>0];
            // The complete statement and its stored row hashes were verified above.
            $transactions=DB::table('qa_bank_transactions')->where('company_id',$company)->where('statement_id',$r->id)
                ->orderBy('id')->limit(201)->get();
            $this->require($transactions->count()===count($p['rows']));
            foreach ($transactions as $i=>$stored) {
                $d=$p['rows'][$i];
                $data=['companyId'=>$company,'accountId'=>(int)$r->account_id,'statementSnapshot'=>$r->snapshot]+$d;
                $this->require((int)$stored->account_id===(int)$r->account_id && $stored->reference===$d['reference'] &&
                    json_decode($stored->plan,true,32,JSON_THROW_ON_ERROR)===$data && $this->hash($data)===$stored->snapshot);
                $tx=['id'=>(int)$stored->id,'data'=>$data,'snapshot'=>$stored->snapshot];
                if ($this->advanceBankMarker($company,$tx['id'])) {
                    $markers=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_bank')
                        ->where('entity_id',(string)$tx['id'])->where('event_type','synthetic_advance.bank_linked')->limit(2)->get();
                    $this->require($markers->count()===1);
                    $saved=json_decode($markers->first()->metadata,true,32,JSON_THROW_ON_ERROR);
                    $advance=$this->advanceReceipt($company,$actor,$saved['target']['eventId'],$data['accountId'],$d['reference']);
                    $this->require($advance['linked'] && ($asOf===null||$d['date']<=$asOf));
                    $amount=$d['signedCents'];
                    $totals['inflowCents']+=$amount;$totals['linkedInflowCents']+=$amount;
                    $totals['advanceInflowCents']=($totals['advanceInflowCents']??0)+$amount;
                    $row=$d+['status'=>'advance_linked','paymentId'=>null,'advanceEventId'=>$advance['target']['eventId']];
                    if ($asOf!==null) {
                        $reviewTotals['advanceLinkedCents']=($reviewTotals['advanceLinkedCents']??0)+$amount;
                        $row+=['reviewState'=>'advance_linked','allocatedCents'=>0,'unassignedCents'=>0,'reviewSnapshot'=>$advance['snapshot']];
                    }
                    $rows[]=$row;
                    continue;
                }
                $link=$this->bankLinkStored($company,$tx);
                $direction=$d['signedCents']>0?'Inflow':'Outflow';$amount=abs($d['signedCents']);
                $totals[lcfirst($direction).'Cents']+=$amount;
                $totals[($link?'linked':'unlinked').$direction.'Cents']+=$amount;
                $row=$d+['status'=>$link?'linked':'unlinked','paymentId'=>$link['payment']['id']??null];
                if ($asOf!==null) {
                    $this->require($d['date']<=$asOf);
                    $lh=$this->bankLinkHistory($company,'transaction_id',$tx['id']);
                    $this->require($lh['latestDate']===null || $lh['latestDate']<=$asOf);
                    $allocated=0;$review=$this->bankReviewStored($company,$tx);
                    if ($link!==null) {
                        $payment=$link['payment'];
                        $h=$this->history($company,'payment_entry_id',$payment['id'],$payment,'payment');
                        $this->require($h['latestDate']===null || $h['latestDate']<=$asOf);
                        $allocated=$h['used'];$state=$review?'historical_review':'linked_payment';
                    } else {
                        $proposal=$this->bankReviewProposal($company,$review['actorId']??$actor,$tx,$asOf);
                        $state=$proposal?'proposal_available':'no_proposal';
                        if ($review!==null) $state=$lh['count']===0 && $asOf>=$review['asOf'] && $proposal!==null &&
                            $proposal['itemId']===$review['itemId'] && $proposal['itemSnapshot']===$review['itemSnapshot'] &&
                            $proposal['itemHistory']===$review['itemHistory']?'review_confirmed':'historical_review';
                    }
                    $reviewTotals['allocated'.$direction.'Cents']+=$allocated;
                    $reviewTotals['unassigned'.$direction.'Cents']+=$amount-$allocated;
                    $row+=['reviewState'=>$state,'allocatedCents'=>$allocated,'unassignedCents'=>$amount-$allocated,
                        'reviewSnapshot'=>$review['snapshot']??null];
                }
                $rows[]=$row;
            }
            $result=['companyId'=>$company,'reference'=>$reference,'statementSnapshot'=>$r->snapshot,'rows'=>$rows,
                'totals'=>$totals,'syntheticOnly'=>true,'posted'=>false];
            if ($asOf!==null) $result+=['asOf'=>$asOf,'currentStateOnly'=>true,'assignmentTotals'=>$reviewTotals];
            return $result;
        });
    }

    /** Current balances for explicit item IDs, aged against a specified business date. */
    public function ageing(int $company,int $actor,array $ids,string $date): array
    {
        $this->date($date);$this->require(array_is_list($ids) && count($ids)<=100 && count(array_unique($ids,SORT_REGULAR))===count($ids));
        return $this->transaction($company,$actor,function() use($company,$ids,$date) {
            $rows=[];$totals=['receivable'=>0,'payable'=>0];
            $buckets=['not_due'=>0,'1_30'=>0,'31_60'=>0,'61_90'=>0,'over_90'=>0];
            $ageing=['receivable'=>$buckets,'payable'=>$buckets];
            foreach ($ids as $id) {
                $this->require(is_int($id) && $id>0);
                $item=$this->item($company,$id);
                $this->require($date>=$item['source']['postingDate']);
                $h=$this->history($company,'open_item_id',$id,$item,'item');
                // This is current-state ageing, not reconstruction of a historical balance.
                $this->require($h['latestDate']===null || $h['latestDate']<=$date);
                $days=(int)(new \DateTimeImmutable($item['dueDate'],new \DateTimeZone('UTC')))->diff(
                    new \DateTimeImmutable($date,new \DateTimeZone('UTC')))->format('%r%a');
                $bucket=$days<=0?'not_due':($days<=30?'1_30':($days<=60?'31_60':($days<=90?'61_90':'over_90')));
                $direction=$item['source']['direction'];$totals[$direction]+=$h['remaining'];$ageing[$direction][$bucket]+=$h['remaining'];
                $rows[]=['id'=>$id,'reference'=>$item['reference'],'direction'=>$direction,'dueDate'=>$item['dueDate'],
                    'originalCents'=>$item['originalCents'],'remainingCents'=>$h['remaining'],'daysOverdue'=>max(0,$days),
                    'bucket'=>$bucket,'status'=>$h['remaining']===0?'closed':($h['used']>0?'partial':'open')];
            }
            return ['companyId'=>$company,'date'=>$date,'rows'=>$rows,'totals'=>$totals,'buckets'=>$ageing,
                'currentStateOnly'=>true,'syntheticOnly'=>true,'posted'=>false];
        });
    }

    /** Read-only join of verified CRM invoice, independent posted journal and existing allocations. */
    public function crmInvoiceSettlement(int $company,int $actor,int $invoiceId,string $asOf): array
    {
        $this->date($asOf);
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $invoiceId>0 && $invoiceId<=999999999999);
        return $this->transaction($company,$actor,function() use($company,$actor,$invoiceId,$asOf) {
            $invoice=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class)->crmIssuedProof($company,$invoiceId,$actor);
            $source=$invoice['source'];$this->require($asOf>=$invoice['issueDate'] && !$source['partial']);
            $net=$this->cents($source['totals']['net_amount']);
            $tax=$this->cents($source['totals']['tax_amount']);
            $gross=$this->cents($source['totals']['gross_amount']);
            $this->require($gross>0 && $net+$tax===$gross);
            $reference='SYN-OI-'.$invoiceId;$party='SYN-PART-'.$invoice['partnerId'];
            $docRef='SYN-CRM-INVOICE-'.$invoiceId;
            $journals=DB::table('journals')->where('company_id',$company)->where('document_ref',$docRef)->limit(2)->get();
            $items=DB::table('open_items')->where('company_id',$company)->where('reference',$reference)->limit(2)->get();
            $this->require($journals->count()<=1 && $items->count()<=1);
            $journalId=$itemId=$journalSnapshot=null;$remaining=$gross;$status='awaiting_journal';$history=[];
            if ($journals->isNotEmpty()) {
                $j=$journals->first();$journalId=(int)$j->id;
                $this->require($j->status==='posted' && $j->reversal_of_id===null &&
                    $j->posted_by!==null && (int)$j->posted_by!==$invoice['issuedBy'] && $j->posted_at!==null && $j->description==='Synthetic isolated journal' &&
                    preg_match('/^SYN-INV-[0-9]{1,12}$/D',$j->number) &&
                    $j->posting_date===$invoice['issueDate'] && $items->count()===1 &&
                    !DB::table('journals')->where('reversal_of_id',$journalId)->exists());
                $period=DB::table('accounting_periods as ap')->join('fiscal_years as fy','fy.id','=','ap.fiscal_year_id')
                    ->where('fy.company_id',$company)->where('fy.id',$j->fiscal_year_id)->where('ap.id',$j->accounting_period_id)
                    ->where('ap.starts_on','<=',$j->posting_date)->where('ap.ends_on','>=',$j->posting_date)
                    ->where('fy.starts_on','<=',$j->posting_date)->where('fy.ends_on','>=',$j->posting_date)->exists();
                $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
                    ->where('entity_id',(string)$journalId)->where('event_type','journal.posted')->limit(2)->get();
                $this->require($period && $audit->count()===1 && (int)$audit->first()->actor_user_id===(int)$j->posted_by &&
                    json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$j->number,'period_id'=>(int)$j->accounting_period_id]);
                $lines=LedgerPostingGuard::journalEntries($company,$journalId);
                $this->require(count($lines)===($tax>0?3:2));
                $expected=['synthetic_receivable'=>[$gross,0],'synthetic_revenue'=>[0,$net]];
                if ($tax>0) $expected['synthetic_vat_output']=[0,$tax];
                $receivable=null;
                foreach ($lines as $l) {
                    $a=DB::table('accounts')->where('company_id',$company)->where('id',$l->account_id)->first();
                    $type=$a->type??null;
                    $this->require(isset($expected[$type]) && preg_match('/^[0-9]{3,8}$/D',$a->code) &&
                        $a->name==='Synthetic account '.$a->code && $l->cost_center_id===null && $l->tax_code_id===null &&
                        ($l->partner_id??null)===null && [$this->cents($l->debit),$this->cents($l->credit)]===$expected[$type]);
                    if ($type==='synthetic_receivable') {
                        $this->require($l->counterparty_ref===$party && $l->open_item_ref===$reference);
                        $receivable=(int)$l->id;
                    } else $this->require($l->counterparty_ref===null && $l->open_item_ref===null);
                    unset($expected[$type]);
                }
                $this->require($expected===[] && $receivable!==null &&
                    DB::table('journal_entries as e')->join('journals as j','j.id','=','e.journal_id')
                        ->where('j.company_id',$company)->where('e.open_item_ref',$reference)->count()===1);
                $itemId=(int)$items->first()->id;$item=$this->item($company,$itemId);
                $this->require($item['source']['id']===$receivable && $item['source']['journalId']===$journalId &&
                    $item['originalCents']===$gross && $item['dueDate']===$invoice['dueDate']);
                $h=$this->history($company,'open_item_id',$itemId,$item,'item');
                $this->require($h['latestDate']===null || $h['latestDate']<=$asOf);
                $remaining=$h['remaining'];$history=$h['snapshots'];
                $journalSnapshot=$this->hash(['journal'=>(array)$j,'lines'=>$lines,'item'=>$item,'postedAuditId'=>(int)$audit->first()->id]);
                $status=$remaining===0?'settled':($remaining===$gross?'open':'partial');
            } else $this->require($items->isEmpty());
            $body=['companyId'=>$company,'invoiceId'=>$invoiceId,'invoiceNumber'=>$invoice['invoiceNumber'],
                'dealId'=>$source['crmSource']['dealId'],'quoteId'=>$source['quoteId'],'salesOrderId'=>$source['salesOrderId'],
                'deliveryId'=>$source['deliveryNoteId'],'asOf'=>$asOf,'status'=>$status,'journalId'=>$journalId,'openItemId'=>$itemId,
                'grossCents'=>$gross,'allocatedCents'=>$gross-$remaining,'remainingCents'=>$remaining,'allocationSnapshots'=>$history,
                'journalSnapshot'=>$journalSnapshot,
                'issuedFingerprint'=>$invoice['issuedFingerprint'],'linkedFingerprint'=>$invoice['linkedFingerprint'],
                'syntheticOnly'=>true,'currentStateOnly'=>true,'bankConfirmed'=>false,'postingAllowed'=>false,'paymentAllowed'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    /**
     * Isolated purchase payable workflow. Explicit preparation and registration; never posts
     * a journal or initiates payment. Reuse existing allocation ledger for settlement.
     */
    public function purchasePayable(int $company,int $actor,int $orderId,int $invoiceId,string $asOf,
        string $action='preview',?string $expected=null): array
    {
        $this->date($asOf);
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $invoiceId>0 && $invoiceId<=9999999999 &&
            in_array($action,['preview','prepare','register'],true) &&
            ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,function() use($company,$actor,$orderId,$invoiceId,$asOf,$action,$expected) {
            $match=app(\App\Application\Procurement\SyntheticPurchaseInvoiceMatch::class)->match($company,$actor,$orderId,$invoiceId);
            $this->require($match['status']==='matched' && is_int($match['matchId']) && $match['grossCents']>0);
            $invoice=DB::table('incoming_invoices')->where('company_id',$company)->where('id',$invoiceId)->first();
            $date=$this->date($invoice->issue_date);$due=$this->date($invoice->due_date);
            $this->require($asOf>=$date);
            $suffix='96'.str_pad((string)$invoiceId,10,'0',STR_PAD_LEFT);
            $reference='SYN-OI-'.$suffix;$number='SYN-INV-'.$suffix;$docRef='SYN-PUR-MATCH-'.$match['matchId'];
            $party='SYN-PART-'.$match['partnerId'];
            $gross=$match['grossCents'];$net=$match['netCents'];$tax=$match['taxCents'];
            $this->require($net>0 && $net+$tax===$gross);
            $periods=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
                ->where('y.company_id',$company)->where('p.starts_on','<=',$date)->where('p.ends_on','>=',$date)
                ->where('y.starts_on','<=',$date)->where('y.ends_on','>=',$date)->limit(2)
                ->get(['p.id','p.fiscal_year_id']);
            $this->require($periods->count()===1);
            $period=$periods->first();
            $types=[['synthetic_inventory',$net,0],['synthetic_payable',0,$gross]];
            if ($tax>0) array_splice($types,1,0,[['synthetic_vat_input',$tax,0]]);
            $expectedLines=[];
            foreach ($types as [$type,$debit,$credit]) {
                $accounts=DB::table('accounts')->where('company_id',$company)->where('type',$type)
                    ->where('active',true)->where('postable',true)->where('requires_open_item',$type==='synthetic_payable')
                    ->limit(2)->get();
                $this->require($accounts->count()===1);
                $a=$accounts->first();
                $this->require(preg_match('/^[0-9]{3,8}$/D',$a->code)===1 && $a->name==='Synthetic account '.$a->code);
                $expectedLines[]=['accountId'=>(int)$a->id,'debitCents'=>$debit,'creditCents'=>$credit,
                    'counterparty'=>$type==='synthetic_payable'?$party:null,'openItemRef'=>$type==='synthetic_payable'?$reference:null];
            }
            $plan=['companyId'=>$company,'orderId'=>$orderId,'invoiceId'=>$invoiceId,'matchId'=>$match['matchId'],
                'matchSnapshot'=>$match['snapshot'],'partnerId'=>$match['partnerId'],'date'=>$date,'dueDate'=>$due,
                'yearId'=>(int)$period->fiscal_year_id,'periodId'=>(int)$period->id,'number'=>$number,'documentRef'=>$docRef,
                'reference'=>$reference,'lines'=>$expectedLines,'grossCents'=>$gross];
            $planHash=$this->hash($plan);
            $journals=DB::table('journals')->where('company_id',$company)
                ->where(fn($q)=>$q->where('document_ref',$docRef)->orWhere('number',$number))->limit(2)->get();
            $items=DB::table('open_items')->where('company_id',$company)->where('reference',$reference)->limit(2)->get();
            $this->require($journals->count()<=1 && $items->count()<=1);
            $journalId=$itemId=$journalHash=null;$remaining=$gross;$status='awaiting_journal';$history=[];$entryId=null;
            if ($journals->isNotEmpty()) {
                $j=$journals->first();$journalId=(int)$j->id;
                $this->require($j->number===$number && $j->document_ref===$docRef && $j->posting_date===$date &&
                    $j->description==='Synthetic isolated journal' && (int)$j->fiscal_year_id===$plan['yearId'] &&
                    (int)$j->accounting_period_id===$plan['periodId'] && $j->reversal_of_id===null &&
                    !DB::table('journals')->where('reversal_of_id',$journalId)->exists());
                $created=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_purchase_payable')
                    ->where('entity_id',(string)$journalId)->where('event_type','synthetic_purchase.journal_prepared')->limit(2)->get();
                $this->require($created->count()===1 && (int)$created->first()->actor_user_id===(int)$j->created_by &&
                    json_decode($created->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['planSnapshot'=>$planHash]);
                $lines=LedgerPostingGuard::journalEntries($company,$journalId);
                $this->require(count($lines)===count($expectedLines));
                foreach ($lines as $i=>$l) {
                    $e=$expectedLines[$i];
                    $this->require((int)$l->line_no===$i+1 && (int)$l->account_id===$e['accountId'] &&
                        $this->cents($l->debit)===$e['debitCents'] && $this->cents($l->credit)===$e['creditCents'] &&
                        $l->counterparty_ref===$e['counterparty'] && $l->open_item_ref===$e['openItemRef'] &&
                        $l->tax_code_id===null && $l->cost_center_id===null && $l->description===null);
                    if ($e['openItemRef']!==null) $entryId=(int)$l->id;
                }
                $this->require($entryId!==null && DB::table('journal_entries as e')->join('journals as j','j.id','=','e.journal_id')
                    ->where('j.company_id',$company)->where('e.open_item_ref',$reference)->count()===1);
                $journalHash=$this->hash([(array)$j,$lines,(int)$created->first()->id]);
                if ($j->status==='draft') {
                    $this->require($j->posted_by===null && $j->posted_at===null && $items->isEmpty());
                    $status='draft_prepared';
                } else {
                    $this->require($j->status==='posted' && $j->posted_by!==null && $j->posted_at!==null &&
                        (int)$j->posted_by!==(int)$j->created_by);
                    $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
                        ->where('entity_id',(string)$journalId)->where('event_type','journal.posted')->limit(2)->get();
                    $this->require($audit->count()===1 && (int)$audit->first()->actor_user_id===(int)$j->posted_by &&
                        json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$number,'period_id'=>$plan['periodId']]);
                    $journalHash=$this->hash([$journalHash,(int)$audit->first()->id]);
                    $status='awaiting_open_item';
                    if ($items->isNotEmpty()) {
                        $itemId=(int)$items->first()->id;$item=$this->item($company,$itemId);
                        $this->require($item['source']['id']===$entryId && $item['source']['direction']==='payable' &&
                            $item['originalCents']===$gross && $item['dueDate']===$due);
                        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_purchase_payable')
                            ->where('entity_id',(string)$itemId)->where('event_type','synthetic_purchase.item_registered')->limit(2)->get();
                        $this->require($events->count()===1 && json_decode($events->first()->metadata,true,16,JSON_THROW_ON_ERROR)===
                            ['planSnapshot'=>$planHash,'journalSnapshot'=>$journalHash,'itemSnapshot'=>$item['snapshot']]);
                        $h=$this->history($company,'open_item_id',$itemId,$item,'item');
                        $this->require($h['latestDate']===null || $h['latestDate']<=$asOf);
                        $remaining=$h['remaining'];$history=$h['snapshots'];
                        $status=$remaining===0?'settled':($remaining===$gross?'open':'partial');
                    }
                }
            } else $this->require($items->isEmpty());
            $body=['plan'=>$plan,'planSnapshot'=>$planHash,'asOf'=>$asOf,'status'=>$status,'journalId'=>$journalId,
                'openItemId'=>$itemId,'journalSnapshot'=>$journalHash,'grossCents'=>$gross,'allocatedCents'=>$gross-$remaining,
                'remainingCents'=>$remaining,'allocationSnapshots'=>$history,'syntheticOnly'=>true,'currentStateOnly'=>true,
                'bankConfirmed'=>false,'postingAllowed'=>false,'paymentAllowed'=>false];
            $snapshot=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$snapshot];
            $this->require(hash_equals($snapshot,$expected));
            if ($action==='prepare') {
                $this->require($status==='awaiting_journal');
                LedgerPostingGuard::openPeriod($company,$plan['yearId'],$plan['periodId']);
                $jid=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$plan['yearId'],
                    'accounting_period_id'=>$plan['periodId'],'number'=>$number,'document_ref'=>$docRef,'posting_date'=>$date,
                    'description'=>'Synthetic isolated journal','status'=>'draft','created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                $money=static fn(int $n): string=>intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
                foreach ($expectedLines as $i=>$l) DB::table('journal_entries')->insert(['journal_id'=>$jid,'line_no'=>$i+1,
                    'account_id'=>$l['accountId'],'debit'=>$money($l['debitCents']),'credit'=>$money($l['creditCents']),
                    'counterparty_ref'=>$l['counterparty'],'open_item_ref'=>$l['openItemRef'],'created_at'=>now(),'updated_at'=>now()]);
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_purchase_payable',
                    'entity_id'=>(string)$jid,'event_type'=>'synthetic_purchase.journal_prepared','metadata'=>json_encode(['planSnapshot'=>$planHash]),
                    'created_at'=>now()]);
            } else {
                $this->require($status==='awaiting_open_item');
                $e=$this->entry($company,$entryId,'source');
                $this->require($e['direction']==='payable' && $e['amountCents']===$gross);
                $money=intdiv($gross,100).'.'.str_pad((string)($gross%100),2,'0',STR_PAD_LEFT);
                $iid=DB::table('open_items')->insertGetId(['company_id'=>$company,'account_id'=>$e['accountId'],
                    'source_journal_entry_id'=>$entryId,'counterparty_ref'=>$party,'reference'=>$reference,'due_date'=>$due,
                    'original_amount'=>$money,'open_amount'=>$money,'currency'=>'EUR','status'=>'open','created_at'=>now(),'updated_at'=>now()]);
                $item=$this->item($company,$iid);
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_purchase_payable',
                    'entity_id'=>(string)$iid,'event_type'=>'synthetic_purchase.item_registered',
                    'metadata'=>json_encode(['planSnapshot'=>$planHash,'journalSnapshot'=>$journalHash,'itemSnapshot'=>$item['snapshot']]),'created_at'=>now()]);
            }
            return $this->purchasePayable($company,$actor,$orderId,$invoiceId,$asOf);
        });
    }

    /** Called inside PostJournal before any status or posting-audit write. */
    public function assertPurchasePostingAllowed(object $journal,int $actor): void
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_open_item_settlement_enabled',false) &&
            $journal->status==='draft' && $actor!==(int)$journal->created_by &&
            preg_match('/^SYN-PUR-MATCH-([1-9][0-9]{0,11})$/D',(string)$journal->document_ref,$m)===1);
        $company=(int)$journal->company_id;
        $match=DB::table('purchase_invoice_matches as m')
            ->join('purchase_orders as p','p.id','=','m.purchase_order_id')
            ->join('incoming_invoices as i','i.id','=','m.incoming_invoice_id')
            ->where('m.id',(int)$m[1])->where('p.company_id',$company)->where('i.company_id',$company)
            ->where('m.status','synthetic_matched')->first(['m.purchase_order_id','m.incoming_invoice_id']);
        $this->require($match!==null);
        $proof=$this->purchasePayable($company,$actor,(int)$match->purchase_order_id,(int)$match->incoming_invoice_id,
            $journal->posting_date);
        $this->require($proof['status']==='draft_prepared' && $proof['journalId']===(int)$journal->id);
    }

    /** Shared original receivable verification for corrections and advance clearing. */
    private function invoiceReceivableEvidence(int $company,int $actor,array $item,int $invoiceId,int $partnerId,bool $write=false): array
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $item['source']['direction']==='receivable');
        $this->require($invoiceId>0 && $invoiceId<=999999999999);
        $invoice=DB::table('issued_invoices')->where('company_id',$company)->where('id',$invoiceId)->first();
        $this->require($invoice!==null && $item['reference']==='SYN-OI-'.$invoiceId &&
            $item['source']['counterparty']==='SYN-PART-'.$partnerId &&
            $item['dueDate']===$invoice->due_date && $item['source']['postingDate']===$invoice->issue_date &&
            (int)$invoice->partner_id===$partnerId);
        $original=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class)
            ->archiveSourceProof($company,$actor,$invoiceId,$write);
        $net=$this->cents($invoice->net_amount);$tax=$this->cents($invoice->tax_amount);$gross=$this->cents($invoice->gross_amount);
        $this->require($net+$tax===$gross && $item['originalCents']===$gross);
        $refs=['SYN-ADJ-SOURCE-'.$invoiceId,'SYN-CRM-INVOICE-'.$invoiceId];
        $journals=DB::table('journals')->where('company_id',$company)->whereIn('document_ref',$refs)->limit(2)->get();
        $this->require($journals->count()===1);
        $j=$journals->first();
        $this->require((int)$j->id===$item['source']['journalId'] && $j->status==='posted' &&
            (int)$j->posted_by!==(int)$invoice->issued_by && $j->posting_date===$invoice->issue_date);
        $period=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
            ->where('y.company_id',$company)->where('y.id',$j->fiscal_year_id)->where('p.id',$j->accounting_period_id)
            ->where('p.starts_on','<=',$j->posting_date)->where('p.ends_on','>=',$j->posting_date)
            ->where('y.starts_on','<=',$j->posting_date)->where('y.ends_on','>=',$j->posting_date)->exists();
        $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
            ->where('entity_id',(string)$j->id)->where('event_type','journal.posted')->limit(2)->get();
        $this->require($period && $audit->count()===1 && (int)$audit->first()->actor_user_id===(int)$j->posted_by &&
            json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$j->number,'period_id'=>(int)$j->accounting_period_id]);
        $expected=['synthetic_receivable'=>[$gross,0],'synthetic_revenue'=>[0,$net]];
        if ($tax>0) $expected['synthetic_vat_output']=[0,$tax];
        $lines=LedgerPostingGuard::journalEntries($company,(int)$j->id);
        $this->require(count($lines)===count($expected));
        foreach ($lines as $l) {
            $a=DB::table('accounts')->where('company_id',$company)->where('id',$l->account_id)->first();
            $type=$a->type??null;
            $this->require(isset($expected[$type]) && preg_match('/^[0-9]{3,8}$/D',$a->code)===1 &&
                $a->name==='Synthetic account '.$a->code && $l->tax_code_id===null && $l->cost_center_id===null &&
                $l->description===null && [$this->cents($l->debit),$this->cents($l->credit)]===$expected[$type]);
            if ($type==='synthetic_receivable') $this->require((int)$l->id===$item['source']['id'] &&
                $l->counterparty_ref===$item['source']['counterparty'] && $l->open_item_ref===$item['reference']);
            else $this->require($l->counterparty_ref===null && $l->open_item_ref===null);
            unset($expected[$type]);
        }
        $this->require($expected===[] && DB::table('open_items')->where('company_id',$company)->where('reference',$item['reference'])->count()===1 &&
            DB::table('journal_entries as e')->join('journals as j','j.id','=','e.journal_id')
                ->where('j.company_id',$company)->where('e.open_item_ref',$item['reference'])->count()===1);
        return ['invoice'=>$invoice,'source'=>$original,'journalFingerprint'=>$this->hash([(array)$j,$lines,(int)$audit->first()->id])];
    }

    /** Bind a posted managed correction to the exact original synthetic invoice and its open receivable. */
    private function correctionTarget(int $company,int $actor,array $item,int $eventId,bool $write): array
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $item['source']['direction']==='receivable');
        $proof=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class)
            ->adjustmentDocumentProof($company,$actor,$eventId,$write);
        $this->require(in_array($proof['adjustmentKind'],['credit','return'],true) && $proof['sourceKind']==='issued_invoice' &&
            $proof['grossCents']<0 && $proof['netCents']+$proof['taxCents']===$proof['grossCents']);
        $invoiceId=$proof['sourceId'];
        $original=$this->invoiceReceivableEvidence($company,$actor,$item,$invoiceId,$proof['partnerId']);
        $this->require($proof['date']>=$original['invoice']->issue_date);
        $credits=DB::table('journal_entries')->where('journal_id',$proof['journalId'])
            ->where('account_id',$item['source']['accountId'])->where('counterparty_ref',$item['source']['counterparty'])->limit(2)->get();
        $amount=-$proof['grossCents'];
        $this->require($credits->count()===1 && $this->cents($credits->first()->debit)===0 &&
            $this->cents($credits->first()->credit)===$amount && $credits->first()->open_item_ref===null);
        return ['companyId'=>$company,'itemId'=>$item['id'],'itemSnapshot'=>$item['snapshot'],'invoiceId'=>$invoiceId,
            'invoiceSourceFingerprint'=>$original['source']['sourceFingerprint'],'originalJournalFingerprint'=>$original['journalFingerprint'],
            'eventId'=>$eventId,'adjustmentKind'=>$proof['adjustmentKind'],'adjustmentFingerprint'=>$proof['sourceFingerprint'],
            'adjustmentJournalId'=>$proof['journalId'],'adjustmentEntryId'=>(int)$credits->first()->id,
            'amountCents'=>$amount,'effectiveDate'=>$this->date($proof['date']),'syntheticOnly'=>true,
            'bankConfirmed'=>false,'paymentAllowed'=>false,'postingAllowed'=>false];
    }

    /** Corrections share the same capacity with payments, but are never classified as bank payments. */
    private function correctionHistory(int $company,array $item): array
    {
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_adjustment_receivable')
            ->where('entity_id',(string)$item['id'])->where('event_type','synthetic_adjustment.receivable_applied')
            ->orderBy('id')->limit(101)->get();
        $this->require($rows->count()<=100);
        $used=0;$snapshots=[];$latestDate=null;$seen=[];$details=[];$active=0;$count=0;
        foreach ($rows as $row) {
            $m=json_decode($row->metadata,true,32,JSON_THROW_ON_ERROR);
            $eventId=$m['target']['eventId']??null;
            $this->require(is_int($eventId) && !isset($seen[$eventId]));
            // Revalidate the recorded applying actor's permission as well as immutable source evidence.
            $target=$this->correctionTarget($company,(int)$row->actor_user_id,$item,$eventId,true);
            $this->require(($m['target']??null)===$target && is_array($m['priorSnapshots']??null) &&
                is_int($m['remainingBeforeCents']??null) && is_int($m['remainingAfterCents']??null) &&
                $m['remainingBeforeCents']<=$item['originalCents'] && $m['remainingAfterCents']>=0 &&
                $m['remainingBeforeCents']-$target['amountCents']===$m['remainingAfterCents']);
            $snapshot=$m['snapshot']??null;unset($m['snapshot']);
            $this->require(is_string($snapshot) && hash_equals($this->hash($m),$snapshot));
            $seen[$eventId]=true;$snapshots[]=$snapshot;$count++;
            $reversal=$this->correctionCompensationEvidence($company,$target,$snapshot);
            if ($reversal===null) {$used+=$target['amountCents'];$active++;}
            else {$snapshots[]=$reversal['snapshot'];$count++;}
            $date=$reversal['date']??$target['effectiveDate'];
            $details[]=['eventId'=>$eventId,'journalId'=>$target['adjustmentJournalId'],'effectiveDate'=>$target['effectiveDate'],
                'amountCents'=>$target['amountCents'],'snapshot'=>$snapshot,'reversal'=>$reversal];
            if ($latestDate===null || $date>$latestDate) $latestDate=$date;
        }
        return ['used'=>$used,'count'=>$count,'active'=>$active,'snapshots'=>$snapshots,'latestDate'=>$latestDate,'events'=>$seen,'details'=>$details];
    }

    /** Apply one whole managed correction, without any second journal or bank allocation. */
    public function applyReceivableCorrection(int $company,int $actor,int $itemId,int $eventId,string $action='preview',?string $expected=null): array
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $itemId>0 && $eventId>0 &&
            in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$eventId,$action,$expected) {
            $item=$this->item($company,$itemId);$target=$this->correctionTarget($company,$actor,$item,$eventId,$action==='apply');
            $corrections=$this->correctionHistory($company,$item);
            $history=$this->history($company,'open_item_id',$itemId,$item,'item');
            $this->require(!isset($corrections['events'][$eventId]) && $history['count']<100 &&
                $target['amountCents']<=$history['remaining'] && $target['effectiveDate']>=($history['latestDate']??$target['effectiveDate']));
            $body=['target'=>$target,'priorSnapshots'=>$history['snapshots'],'remainingBeforeCents'=>$history['remaining'],
                'remainingAfterCents'=>$history['remaining']-$target['amountCents']];
            $snapshot=$this->hash($body);
            if ($action==='apply') {
                $this->require(hash_equals($snapshot,$expected));
                $j=DB::table('journals')->where('company_id',$company)->where('id',$target['adjustmentJournalId'])->first();
                LedgerPostingGuard::openPeriod($company,(int)$j->fiscal_year_id,(int)$j->accounting_period_id);
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_adjustment_receivable',
                    'entity_id'=>(string)$itemId,'event_type'=>'synthetic_adjustment.receivable_applied',
                    'metadata'=>json_encode($body+['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),'created_at'=>now()]);
            }
            return $body+['snapshot'=>$snapshot,'applied'=>$action==='apply'];
        });
    }

    private function advanceBankMarker(int $company,int $transactionId): bool
    {
        return DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_bank')
            ->where('entity_id',(string)$transactionId)->where('event_type','synthetic_advance.bank_linked')->exists();
    }

    private function advanceReceiptTarget(int $company,int $actor,int $eventId,array $tx,int $priorGross,bool $write): array
    {
        $service=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class);
        $proof=$service->adjustmentDocumentProof($company,$actor,$eventId,$write);
        $d=$tx['data'];
        $this->require($proof['adjustmentKind']==='advance' && $proof['sourceKind']==='proforma_invoice' &&
            $d['signedCents']>0 && $d['signedCents']===$proof['grossCents'] && $d['itemReference']===null &&
            $d['date']===$proof['date'] && $d['partner']==='SYN-PART-'.$proof['partnerId'] &&
            $d['currency']==='EUR' && $this->bankLinkHistory($company,'transaction_id',$tx['id'])['count']===0 &&
            $this->bankReviewStored($company,$tx)===null);
        $this->bankAccount($company,$d['accountId']);
        $lines=LedgerPostingGuard::journalEntries($company,$proof['journalId']);
        $this->require(count($lines)===2);
        $bank=$lines[0];
        $this->require((int)$bank->account_id===$d['accountId'] && $this->cents($bank->debit)===$d['signedCents'] &&
            $this->cents($bank->credit)===0 && $bank->counterparty_ref===null);
        return ['companyId'=>$company,'eventId'=>$eventId,'proformaId'=>$proof['sourceId'],'partnerId'=>$proof['partnerId'],
            'transactionId'=>$tx['id'],'transactionReference'=>$d['reference'],'transactionSnapshot'=>$tx['snapshot'],
            'bankAccountId'=>$d['accountId'],'date'=>$d['date'],'journalId'=>$proof['journalId'],
            'adjustmentFingerprint'=>$proof['sourceFingerprint'],'taxProjection'=>$service->advanceTaxProjection($company,$actor,$eventId,$priorGross),
            'syntheticOnly'=>true,'bankConfirmed'=>false,'taxFiled'=>false,'paymentAllowed'=>false,'invoiceCreated'=>false];
    }

    /** Explicitly link a posted managed advance to one imported synthetic inflow. */
    public function advanceReceipt(int $company,int $actor,int $eventId,int $account,string $reference,
        string $action='preview',?string $expected=null): array
    {
        $this->require($eventId>0 && $account>0 && preg_match('/^SYN-BTX-[0-9]{1,12}$/D',$reference)===1 &&
            in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->bankTransaction($company,$actor,$action==='apply',function() use($company,$actor,$eventId,$account,$reference,$action,$expected) {
            $tx=$this->bankTx($company,$account,$reference);
            $proof=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class)
                ->adjustmentDocumentProof($company,$actor,$eventId,$action==='apply');
            $this->require($proof['adjustmentKind']==='advance');
            $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_bank')
                ->where('event_type','synthetic_advance.bank_linked')->orderBy('id')->limit(101)->get();
            $this->require($rows->count()<=100);
            $used=0;$latest=null;$seenEvents=[];$seenTx=[];$seenJournals=[];$stored=null;
            foreach ($rows as $row) {
                $m=json_decode($row->metadata,true,32,JSON_THROW_ON_ERROR);
                $t=$m['target']??null;$id=$t['eventId']??null;$tid=$t['transactionId']??null;$jid=$t['journalId']??null;
                $this->require(is_int($id) && $id>0 && is_int($tid) && $tid>0 && is_int($jid) && $jid>0 &&
                    $row->entity_id===(string)$tid && !isset($seenEvents[$id]) && !isset($seenTx[$tid]) && !isset($seenJournals[$jid]) &&
                    ($t['companyId']??null)===$company && is_int($t['proformaId']??null) &&
                    is_string($m['snapshot']??null) && hash_equals($this->hash(['target'=>$t]),$m['snapshot']));
                $seenEvents[$id]=true;$seenTx[$tid]=true;$seenJournals[$jid]=true;
                if ($id===$eventId || $tid===$tx['id'] || $jid===$proof['journalId'])
                    $this->require($id===$eventId && $tid===$tx['id'] && $jid===$proof['journalId'] &&
                        $t['proformaId']===$proof['sourceId']);
                if ($t['proformaId']!==$proof['sourceId']) continue;
                $savedTx=$this->bankTx($company,$t['bankAccountId'],$t['transactionReference']);
                $fresh=$this->advanceReceiptTarget($company,$actor,$id,$savedTx,$used,false);
                $this->require($fresh===$t && ($latest===null||$t['date']>=$latest));
                $used=$t['taxProjection']['cumulativeGrossCents'];$latest=$t['date'];
                if ($id===$eventId) $stored=$m;
            }
            if ($stored!==null) {
                $this->require($action==='preview'||hash_equals($stored['snapshot'],$expected));
                return $stored+['linked'=>true,'replayed'=>true];
            }
            // A private test-file read may only revalidate an already linked advance.
            $this->require(DB::connection()->getDatabaseName()===':memory:' &&
                $rows->count()<100 && !isset($seenEvents[$eventId]) && !isset($seenTx[$tx['id']]) &&
                !isset($seenJournals[$proof['journalId']]) && ($latest===null||$tx['data']['date']>=$latest));
            $target=$this->advanceReceiptTarget($company,$actor,$eventId,$tx,$used,$action==='apply');
            $body=['target'=>$target];$snapshot=$this->hash($body);
            if ($action==='apply') {
                $this->require(hash_equals($snapshot,$expected));
                $j=DB::table('journals')->where('company_id',$company)->where('id',$target['journalId'])->first();
                LedgerPostingGuard::openPeriod($company,(int)$j->fiscal_year_id,(int)$j->accounting_period_id);
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_advance_bank',
                    'entity_id'=>(string)$tx['id'],'event_type'=>'synthetic_advance.bank_linked',
                    'metadata'=>json_encode($body+['snapshot'=>$snapshot],JSON_THROW_ON_ERROR),'created_at'=>now()]);
            }
            return $body+['snapshot'=>$snapshot,'linked'=>$action==='apply','replayed'=>false];
        },$action==='preview');
    }

    /** One linked synthetic advance, the complete invoice of the same accepted quote and its exact receivable. */
    private function advanceClearingTarget(int $company,int $actor,array $item,int $eventId,bool $write): array
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $eventId>0 && $eventId<=999999999999 &&
            $item['source']['direction']==='receivable' && preg_match('/^SYN-OI-([1-9][0-9]{0,11})$/D',$item['reference'],$m)===1);
        $invoiceId=(int)$m[1];
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_bank')
            ->where('event_type','synthetic_advance.bank_linked')->limit(101)->get();
        $this->require($events->count()<=100);
        $matches=$events->filter(fn($r)=>(json_decode($r->metadata,true,32,JSON_THROW_ON_ERROR)['target']['eventId']??null)===$eventId);
        $this->require($matches->count()===1);
        $saved=json_decode($matches->first()->metadata,true,32,JSON_THROW_ON_ERROR);
        $a=$saved['target'];
        $receipt=$this->advanceReceipt($company,$actor,$eventId,$a['bankAccountId'],$a['transactionReference']);
        $this->require($receipt['linked']===true && $receipt['target']===$a && $receipt['snapshot']===$saved['snapshot']);
        $original=$this->invoiceReceivableEvidence($company,$actor,$item,$invoiceId,$a['partnerId'],$write);
        $invoice=$original['invoice'];
        $this->require($a['date']<=$invoice->issue_date);
        $link=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','issued_invoice')
            ->where('entity_id',(string)$invoiceId)->where('event_type','synthetic_issued_invoice.source_linked')->limit(2)->get();
        $this->require($link->count()===1);
        $meta=json_decode($link->first()->metadata,true,16,JSON_THROW_ON_ERROR);
        $delivery=app(\App\Application\Documents\SyntheticCommercialDocumentChain::class)
            ->invoiceSourceProof($company,$actor,$meta['deliveryNoteId'],'invoices.read');
        $proforma=app(\App\Application\Documents\SyntheticCommercialDocumentChain::class)
            ->archiveSourceProof($company,$actor,'proforma_invoice',$a['proformaId'],false);
        $pf=DB::table('quotes')->where('company_id',$company)->where('id',$a['proformaId'])->first();
        $this->require(!$delivery['partial'] && $pf!==null && $pf->number==='SYN-PF-'.$delivery['quoteId'] &&
            (int)$pf->partner_id===$a['partnerId'] && $delivery['items']===$proforma['items'] &&
            $delivery['items']===$original['source']['items'] && $a['taxProjection']['sourceGrossCents']===$item['originalCents'] &&
            $a['taxProjection']['sourceNetCents']===$this->cents($invoice->net_amount) &&
            $a['taxProjection']['sourceTaxCents']===$this->cents($invoice->tax_amount));
        $amount=$a['taxProjection']['grossCents'];
        $this->require($amount>0 && $amount<=$item['originalCents']);
        $lines=LedgerPostingGuard::journalEntries($company,$a['journalId']);
        $this->require(count($lines)===2);
        $liability=$lines[1];
        $account=DB::table('accounts')->where('company_id',$company)->where('id',$liability->account_id)
            ->where('type','synthetic_customer_advance')->where('active',true)->where('postable',true)
            ->where('requires_open_item',false)->first();
        $this->require($account!==null && $account->name==='Synthetic account '.$account->code &&
            $liability->counterparty_ref===$item['source']['counterparty'] && $liability->open_item_ref===null &&
            $this->cents($liability->debit)===0 && $this->cents($liability->credit)===$amount);
        $date=$this->date($invoice->issue_date);
        $periods=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
            ->where('y.company_id',$company)->where('p.starts_on','<=',$date)->where('p.ends_on','>=',$date)
            ->where('y.starts_on','<=',$date)->where('y.ends_on','>=',$date)->limit(2)->get(['p.id','p.fiscal_year_id']);
        $this->require($periods->count()===1);$period=$periods->first();
        $policy=\App\Domain\Documents\DocumentApprovalPolicy::forCompany($company);
        // This bounded clearing uses independent posting, not an additional approval lifecycle.
        $this->require(!\App\Domain\Documents\DocumentApprovalPolicy::requiresApproval('other_document',$policy['defaultMode'],$policy['overrides']));
        return ['companyId'=>$company,'eventId'=>$eventId,'invoiceId'=>$invoiceId,'proformaId'=>$a['proformaId'],
            'quoteId'=>$delivery['quoteId'],'itemId'=>$item['id'],'itemSnapshot'=>$item['snapshot'],
            'invoiceFingerprint'=>$original['source']['sourceFingerprint'],'invoiceJournalFingerprint'=>$original['journalFingerprint'],
            'proformaFingerprint'=>$proforma['sourceFingerprint'],'receiptSnapshot'=>$receipt['snapshot'],
            'advanceJournalId'=>$a['journalId'],'amountCents'=>$amount,'originalGrossCents'=>$item['originalCents'],'effectiveDate'=>$date,
            'yearId'=>(int)$period->fiscal_year_id,'periodId'=>(int)$period->id,'policy'=>$policy,
            'lines'=>[
                ['accountId'=>(int)$account->id,'debitCents'=>$amount,'creditCents'=>0,'counterparty'=>$item['source']['counterparty']],
                ['accountId'=>$item['source']['accountId'],'debitCents'=>0,'creditCents'=>$amount,'counterparty'=>$item['source']['counterparty']],
            ],
            'syntheticOnly'=>true,'bankConfirmed'=>false,'taxFiled'=>false,'paymentAllowed'=>false];
    }

    private function clearingPlan(array $target,array $history): array
    {
        $this->require($history['count']<100 && $target['amountCents']<=$history['remaining'] &&
            $target['effectiveDate']>=($history['latestDate']??$target['effectiveDate']));
        $body=['target'=>$target,'priorSnapshots'=>$history['snapshots'],'remainingBeforeCents'=>$history['remaining'],
            'remainingAfterCents'=>$history['remaining']-$target['amountCents']];
        return $body+['snapshot'=>$this->hash($body)];
    }

    private function clearingPrepared(int $company,object $journal,array $target,bool $reversed=false): array
    {
        $this->require((int)$journal->company_id===$company && $journal->number==='SYN-ADV-CLR-'.$target['eventId'] &&
            $journal->document_ref===$journal->number && $journal->description==='Synthetic isolated journal' &&
            $journal->posting_date===$target['effectiveDate'] && (int)$journal->fiscal_year_id===$target['yearId'] &&
            (int)$journal->accounting_period_id===$target['periodId'] && $journal->reversal_of_id===null &&
            ($reversed || !DB::table('journals')->where('reversal_of_id',$journal->id)->exists()));
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_clearing')
            ->where('entity_id',(string)$journal->id)->where('event_type','synthetic_advance.clearing_prepared')->limit(2)->get();
        $this->require($rows->count()===1 && (int)$rows->first()->actor_user_id===(int)$journal->created_by);
        $p=json_decode($rows->first()->metadata,true,32,JSON_THROW_ON_ERROR);
        $snapshot=$p['snapshot']??null;$body=$p;unset($body['snapshot']);
        $this->require(is_string($snapshot) && hash_equals($this->hash($body),$snapshot) && ($p['target']??null)===$target &&
            is_array($p['priorSnapshots']??null) && is_int($p['remainingBeforeCents']??null) &&
            is_int($p['remainingAfterCents']??null) && $p['remainingBeforeCents']-$target['amountCents']===$p['remainingAfterCents'] &&
            $p['remainingAfterCents']>=0);
        $lines=LedgerPostingGuard::journalEntries($company,(int)$journal->id);
        $this->require(count($lines)===2);
        foreach ($lines as $i=>$line) {
            $e=$target['lines'][$i];
            $this->require((int)$line->line_no===$i+1 && (int)$line->account_id===$e['accountId'] &&
                $this->cents($line->debit)===$e['debitCents'] && $this->cents($line->credit)===$e['creditCents'] &&
                $line->counterparty_ref===$e['counterparty'] && $line->open_item_ref===null && $line->tax_code_id===null &&
                $line->cost_center_id===null && $line->description===null);
        }
        return $p;
    }

    private function advanceClearingHistory(int $company,array $item): array
    {
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_clearing')
            ->where('entity_id',(string)$item['id'])->where('event_type','synthetic_advance.clearing_applied')
            ->orderBy('id')->limit(101)->get();
        $this->require($rows->count()<=100);
        $used=0;$snapshots=[];$latestDate=null;$seen=[];$details=[];$active=0;$count=0;
        foreach ($rows as $row) {
            $m=json_decode($row->metadata,true,32,JSON_THROW_ON_ERROR);
            $eventId=$m['eventId']??null;$journalId=$m['journalId']??null;
            $this->require(is_int($eventId) && is_int($journalId) && !isset($seen[$eventId]));
            $t=$this->advanceClearingTarget($company,(int)$row->actor_user_id,$item,$eventId,false);
            $j=DB::table('journals')->where('company_id',$company)->where('id',$journalId)->first();
            $this->require($j!==null && in_array($j->status,['posted','reversed'],true) && $j->posted_at!==null &&
                (int)$j->posted_by===(int)$row->actor_user_id && (int)$j->created_by!==(int)$j->posted_by);
            $p=$this->clearingPrepared($company,$j,$t,$j->status==='reversed');
            $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
                ->where('entity_id',(string)$journalId)->where('event_type','journal.posted')->limit(2)->get();
            $this->require($audit->count()===1 && (int)$audit->first()->actor_user_id===(int)$j->posted_by &&
                json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$j->number,'period_id'=>$t['periodId']] &&
                $m===['eventId'=>$eventId,'journalId'=>$journalId,'preparedSnapshot'=>$p['snapshot']]);
            $seen[$eventId]=true;$snapshots[]=$this->hash($m);$count++;
            $reversal=$this->clearingReversalEvidence($company,$j,$t,$p);
            if ($reversal===null) {$used+=$t['amountCents'];$active++;}
            else {$snapshots[]=$reversal['snapshot'];$count++;}
            $date=$reversal['date']??$t['effectiveDate'];
            $details[]=['eventId'=>$eventId,'journalId'=>$journalId,'effectiveDate'=>$t['effectiveDate'],
                'amountCents'=>$t['amountCents'],'snapshot'=>$p['snapshot'],'reversal'=>$reversal];
            if ($latestDate===null || $date>$latestDate) $latestDate=$date;
        }
        return ['used'=>$used,'count'=>$count,'active'=>$active,'snapshots'=>$snapshots,'latestDate'=>$latestDate,'events'=>$seen,'details'=>$details];
    }

    /** Preview or prepare one whole advance clearing. Posting is a separate guarded action. */
    public function advanceClearing(int $company,int $actor,int $itemId,int $eventId,string $action='preview',?string $expected=null): array
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $itemId>0 && $eventId>0 &&
            in_array($action,['preview','prepare'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$eventId,$action,$expected) {
            $item=$this->item($company,$itemId);
            $target=$this->advanceClearingTarget($company,$actor,$item,$eventId,$action==='prepare');
            $number='SYN-ADV-CLR-'.$eventId;
            $rows=DB::table('journals')->where('company_id',$company)
                ->whereNull('reversal_of_id')->where(fn($q)=>$q->where('number',$number)->orWhere('document_ref',$number))->limit(2)->get();
            $this->require($rows->count()<=1);
            $h=$this->history($company,'open_item_id',$itemId,$item,'item');
            if ($rows->isNotEmpty()) {
                $this->require($action==='preview');$j=$rows->first();$p=$this->clearingPrepared($company,$j,$target,$j->status==='reversed');
                if (in_array($j->status,['posted','reversed'],true)) {
                    $this->require(isset($this->advanceClearingHistory($company,$item)['events'][$eventId]));
                    return $p+['status'=>$j->status==='reversed'?'reversed':'applied','journalId'=>(int)$j->id,'currentRemainingCents'=>$h['remaining']];
                }
                $this->require($j->status==='draft' && $j->posted_by===null && $j->posted_at===null &&
                    $p===$this->clearingPlan($target,$h));
                return $p+['status'=>'draft_prepared','journalId'=>(int)$j->id,'currentRemainingCents'=>$h['remaining']];
            }
            $p=$this->clearingPlan($target,$h);
            if ($action==='preview') return $p+['status'=>'preview','journalId'=>null,'currentRemainingCents'=>$h['remaining']];
            $this->require(hash_equals($p['snapshot'],$expected));
            LedgerPostingGuard::openPeriod($company,$target['yearId'],$target['periodId']);
            $jid=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$target['yearId'],
                'accounting_period_id'=>$target['periodId'],'number'=>$number,'document_ref'=>$number,
                'posting_date'=>$target['effectiveDate'],'description'=>'Synthetic isolated journal','status'=>'draft',
                'created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            $money=static fn(int $n):string=>intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
            foreach ($target['lines'] as $i=>$line) DB::table('journal_entries')->insert(['journal_id'=>$jid,'line_no'=>$i+1,
                'account_id'=>$line['accountId'],'debit'=>$money($line['debitCents']),'credit'=>$money($line['creditCents']),
                'counterparty_ref'=>$line['counterparty'],'created_at'=>now(),'updated_at'=>now()]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_advance_clearing',
                'entity_id'=>(string)$jid,'event_type'=>'synthetic_advance.clearing_prepared',
                'metadata'=>json_encode($p,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            return $p+['status'=>'draft_prepared','journalId'=>$jid,'currentRemainingCents'=>$h['remaining']];
        });
    }

    /** Called only by PostJournal; return the exact allocation to record in its transaction. */
    public function assertAdvanceClearingPostingAllowed(object $journal,int $actor): array
    {
        $company=(int)$journal->company_id;
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $journal->status==='draft' &&
            $actor!==(int)$journal->created_by && preg_match('/^SYN-ADV-CLR-([1-9][0-9]{0,11})$/D',(string)$journal->document_ref,$m)===1);
        return $this->transaction($company,$actor,function() use($journal,$actor,$company,$m) {
            $eventId=(int)$m[1];
            $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_clearing')
                ->where('entity_id',(string)$journal->id)->where('event_type','synthetic_advance.clearing_prepared')->limit(2)->get();
            $this->require($rows->count()===1);
            $p=json_decode($rows->first()->metadata,true,32,JSON_THROW_ON_ERROR);$itemId=$p['target']['itemId']??null;
            $this->require(is_int($itemId) && $itemId>0);
            $item=$this->item($company,$itemId);$t=$this->advanceClearingTarget($company,$actor,$item,$eventId,false);
            $h=$this->history($company,'open_item_id',$itemId,$item,'item');
            $this->require($this->clearingPrepared($company,$journal,$t)===$this->clearingPlan($t,$h) &&
                !isset($this->advanceClearingHistory($company,$item)['events'][$eventId]));
            return ['itemId'=>$itemId,'metadata'=>['eventId'=>$eventId,'journalId'=>(int)$journal->id,'preparedSnapshot'=>$p['snapshot']]];
        });
    }

    /** A reversed clearing is retained, never silently re-used. Validate both journals and both audit records. */
    private function clearingReversalEvidence(int $company,object $j,array $t,array $p): ?array
    {
        $rows=DB::table('journals')->where('reversal_of_id',$j->id)->limit(2)->get();
        $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_clearing')
            ->where('entity_id',(string)$j->id)->where('event_type','synthetic_advance.clearing_reversed')->limit(2)->get();
        if ($j->status==='posted') {
            $this->require($rows->isEmpty() && $records->isEmpty());
            return null;
        }
        $this->require($j->status==='reversed' && $rows->count()===1 && $records->count()===1);
        $rev=$rows->first();$record=$records->first();
        $date=$this->date($rev->posting_date);
        $this->require((int)$rev->company_id===$company && $rev->status==='posted' &&
            $rev->number==='SYN-ADV-REV-'.$t['eventId'] && $rev->document_ref===$j->document_ref &&
            $rev->description==='STORNO: Synthetic isolated journal' && $rev->posted_at!==null &&
            (int)$rev->posted_by===(int)$record->actor_user_id && (int)$rev->created_by===(int)$rev->posted_by &&
            (int)$rev->posted_by!==(int)$j->posted_by && (int)$rev->posted_by!==(int)$j->created_by &&
            (int)$rev->fiscal_year_id===$t['yearId'] && (int)$rev->accounting_period_id===$t['periodId'] &&
            $date>=$t['effectiveDate'] && !DB::table('journals')->where('reversal_of_id',$rev->id)->exists());
        $period=DB::table('accounting_periods')->where('id',$t['periodId'])->where('fiscal_year_id',$t['yearId'])
            ->where('starts_on','<=',$date)->where('ends_on','>=',$date)->exists();
        $this->require($period);
        $lines=LedgerPostingGuard::journalEntries($company,(int)$rev->id);
        $this->require(count($lines)===2);
        foreach ($lines as $i=>$line) {
            $e=$t['lines'][$i];
            $this->require((int)$line->line_no===$i+1 && (int)$line->account_id===$e['accountId'] &&
                $this->cents($line->debit)===$e['creditCents'] && $this->cents($line->credit)===$e['debitCents'] &&
                $line->counterparty_ref===$e['counterparty'] && $line->open_item_ref===null && $line->tax_code_id===null &&
                $line->cost_center_id===null && $line->description===null);
        }
        $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
            ->where('entity_id',(string)$j->id)->where('event_type','journal.reversed')->limit(2)->get();
        $m=json_decode($record->metadata,true,32,JSON_THROW_ON_ERROR);
        $body=$m['plan']??null;
        $this->require($audit->count()===1 && (int)$audit->first()->actor_user_id===(int)$rev->posted_by &&
            json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['reversal_journal_id'=>(int)$rev->id,'number'=>$rev->number] &&
            ($m['reversalJournalId']??null)===(int)$rev->id && is_array($body) &&
            ($body['companyId']??null)===$company && ($body['eventId']??null)===$t['eventId'] &&
            ($body['journalId']??null)===(int)$j->id && ($body['itemId']??null)===$t['itemId'] &&
            ($body['preparedSnapshot']??null)===$p['snapshot'] && ($body['date']??null)===$date &&
            ($body['amountCents']??null)===$t['amountCents'] && is_int($body['remainingBeforeCents']??null) &&
            ($body['remainingAfterCents']??null)===$body['remainingBeforeCents']+$t['amountCents'] &&
            $body['remainingAfterCents']<=$t['originalGrossCents'] && is_array($body['priorSnapshots']??null));
        $snapshot=$body['snapshot']??null;unset($body['snapshot']);
        $this->require(is_string($snapshot) && hash_equals($this->hash($body),$snapshot));
        return ['journalId'=>(int)$rev->id,'date'=>$date,'snapshot'=>$snapshot];
    }

    /** Snapshot-bound full storno of a managed clearing, not a refund or revocation of the received advance. */
    public function advanceClearingReversal(int $company,int $actor,int $itemId,int $eventId,string $date,
        string $action='preview',?string $expected=null): array
    {
        $this->date($date);
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $itemId>0 && $eventId>0 &&
            in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$eventId,$date,$action,$expected) {
            $item=$this->item($company,$itemId);
            $t=$this->advanceClearingTarget($company,$actor,$item,$eventId,$action==='apply');
            $rows=DB::table('journals')->where('company_id',$company)->where('number','SYN-ADV-CLR-'.$eventId)->limit(2)->get();
            $this->require($rows->count()===1);$j=$rows->first();
            $this->require($j->status==='posted' && $actor!==(int)$j->created_by && $actor!==(int)$j->posted_by);
            $p=$this->clearingPrepared($company,$j,$t);
            $history=$this->history($company,'open_item_id',$itemId,$item,'item');
            $this->require(isset($this->advanceClearingHistory($company,$item)['events'][$eventId]) &&
                $history['count']<100 && $date>=($history['latestDate']??$t['effectiveDate']) &&
                $date>=$t['effectiveDate'] && $history['remaining']+$t['amountCents']<=$item['originalCents']);
            $period=LedgerPostingGuard::openPeriod($company,$t['yearId'],$t['periodId']);
            $this->require($date>=$period->starts_on && $date<=$period->ends_on &&
                !DB::table('journals')->where('company_id',$company)->where('number','SYN-ADV-REV-'.$eventId)->exists());
            $body=['companyId'=>$company,'eventId'=>$eventId,'itemId'=>$itemId,'journalId'=>(int)$j->id,
                'preparedSnapshot'=>$p['snapshot'],'date'=>$date,'amountCents'=>$t['amountCents'],
                'remainingBeforeCents'=>$history['remaining'],'remainingAfterCents'=>$history['remaining']+$t['amountCents'],
                'priorSnapshots'=>$history['snapshots'],'syntheticOnly'=>true,'paymentAllowed'=>false,'taxFiled'=>false];
            $plan=$body+['snapshot'=>$this->hash($body)];
            if ($action==='preview') return $plan+['reversalJournalId'=>null,'applied'=>false];
            $this->require(hash_equals($plan['snapshot'],$expected));
            $rid=app(ReverseJournal::class)->execute((int)$j->id,$actor,'SYN-ADV-REV-'.$eventId,$date,$plan['snapshot']);
            return $plan+['reversalJournalId'=>$rid,'applied'=>true];
        });
    }

    /** Called by ReverseJournal in its own transaction before it changes the original journal. */
    public function assertAdvanceClearingReversalAllowed(object $journal,int $actor,string $number,string $date,?string $snapshot): array
    {
        $company=(int)$journal->company_id;
        $this->require(is_string($snapshot) && preg_match('/^[a-f0-9]{64}$/D',$snapshot)===1 &&
            preg_match('/^SYN-ADV-CLR-([1-9][0-9]{0,11})$/D',(string)$journal->number,$m)===1 &&
            $number==='SYN-ADV-REV-'.$m[1]);
        $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_advance_clearing')
            ->where('entity_id',(string)$journal->id)->where('event_type','synthetic_advance.clearing_prepared')->limit(2)->get();
        $this->require($rows->count()===1);
        $p=json_decode($rows->first()->metadata,true,32,JSON_THROW_ON_ERROR);$itemId=$p['target']['itemId']??null;
        $this->require(is_int($itemId) && $itemId>0);
        // Enforce invoice write even when called directly, outside the intended API wrapper.
        $this->advanceClearingTarget($company,$actor,$this->item($company,$itemId),(int)$m[1],true);
        $plan=$this->advanceClearingReversal($company,$actor,$itemId,(int)$m[1],$date);
        $this->require(hash_equals($plan['snapshot'],$snapshot));
        unset($plan['applied'],$plan['reversalJournalId']);
        return $plan;
    }

    private function correctionCompensationLines(int $company,array $target): array
    {
        $lines=LedgerPostingGuard::journalEntries($company,$target['adjustmentJournalId']);
        $this->require(count($lines)>=2 && count($lines)<=3);
        return array_map(fn($l)=>['lineNo'=>(int)$l->line_no,'accountId'=>(int)$l->account_id,
            'debitCents'=>$this->cents($l->credit),'creditCents'=>$this->cents($l->debit),
            'counterparty'=>$l->counterparty_ref],$lines);
    }

    /** Original correction remains posted and immutable; separately verify its compensating journal. */
    private function correctionCompensationEvidence(int $company,array $target,string $applicationSnapshot): ?array
    {
        $number='SYN-COR-REV-'.$target['eventId'];
        $journals=DB::table('journals')->where('company_id',$company)->where(fn($q)=>$q->where('number',$number)->orWhere('document_ref',$number))->limit(2)->get();
        $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_correction_compensation')
            ->where('entity_id',(string)$target['eventId'])->where('event_type','synthetic_adjustment.compensation_posted')->limit(2)->get();
        if ($journals->isEmpty()) {
            $this->require($records->isEmpty());
            return null;
        }
        $this->require($journals->count()===1);$j=$journals->first();
        $this->require($j->number===$number && $j->document_ref===$number && $j->description==='Synthetic correction compensation' &&
            $j->status==='posted' && $j->posted_at!==null && $j->reversal_of_id===null &&
            (int)$j->created_by===(int)$j->posted_by && !DB::table('journals')->where('reversal_of_id',$j->id)->exists());
        $original=DB::table('journals')->where('company_id',$company)->where('id',$target['adjustmentJournalId'])->first();
        $this->require($original!==null && (int)$j->created_by!==(int)$original->created_by &&
            (int)$j->created_by!==(int)$original->posted_by && (int)$j->fiscal_year_id===(int)$original->fiscal_year_id &&
            (int)$j->accounting_period_id===(int)$original->accounting_period_id && $j->posting_date>=$target['effectiveDate']);
        $date=$this->date($j->posting_date);
        $this->require(DB::table('accounting_periods')->where('id',$j->accounting_period_id)->where('fiscal_year_id',$j->fiscal_year_id)
            ->where('starts_on','<=',$date)->where('ends_on','>=',$date)->exists());
        $audit=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','journal')
            ->where('entity_id',(string)$j->id)->where('event_type','journal.posted')->limit(2)->get();
        $this->require($records->count()===1 && $audit->count()===1 && (int)$records->first()->actor_user_id===(int)$j->posted_by &&
            (int)$audit->first()->actor_user_id===(int)$j->posted_by &&
            json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)===['number'=>$number,'period_id'=>(int)$j->accounting_period_id]);
        $m=json_decode($records->first()->metadata,true,32,JSON_THROW_ON_ERROR);$p=$m['plan']??null;
        $this->require(($m['journalId']??null)===(int)$j->id && is_array($p) && ($p['target']??null)===$target &&
            ($p['applicationSnapshot']??null)===$applicationSnapshot && ($p['date']??null)===$date &&
            ($p['yearId']??null)===(int)$j->fiscal_year_id && ($p['periodId']??null)===(int)$j->accounting_period_id &&
            ($p['syntheticOnly']??null)===true && ($p['paymentAllowed']??null)===false &&
            is_int($p['remainingBeforeCents']??null) && is_int($p['remainingAfterCents']??null) &&
            $p['remainingBeforeCents']>=0 && $p['remainingAfterCents']===$p['remainingBeforeCents']+$target['amountCents'] &&
            is_array($p['priorSnapshots']??null));
        $snapshot=$p['snapshot']??null;$body=$p;unset($body['snapshot']);
        $this->require(is_string($snapshot) && hash_equals($this->hash($body),$snapshot));
        $expected=$this->correctionCompensationLines($company,$target);
        $this->require(($p['lines']??null)===$expected);
        $lines=LedgerPostingGuard::journalEntries($company,(int)$j->id);
        $this->require(count($lines)===count($expected));
        foreach ($lines as $i=>$l) {
            $e=$expected[$i];
            $this->require((int)$l->line_no===$e['lineNo'] && (int)$l->account_id===$e['accountId'] &&
                $this->cents($l->debit)===$e['debitCents'] && $this->cents($l->credit)===$e['creditCents'] &&
                $l->counterparty_ref===$e['counterparty'] && $l->open_item_ref===null && $l->tax_code_id===null &&
                $l->cost_center_id===null && $l->description===null && ($l->partner_id??null)===null);
        }
        if ($target['adjustmentKind']==='return') {
            $stock=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class)
                ->qaReturnCompensationPlan($company,(int)$j->posted_by,$target['eventId'],false);
            $this->require(($p['stock']??null)===$stock);
            $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_stock_return_compensation')
                ->where('entity_id',(string)$stock['deliveryId'])->where('event_type','synthetic_inventory.return_compensated')->limit(2)->get();
            $this->require($rows->count()===1 && (int)$rows->first()->actor_user_id===(int)$j->posted_by &&
                json_decode($rows->first()->metadata,true,16,JSON_THROW_ON_ERROR)===
                    ['eventId'=>$target['eventId'],'journalId'=>(int)$j->id,'snapshot'=>$stock['snapshot']]);
        } else $this->require(array_key_exists('stock',$p) && $p['stock']===null);
        return ['journalId'=>(int)$j->id,'date'=>$date,'snapshot'=>$snapshot];
    }

    /**
     * Explicit commercial tax evidence, not a VAT return. Keep posted correction
     * movements and unposted advance projections in separate buckets.
     */
    public function commercialTaxEvidence(int $company,int $actor,int $itemId,int $advanceEvent,int $bankAccount,
        string $bankReference,string $start,string $end): array
    {
        $this->date($start);$this->date($end);
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false) &&
            $itemId>0 && $advanceEvent>0 && $bankAccount>0 && $start<=$end &&
            substr($start,8)==='01' &&
            (new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d')===$end);
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$advanceEvent,$bankAccount,$bankReference,$start,$end) {
            foreach (['tax.read','tax.prepare'] as $permission) {
                $this->require(DB::table('company_user as m')->join('permission_role as pr','pr.role_id','=','m.role_id')
                    ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                    ->where('m.user_id',$actor)->where('m.status','active')->where('p.key',$permission)->exists());
            }
            $item=$this->item($company,$itemId);
            $this->require($item['source']['direction']==='receivable');
            $history=$this->correctionHistory($company,$item);
            $service=app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class);
            $rows=[];$totals=['netCents'=>0,'taxCents'=>0,'grossCents'=>0];$seen=[];
            foreach ($history['details'] as $detail) {
                $proof=$service->adjustmentDocumentProof($company,$actor,$detail['eventId'],false);
                $this->require($proof['journalId']===$detail['journalId'] &&
                    $proof['date']===$detail['effectiveDate'] && $proof['grossCents']===-$detail['amountCents'] &&
                    is_int($proof['netCents']) && is_int($proof['taxCents']) &&
                    $proof['netCents']+$proof['taxCents']===$proof['grossCents']);
                $movements=[['kind'=>$proof['adjustmentKind'],'date'=>$proof['date'],'journalId'=>$proof['journalId'],
                    'snapshot'=>$detail['snapshot'],'sign'=>1]];
                if ($detail['reversal']!==null) $movements[]=['kind'=>'compensation','date'=>$detail['reversal']['date'],
                    'journalId'=>$detail['reversal']['journalId'],'snapshot'=>$detail['reversal']['snapshot'],'sign'=>-1];
                foreach ($movements as $m) {
                    $this->require(!isset($seen[$m['journalId']]));$seen[$m['journalId']]=true;
                    if ($m['date']<$start || $m['date']>$end) continue;
                    $r=['eventId'=>$detail['eventId'],'sourceInvoiceId'=>$proof['sourceId'],
                        'sourceFingerprint'=>$proof['sourceFingerprint'],'kind'=>$m['kind'],'date'=>$m['date'],
                        'journalId'=>$m['journalId'],'snapshot'=>$m['snapshot']];
                    foreach ($totals as $field=>$unused) {
                        $r[$field]=$m['sign']*$proof[$field];$totals[$field]+=$r[$field];
                    }
                    $rows[]=$r;
                }
            }
            usort($rows,fn($a,$b)=>strcmp($a['date'],$b['date']) ?: $a['journalId']<=>$b['journalId']);
            $receipt=$this->advanceReceipt($company,$actor,$advanceEvent,$bankAccount,$bankReference);
            $this->require($receipt['linked']===true && $receipt['target']['eventId']===$advanceEvent &&
                $receipt['target']['date']>=$start && $receipt['target']['date']<=$end &&
                $receipt['target']['taxProjection']['taxPosted']===false &&
                $receipt['target']['taxProjection']['taxFiled']===false);
            $body=['companyId'=>$company,'itemId'=>$itemId,'start'=>$start,'end'=>$end,
                'correctionMovements'=>$rows,'correctionTotals'=>$totals,
                'advanceProjection'=>$receipt['target']['taxProjection'],'advanceReceiptSnapshot'=>$receipt['snapshot'],
                'advanceEventId'=>$advanceEvent,'advanceJournalId'=>$receipt['target']['journalId'],
                'explicitScopeOnly'=>true,'syntheticOnly'=>true,'completeReturn'=>false,
                'submissionAllowed'=>false,'postingAllowed'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    /**
     * Reconcile one managed return across financial and original-cost stock
     * evidence. Never treat selling price as stock value or post cost of sales.
     */
    public function commercialReturnEvidence(int $company,int $actor,int $itemId,int $eventId): array
    {
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $itemId>0 && $eventId>0 &&
            config('finai.synthetic_commercial_adjustment_plans_enabled',false));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$eventId) {
            $item=$this->item($company,$itemId);
            $target=$this->correctionTarget($company,$actor,$item,$eventId,false);
            $this->require($target['adjustmentKind']==='return');
            $history=$this->correctionHistory($company,$item);
            $matches=array_values(array_filter($history['details'],fn($r)=>$r['eventId']===$eventId));
            $this->require(count($matches)===1);
            $detail=$matches[0];
            $stock=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class);
            $receipt=$stock->qaReturnReceipt($company,$actor,$eventId,'preview',null,true);
            $source=$receipt['input']['source'];
            $this->require($receipt['status']==='applied' && $receipt['companyId']===$company &&
                $source['eventId']===$eventId && $source['invoiceId']===$target['invoiceId'] &&
                $source['adjustmentFingerprint']===$target['adjustmentFingerprint'] &&
                $source['date']===$target['effectiveDate'] && $detail['journalId']===$target['adjustmentJournalId']);
            $comp=$detail['reversal'];$inverse=null;
            if ($comp!==null) {
                $inverse=$stock->qaReturnCompensationPlan($company,$actor,$eventId,false);
                $this->require($inverse['returnSnapshot']===$receipt['snapshot'] &&
                    $inverse['deliveryId']===$source['deliveryId'] && count($inverse['lines'])===count($receipt['lines']));
                foreach ($receipt['lines'] as $i=>$line) {
                    $l=$inverse['lines'][$i];
                    $this->require($l['product']===$line['product'] && $l['quantity']===$line['quantity'] &&
                        $l['movementValue']===$line['movementValue']);
                }
            }
            $lines=[];$value=0;
            foreach ($receipt['lines'] as $l) {
                $this->require(is_int($l['movementValue']) && $l['movementValue']>=0 &&
                    $value<=PHP_INT_MAX-$l['movementValue']);
                $value+=$l['movementValue'];
                $lines[]=['lineNo'=>$l['lineNo'],'productId'=>$l['product'],'warehouseId'=>$l['before']['warehouseId'],
                    'locationId'=>$l['before']['locationId'],'returnedPieces'=>$l['quantity'],
                    'compensatedPieces'=>$comp===null?0:$l['quantity'],'originalCostValue'=>$l['movementValue'],
                    'netRestoredCostValue'=>$comp===null?$l['movementValue']:0];
            }
            $body=['companyId'=>$company,'itemId'=>$itemId,'eventId'=>$eventId,'invoiceId'=>$target['invoiceId'],
                'deliveryId'=>$source['deliveryId'],'date'=>$target['effectiveDate'],
                'correctionJournalId'=>$target['adjustmentJournalId'],'correctionSnapshot'=>$detail['snapshot'],
                'compensation'=>$comp,'grossCorrectionCents'=>-$target['amountCents'],
                'netReceivableReductionCents'=>$comp===null?$target['amountCents']:0,
                'issueSnapshot'=>$source['issueSnapshot'],'returnSnapshot'=>$receipt['snapshot'],
                'stockCompensationSnapshot'=>$inverse['snapshot']??null,'stockLines'=>$lines,
                'stockValueScale'=>100000000,'restoredOriginalCostValue'=>$value,
                'netRestoredCostValue'=>$comp===null?$value:0,'syntheticOnly'=>true,'explicitScopeOnly'=>true,
                'costProjection'=>\App\Domain\Inventory\ReturnCostJournalProjection::project($value,$comp!==null),
                'costOfSalesPosted'=>false,'postingAllowed'=>false,'stockChanged'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    /** Full correction compensation in one isolated transaction, with exact stock inverse for a return. */
    public function compensateCorrection(int $company,int $actor,int $itemId,int $eventId,string $date,
        string $action='preview',?string $expected=null): array
    {
        $this->date($date);
        $this->require(\App\Application\CRM\CrmQaDatabase::allowed() && $itemId>0 && $eventId>0 &&
            in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$eventId,$date,$action,$expected) {
            $item=$this->item($company,$itemId);
            $target=$this->correctionTarget($company,$actor,$item,$eventId,$action==='apply');
            $rows=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_adjustment_receivable')
                ->where('entity_id',(string)$itemId)->where('event_type','synthetic_adjustment.receivable_applied')->limit(101)->get();
            $this->require($rows->count()<=100);
            $matched=$rows->filter(fn($r)=>(json_decode($r->metadata,true,32,JSON_THROW_ON_ERROR)['target']['eventId']??null)===$eventId);
            $this->require($matched->count()===1);
            $applied=$matched->first();$saved=json_decode($applied->metadata,true,32,JSON_THROW_ON_ERROR);
            $this->require($saved['target']===$target && $this->correctionCompensationEvidence($company,$target,$saved['snapshot'])===null);
            $j=DB::table('journals')->where('company_id',$company)->where('id',$target['adjustmentJournalId'])->first();
            $planAuthor=DB::table('audit_logs')->where('company_id',$company)->where('id',$eventId)
                ->where('entity_type','synthetic_commercial_plan')->where('event_type','synthetic_commercial.plan_saved')->first();
            $this->require($j!==null && $planAuthor!==null && $actor!==(int)$planAuthor->actor_user_id &&
                $actor!==(int)$j->created_by && $actor!==(int)$j->posted_by && $actor!==(int)$applied->actor_user_id);
            $this->require(!DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_adjustment_workflow')
                ->where('entity_id',(string)$j->id)->where('event_type','synthetic_adjustment.approved')->where('actor_user_id',$actor)->exists());
            $h=$this->history($company,'open_item_id',$itemId,$item,'item');
            $this->require($h['count']<100 && $date>=($h['latestDate']??$target['effectiveDate']) &&
                $date>=$target['effectiveDate'] && $h['remaining']+$target['amountCents']<=$item['originalCents']);
            $year=(int)$j->fiscal_year_id;$pid=(int)$j->accounting_period_id;
            $period=LedgerPostingGuard::openPeriod($company,$year,$pid);
            $this->require($date>=$period->starts_on && $date<=$period->ends_on);
            $stock=$target['adjustmentKind']==='return'?
                app(\App\Application\Inventory\SyntheticWarehouseTransfer::class)->qaReturnCompensationPlan($company,$actor,$eventId):null;
            $body=['target'=>$target,'applicationSnapshot'=>$saved['snapshot'],'date'=>$date,'yearId'=>$year,'periodId'=>$pid,
                'lines'=>$this->correctionCompensationLines($company,$target),'stock'=>$stock,'priorSnapshots'=>$h['snapshots'],
                'remainingBeforeCents'=>$h['remaining'],'remainingAfterCents'=>$h['remaining']+$target['amountCents'],
                'syntheticOnly'=>true,'paymentAllowed'=>false,'taxFiled'=>false];
            $p=$body+['snapshot'=>$this->hash($body)];
            if ($action==='preview') return $p+['journalId'=>null,'applied'=>false];
            $this->require(hash_equals($p['snapshot'],$expected));
            $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
                ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
                ->join('permissions as pe','pe.id','=','pr.permission_id')->where('m.company_id',$company)
                ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)->whereNotNull('u.email_verified_at')
                ->where('pe.key','invoices.approve')->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])
                    ->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
            $number='SYN-COR-REV-'.$eventId;
            $jid=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$year,'accounting_period_id'=>$pid,
                'number'=>$number,'document_ref'=>$number,'posting_date'=>$date,'description'=>'Synthetic correction compensation',
                'status'=>'posted','created_by'=>$actor,'posted_by'=>$actor,'posted_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            $money=static fn(int $n):string=>intdiv($n,100).'.'.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
            foreach ($p['lines'] as $l) DB::table('journal_entries')->insert(['journal_id'=>$jid,'line_no'=>$l['lineNo'],
                'account_id'=>$l['accountId'],'debit'=>$money($l['debitCents']),'credit'=>$money($l['creditCents']),
                'counterparty_ref'=>$l['counterparty'],'created_at'=>now(),'updated_at'=>now()]);
            LedgerPostingGuard::journalEntries($company,$jid);
            DB::table('audit_logs')->insert([
                ['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'journal','entity_id'=>(string)$jid,
                    'event_type'=>'journal.posted','metadata'=>json_encode(['number'=>$number,'period_id'=>$pid],JSON_THROW_ON_ERROR),'created_at'=>now()],
                ['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_correction_compensation','entity_id'=>(string)$eventId,
                    'event_type'=>'synthetic_adjustment.compensation_posted','metadata'=>json_encode(['plan'=>$p,'journalId'=>$jid],JSON_THROW_ON_ERROR),'created_at'=>now()],
            ]);
            if ($stock!==null) app(\App\Application\Inventory\SyntheticWarehouseTransfer::class)
                ->qaApplyReturnCompensation($company,$actor,$eventId,$jid,$stock);
            $this->require($this->correctionCompensationEvidence($company,$target,$saved['snapshot'])!==null &&
                $this->history($company,'open_item_id',$itemId,$item,'item')['remaining']===$p['remainingAfterCents']);
            return $p+['journalId'=>$jid,'applied'=>true];
        });
    }
}
