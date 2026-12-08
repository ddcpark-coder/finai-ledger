<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Isolated synthetic claim workflow; never pays or posts a journal. */
final class SyntheticTravelClaims
{
    public function __construct(private readonly SyntheticLedgerReports $reports) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic travel claim.');
    }

    private function hash(array $p): string
    {
        return hash('sha256',json_encode($p,JSON_THROW_ON_ERROR));
    }

    private function date(string $s): \DateTimeImmutable
    {
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return new \DateTimeImmutable($s,new \DateTimeZone('UTC'));
    }

    private function report(int $company,int $actor,int $year,string $end): array
    {
        $r=$this->reports->preview($company,$actor,$year,$end,$end);
        $full=$this->reports->preview($company,$actor,$year,$r['fiscalYearStart'],$end);
        $this->require(Schema::hasTable('qa_travel_claims') && Schema::hasTable('qa_travel_receipts') &&
            $r['allYearEvidenceSnapshot']===$full['allYearEvidenceSnapshot']);
        return $full;
    }

    private function member(int $company,int $actor,string $permission): void
    {
        $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
            ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
            ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
            ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
    }

    private function clean(array $l): void
    {
        foreach (['costCenterId','taxCodeId','partnerId','counterpartyRef','openItemRef'] as $k)
            $this->require($l[$k]===null);
    }

    private function account(int $company,int $id,string $type): void
    {
        $this->require(DB::table('accounts')->where('company_id',$company)->where('id',$id)->where('type',$type)
            ->where('active',true)->where('postable',true)->where('requires_open_item',false)->exists());
    }

    private function line(int $id,int $net): array
    {
        return ['accountId'=>$id,'debitCents'=>max(0,$net),'creditCents'=>max(0,-$net)];
    }

    private function plan(int $company,int $claimant,int $year,array $report,array $input): array
    {
        $keys=['reference','start','end','distanceMeters','rateCentsPerKm','dailyCents','receipts',
            'expenseAccountId','advanceAccountId','payableAccountId','advanceJournalId'];
        $this->require(count($input)===count($keys) && array_diff($keys,array_keys($input))===[]);
        foreach (['reference','start','end'] as $k) $this->require(is_string($input[$k]));
        $ref=$input['reference'];$start=$this->date($input['start']);$end=$this->date($input['end']);
        $days=(int)$start->diff($end)->format('%r%a')+1;
        $this->require((bool)preg_match('/^SYN-TRIP-[1-9][0-9]{0,11}$/D',$ref) && $days>=1 && $days<=30 &&
            $input['start']>=$report['fiscalYearStart'] && $input['end']===$report['end']);
        foreach (['distanceMeters','rateCentsPerKm','dailyCents','expenseAccountId','advanceAccountId','payableAccountId'] as $k)
            $this->require(is_int($input[$k]) && $input[$k]>=0);
        $this->require($input['distanceMeters']<=10_000_000 && $input['rateCentsPerKm']<=200 &&
            $input['dailyCents']<=20000);
        $expense=$input['expenseAccountId'];$advance=$input['advanceAccountId'];$payable=$input['payableAccountId'];
        $this->account($company,$expense,'synthetic_expense');
        $this->account($company,$advance,'synthetic_asset');
        $this->account($company,$payable,'synthetic_liability');
        $mileage=intdiv($input['distanceMeters']*$input['rateCentsPerKm']+500,1000);
        $daily=$days*$input['dailyCents'];$receipts=[];$seen=[];$extra=0;
        $this->require(is_array($input['receipts']) && array_is_list($input['receipts']) && count($input['receipts'])<=30);
        foreach ($input['receipts'] as $receipt) {
            $this->require(is_array($receipt) && count($receipt)===3 && isset($receipt['reference'],$receipt['kind'],$receipt['cents']) &&
                is_string($receipt['reference']) && (bool)preg_match('/^SYN-REC-[1-9][0-9]{0,11}$/D',$receipt['reference']) &&
                !isset($seen[$receipt['reference']]) && in_array($receipt['kind'],['lodging','parking','toll','transport'],true) &&
                is_int($receipt['cents']) && $receipt['cents']>0 && $receipt['cents']<=1_000_000 &&
                !($input['distanceMeters']>0 && $receipt['kind']==='transport'));
            $seen[$receipt['reference']]=true;$extra+=$receipt['cents'];
            $receipts[]=['reference'=>$receipt['reference'],'kind'=>$receipt['kind'],'cents'=>$receipt['cents']];
        }
        usort($receipts,fn($a,$b)=>strcmp($a['reference'],$b['reference']));
        $total=$mileage+$daily+$extra;$this->require($total>0);
        $advanceId=$input['advanceJournalId'];$advanceEvidence=null;$advanced=0;
        $this->require($advanceId===null || (is_int($advanceId) && $advanceId>0));
        if ($advanceId!==null) {
            $j=array_column($report['journalHistory'],null,'journalId')[$advanceId]??null;
            $this->require($j!==null && $j['sourceStatus']==='posted' && $j['reversalOfId']===null &&
                $j['postingDate']<=$input['start'] && count($j['lines'])===2 &&
                DB::table('journals')->where('company_id',$company)->where('id',$advanceId)
                    ->where('document_ref',$ref.'-ADV')->exists() &&
                DB::table('journals')->where('company_id',$company)->where('document_ref',$ref.'-ADV')->count()===1);
            $by=array_column($j['lines'],null,'accountId');$l=$by[$advance]??null;
            $this->require(count($by)===2 && $l!==null && $l['debitCents']>0 && $l['creditCents']===0);
            $advanced=$l['debitCents'];unset($by[$advance]);$offset=array_values($by)[0];
            $this->account($company,$offset['accountId'],'synthetic_bank');
            $this->require($offset['creditCents']===$advanced && $offset['debitCents']===0);
            foreach ($j['lines'] as $line) $this->clean($line);
            $advanceEvidence=$j;
        } else $this->require(!DB::table('journals')->where('company_id',$company)->where('document_ref',$ref.'-ADV')->exists());
        // Excess advance stays on the advance account until independently refunded.
        $used=min($total,$advanced);$due=$total-$used;$refund=$advanced-$used;
        $lines=[$this->line($expense,$total)];
        if ($used>0) $lines[]=$this->line($advance,-$used);
        if ($due>0) $lines[]=$this->line($payable,-$due);
        $this->require(array_sum(array_column($lines,'debitCents'))===array_sum(array_column($lines,'creditCents')));
        $canonical=['reference'=>$ref,'start'=>$input['start'],'end'=>$input['end'],
            'distanceMeters'=>$input['distanceMeters'],'rateCentsPerKm'=>$input['rateCentsPerKm'],'dailyCents'=>$input['dailyCents'],
            'receipts'=>$receipts,'expenseAccountId'=>$expense,'advanceAccountId'=>$advance,'payableAccountId'=>$payable,
            'advanceJournalId'=>$advanceId];
        return ['companyId'=>$company,'claimantId'=>$claimant,'yearId'=>$year,'input'=>$canonical,'days'=>$days,
            'mileageCents'=>$mileage,'dailyAllowanceCents'=>$daily,'receiptCents'=>$extra,'totalCents'=>$total,
            'advanceEvidence'=>$advanceEvidence,'advancedCents'=>$advanced,'advanceUsedCents'=>$used,
            'payableCents'=>$due,'refundDueCents'=>$refund,'lines'=>$lines,'syntheticOnly'=>true,
            'statutoryRatesVerified'=>false,'receiptFilesVerified'=>false,'postingAllowed'=>false,'paymentAllowed'=>false];
    }

    private function audit(int $company,int $actor,string $event,string $ref,string $hash): void
    {
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>$event,
            'entity_type'=>'synthetic_travel_claim','entity_id'=>$ref,'metadata'=>json_encode(['snapshot'=>$hash],JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }

    private function auditExists(int $company,int $actor,string $event,string $ref,string $hash): bool
    {
        return DB::table('audit_logs')->where('company_id',$company)->where('actor_user_id',$actor)
            ->where('event_type',$event)->where('entity_type','synthetic_travel_claim')->where('entity_id',$ref)
            ->where('metadata',json_encode(['snapshot'=>$hash],JSON_THROW_ON_ERROR))->count()===1;
    }

    private function linkMetadata(object $order,array $p,string $hash): array
    {
        $op=json_decode($order->plan,true,32,JSON_THROW_ON_ERROR);
        return ['orderId'=>(int)$order->id,'orderSnapshot'=>$order->snapshot,'decisionDate'=>$order->decision_date,
            'deciderId'=>(int)$order->decider_id,'claimSnapshot'=>$hash,'totalCents'=>$p['totalCents'],
            'budgetCents'=>$op['input']['budgetCents'],'syntheticOnly'=>true,'postingAllowed'=>false];
    }

    private function linkAudit(int $company,object $order,array $p,string $hash,int $claimId,bool $write=false): void
    {
        $meta=$this->hash($this->linkMetadata($order,$p,$hash));
        $data=['company_id'=>$company,'actor_user_id'=>$p['claimantId'],'event_type'=>'synthetic_travel_order.claim_linked',
            'entity_type'=>'synthetic_travel_order','entity_id'=>$order->reference,
            'metadata'=>json_encode(['snapshot'=>$meta],JSON_THROW_ON_ERROR)];
        if ($write) {
            $this->require($order->claim_id===null &&
                DB::table('qa_travel_orders')->where('id',$order->id)->where('company_id',$company)
                    ->whereNull('claim_id')->update(['claim_id'=>$claimId,'updated_at'=>now()])===1);
            DB::table('audit_logs')->insert($data+['created_at'=>now()]);
        } else $this->require((int)$order->claim_id===$claimId && DB::table('audit_logs')->where($data)->count()===1);
    }

    public function submit(int $company,int $claimant,int $year,array $input,string $action='preview',?string $expected=null): array
    {
        $this->require(is_string($input['end']??null) && in_array($action,['preview','submit'],true) &&
            ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$claimant,$year,$input,$action,$expected) {
            $r=$this->report($company,$claimant,$year,$input['end']);
            $this->member($company,$claimant,'projects.time');
            $p=$this->plan($company,$claimant,$year,$r,$input);$hash=$this->hash($p);$ref=$p['input']['reference'];
            $order=null;
            // A known order cannot be bypassed by calling the standalone claim service.
            if (Schema::hasTable('qa_travel_orders')) {
                $order=DB::table('qa_travel_orders')->where('company_id',$company)->where('reference',$ref)->first();
                if ($order!==null) {
                    $op=json_decode($order->plan,true,32,JSON_THROW_ON_ERROR);
                    $this->require(is_array($op) && $this->hash($op)===$order->snapshot && $order->status==='approved' &&
                        (int)$order->claimant_id===$claimant && $op['claimantId']===$claimant && $op['companyId']===$company &&
                        $op['yearId']===$year && $order->decider_id!==null && (int)$order->decider_id!==$claimant &&
                        $order->decision_date!==null && $order->decision_date>=$op['input']['requestedDate'] &&
                        $order->decision_date<$op['input']['start'] && $input['start']===$op['input']['start'] &&
                        $input['end']===$op['input']['end'] && $input['distanceMeters']<=$op['input']['maxDistanceMeters'] &&
                        $p['totalCents']<=$op['input']['budgetCents'] && $p['advancedCents']<=$op['input']['budgetCents'] &&
                        ($p['advanceEvidence']===null || $p['advanceEvidence']['postingDate']>=$order->decision_date));
                    $this->require(DB::table('audit_logs')->where('company_id',$company)->where('actor_user_id',$order->decider_id)
                        ->where('entity_type','synthetic_travel_order')->where('entity_id',$ref)->where('event_type','synthetic_travel_order.decided')
                        ->where('metadata',json_encode(['snapshot'=>$order->snapshot,'decision'=>'approved',
                            'decisionDate'=>$order->decision_date],JSON_THROW_ON_ERROR))->count()===1);
                }
            }
            $existing=DB::table('qa_travel_claims')->where('company_id',$company)->where('reference',$ref)->first();
            if ($existing!==null) {
                $this->require($action==='submit' && hash_equals($hash,$expected) && (int)$existing->claimant_id===$claimant &&
                    $existing->snapshot===$hash && json_decode($existing->plan,true,64,JSON_THROW_ON_ERROR)===$p &&
                    $existing->status==='submitted' && $existing->approver_id===null &&
                    $this->auditExists($company,$claimant,'synthetic_travel.submitted',$ref,$hash));
                $this->receiptsMatch($company,(int)$existing->id,$p);
                if ($order!==null) $this->linkAudit($company,$order,$p,$hash,(int)$existing->id);
                return $p+['claimId'=>(int)$existing->id,'snapshot'=>$hash,'replayed'=>true];
            }
            $this->require(DB::table('qa_travel_claims')->where('company_id',$company)->count()<100 &&
                !DB::table('journals')->where('company_id',$company)->where('document_ref',$ref.'-CLAIM')->exists());
            if ($p['input']['advanceJournalId']!==null)
                $this->require(!DB::table('qa_travel_claims')->where('advance_journal_id',$p['input']['advanceJournalId'])->exists());
            foreach ($p['input']['receipts'] as $l)
                $this->require(!DB::table('qa_travel_receipts')->where('company_id',$company)->where('reference',$l['reference'])->exists());
            if ($order!==null) $this->require($order->claim_id===null);
            if ($action==='preview') return $p+['snapshot'=>$hash];
            $this->require(hash_equals($hash,$expected));
            $id=DB::table('qa_travel_claims')->insertGetId(['company_id'=>$company,'claimant_id'=>$claimant,
                'advance_journal_id'=>$p['input']['advanceJournalId'],'reference'=>$ref,'status'=>'submitted','snapshot'=>$hash,
                'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
            foreach ($p['input']['receipts'] as $l) DB::table('qa_travel_receipts')->insert(['company_id'=>$company,'claim_id'=>$id,'reference'=>$l['reference']]);
            $this->audit($company,$claimant,'synthetic_travel.submitted',$ref,$hash);
            if ($order!==null) $this->linkAudit($company,$order,$p,$hash,$id,true);
            return $p+['claimId'=>$id,'snapshot'=>$hash,'replayed'=>false];
        });
    }

    private function receiptsMatch(int $company,int $id,array $p): void
    {
        $rows=DB::table('qa_travel_receipts')->where('claim_id',$id)->orderBy('reference')->get();
        $this->require($rows->pluck('reference')->all()===array_column($p['input']['receipts'],'reference'));
        foreach ($rows as $row) $this->require((int)$row->company_id===$company);
    }

    private function load(int $company,int $actor,int $year,string $end,int $id): array
    {
        $r=$this->report($company,$actor,$year,$end);
        $row=DB::table('qa_travel_claims')->where('company_id',$company)->where('id',$id)->first();
        $this->require($row!==null);
        $p=json_decode($row->plan,true,64,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && $this->hash($p)===$row->snapshot && $p['yearId']===$year &&
            $p['claimantId']===(int)$row->claimant_id && $p['input']['reference']===$row->reference &&
            $p['input']['advanceJournalId']===($row->advance_journal_id===null?null:(int)$row->advance_journal_id) &&
            $p['input']['end']<=$end);
        $source=$p['input']['end']===$end?$r:$this->report($company,$actor,$year,$p['input']['end']);
        $this->require($this->plan($company,(int)$row->claimant_id,$year,$source,$p['input'])===$p &&
            $this->auditExists($company,(int)$row->claimant_id,'synthetic_travel.submitted',$row->reference,$row->snapshot));
        $this->receiptsMatch($company,$id,$p);
        if (Schema::hasTable('qa_travel_orders')) {
            $order=DB::table('qa_travel_orders')->where('company_id',$company)->where('reference',$row->reference)->first();
            if ($order!==null) {
                $op=json_decode($order->plan,true,32,JSON_THROW_ON_ERROR);
                $this->require(is_array($op) && $this->hash($op)===$order->snapshot && $order->status==='approved' &&
                    (int)$order->claimant_id===(int)$row->claimant_id && $op['companyId']===$company &&
                    $op['yearId']===$year && $order->decider_id!==null && (int)$order->decider_id!==(int)$row->claimant_id &&
                    $order->decision_date!==null &&
                    DB::table('audit_logs')->where('company_id',$company)->where('actor_user_id',$order->decider_id)
                        ->where('entity_type','synthetic_travel_order')->where('entity_id',$row->reference)
                        ->where('event_type','synthetic_travel_order.decided')->where('metadata',json_encode([
                            'snapshot'=>$order->snapshot,'decision'=>'approved','decisionDate'=>$order->decision_date],JSON_THROW_ON_ERROR))->count()===1);
                $this->linkAudit($company,$order,$p,$row->snapshot,$id);
            }
        }
        return [$row,$p,$r];
    }

    public function approve(int $company,int $actor,int $year,string $end,int $id,string $expected): array
    {
        return DB::transaction(function() use($company,$actor,$year,$end,$id,$expected) {
            [$row,$p]=$this->load($company,$actor,$year,$end,$id);
            $this->member($company,$actor,'procurement.approve');
            LedgerPostingGuard::requireWriter($company,$actor);
            $this->require($actor!==(int)$row->claimant_id && hash_equals($row->snapshot,$expected) &&
                !DB::table('journals')->where('company_id',$company)->where('document_ref',$row->reference.'-CLAIM')->exists());
            if ($row->status==='approved') {
                $this->require((int)$row->approver_id===$actor &&
                    $this->auditExists($company,$actor,'synthetic_travel.approved',$row->reference,$expected));
                return ['claimId'=>$id,'status'=>'approved','snapshot'=>$expected,'replayed'=>true,'postingAllowed'=>false];
            }
            $this->require($row->status==='submitted' && $row->approver_id===null);
            DB::table('qa_travel_claims')->where('id',$id)->where('company_id',$company)
                ->update(['status'=>'approved','approver_id'=>$actor,'updated_at'=>now()]);
            $this->audit($company,$actor,'synthetic_travel.approved',$row->reference,$expected);
            return ['claimId'=>$id,'status'=>'approved','snapshot'=>$expected,'replayed'=>false,'postingAllowed'=>false];
        });
    }

    /** Verify full, independently posted bank settlement; no payment execution. */
    public function settlement(int $company,int $actor,int $year,string $end,int $id,int $bank): array
    {
        return DB::transaction(function() use($company,$actor,$year,$end,$id,$bank) {
            $matched=$this->reconcile($company,$actor,$year,$end,$id);
            [$row,$p,$r]=$this->load($company,$actor,$year,$end,$id);
            $this->member($company,$actor,'bank.read');
            $this->account($company,$bank,'synthetic_bank');
            $this->require($matched['status']==='journal_matched');
            $journals=array_column($r['journalHistory'],null,'journalId');
            $claim=$journals[$matched['journalId']];
            $due=$p['payableCents'];$refund=$p['refundDueCents'];
            $ref=$row->reference;
            $matches=DB::table('journals')->where('company_id',$company)
                ->whereIn('document_ref',[$ref.'-PAY',$ref.'-REFUND'])->limit(2)->get();
            $this->require($matches->count()<=1);
            $settledId=null;$status=$due>0?'awaiting_payment':($refund>0?'awaiting_refund':'balanced');
            if ($matches->count()===1) {
                $m=$matches[0];$j=$journals[(int)$m->id]??null;
                $this->require(($due>0 && $m->document_ref===$ref.'-PAY') ||
                    ($refund>0 && $m->document_ref===$ref.'-REFUND'));
                $this->require($j!==null && $j['sourceStatus']==='posted' && $j['reversalOfId']===null &&
                    $j['postingDate']>=$claim['postingDate'] && count($j['lines'])===2);
                $expected=$due>0?[$this->line($p['input']['payableAccountId'],$due),$this->line($bank,-$due)]:
                    [$this->line($bank,$refund),$this->line($p['input']['advanceAccountId'],-$refund)];
                $actual=[];
                foreach ($j['lines'] as $l) {
                    $this->clean($l);$this->require(!isset($actual[$l['accountId']]));
                    $actual[$l['accountId']]=$this->line($l['accountId'],$l['debitCents']-$l['creditCents']);
                }
                foreach ($expected as $l) $this->require(($actual[$l['accountId']]??null)===$l);
                $settledId=$j['journalId'];$status='settlement_matched';
            }
            $body=['companyId'=>$company,'actorId'=>$actor,'claimId'=>$id,'claimJournalId'=>$matched['journalId'],
                'settlementJournalId'=>$settledId,'status'=>$status,'bankAccountId'=>$bank,
                'remainingPayableCents'=>$settledId===null?$due:0,'remainingRefundCents'=>$settledId===null?$refund:0,
                'claimSnapshot'=>$row->snapshot,'ledgerSnapshot'=>$r['snapshot'],'syntheticOnly'=>true,
                'bankStatementVerified'=>false,'paymentAllowed'=>false,'postingAllowed'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    public function reconcile(int $company,int $actor,int $year,string $end,int $id): array
    {
        return DB::transaction(function() use($company,$actor,$year,$end,$id) {
            [$row,$p,$r]=$this->load($company,$actor,$year,$end,$id);
            $this->require($row->status==='approved' && $row->approver_id!==null &&
                (int)$row->approver_id!==(int)$row->claimant_id &&
                $this->auditExists($company,(int)$row->approver_id,'synthetic_travel.approved',$row->reference,$row->snapshot));
            $ref=$row->reference.'-CLAIM';
            $matches=DB::table('journals')->where('company_id',$company)->where('document_ref',$ref)->limit(2)->get();
            $this->require($matches->count()<=1);
            $idJ=null;
            if ($matches->count()===1) {
                $j=array_column($r['journalHistory'],null,'journalId')[(int)$matches[0]->id]??null;
                $this->require($j!==null && $j['sourceStatus']==='posted' && $j['reversalOfId']===null &&
                    $j['postingDate']>=$p['input']['end'] && count($j['lines'])===count($p['lines']));
                $actual=[];
                foreach ($j['lines'] as $l) {
                    $this->clean($l);$this->require(!isset($actual[$l['accountId']]));
                    $actual[$l['accountId']]=$this->line($l['accountId'],$l['debitCents']-$l['creditCents']);
                }
                foreach ($p['lines'] as $l) $this->require(($actual[$l['accountId']]??null)===$l);
                $idJ=$j['journalId'];
            }
            $body=['claimId'=>$id,'companyId'=>$company,'status'=>$idJ===null?'awaiting_journal':'journal_matched',
                'journalId'=>$idJ,'claimSnapshot'=>$row->snapshot,'ledgerSnapshot'=>$r['snapshot'],
                'payableCents'=>$p['payableCents'],'refundDueCents'=>$p['refundDueCents'],'syntheticOnly'=>true,
                'postingAllowed'=>false,'paymentAllowed'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }
}
