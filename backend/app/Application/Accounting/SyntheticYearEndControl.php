<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\BalanceCalculator;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only, simple synthetic GL control. Does not close, post or migrate balances. */
final class SyntheticYearEndControl
{
    public function __construct(private readonly SyntheticLedgerReports $reports) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic year-end evidence.');
    }

    private function line(array $a,int $net): array
    {
        return ['accountId'=>$a['accountId'],'code'=>$a['code'],'group'=>$a['group'],
            'debitCents'=>max(0,$net),'creditCents'=>max(0,-$net)];
    }

    private function balance(array $lines): array
    {
        $d=array_sum(array_column($lines,'debitCents'));$c=array_sum(array_column($lines,'creditCents'));
        $this->require($d===$c);
        return ['debitCents'=>$d,'creditCents'=>$c];
    }

    /** Unsettled, original full-value items only. No allocations or new subledger writes. */
    private function subledger(int $company,int $actor,array $r,array $accounts,object $raw,bool $settled): array
    {
        if ($settled) $this->require(Schema::hasTable('qa_open_item_allocations') && Schema::hasTable('qa_open_item_reversals'));
        if (!$settled) foreach (['qa_open_item_allocations','qa_open_item_reversals'] as $table)
            if (Schema::hasTable($table))
                $this->require(!DB::table($table)->where('company_id',$company)->exists());
        $entries=[];$payments=[];
        foreach ($r['journalHistory'] as $j) foreach ($j['lines'] as $l) {
            $id=$l['accountId'];
            if (!$raw[$id]->requires_open_item) continue;
            if ($settled && str_starts_with($j['number'],'SYN-PAY-')) {
                $this->require(in_array($accounts[$id]['type'],['synthetic_receivable','synthetic_payable'],true) &&
                    $j['sourceStatus']==='posted' && $j['reversalOfId']===null && $l['partnerId']!==null &&
                    $l['openItemRef']===null && is_string($l['counterpartyRef']) &&
                    (bool)preg_match('/^SYN-PART-[1-9][0-9]{0,11}$/D',$l['counterpartyRef']));
                $offset=array_values(array_filter($j['lines'],fn($x)=>$x['entryId']!==$l['entryId']));
                $this->require(count($offset)===1 && $accounts[$offset[0]['accountId']]['type']==='synthetic_bank' &&
                    $offset[0]['debitCents']===$l['creditCents'] && $offset[0]['creditCents']===$l['debitCents']);
                $payments[$l['entryId']]=$l;continue;
            }
            $this->require(in_array($accounts[$id]['type'],['synthetic_receivable','synthetic_payable'],true) &&
                $j['sourceStatus']==='posted' && $j['reversalOfId']===null && $l['partnerId']!==null &&
                is_string($l['counterpartyRef']) && (bool)preg_match('/^SYN-PART-[1-9][0-9]{0,11}$/D',$l['counterpartyRef']) &&
                is_string($l['openItemRef']) && (bool)preg_match('/^SYN-OI-[1-9][0-9]{0,11}$/D',$l['openItemRef']));
            $entries[$l['entryId']]=$l+['postingDate'=>$j['postingDate'],'journalId'=>$j['journalId']];
        }
        $items=DB::table('open_items')->where('company_id',$company)->orderBy('id')->limit(101)->get();
        $this->require($items->count()<=100 && $items->count()===count($entries));
        $settlement=$settled?app(SyntheticOpenItemSettlement::class)->yearEndEvidence($company,$actor,
            $items->pluck('id')->map(fn($id)=>(int)$id)->all(),array_keys($payments),$r['start'],$r['end']):null;
        $rows=[];$totals=[];$seen=[];$parties=[];
        foreach ($items as $item) {
            $entry=(int)$item->source_journal_entry_id;$l=$entries[$entry]??null;
            $this->require($l!==null && !isset($seen[$entry]) &&
                DB::table('open_items')->where('source_journal_entry_id',$entry)->count()===1 &&
                $item->status==='open' && $item->currency==='EUR' && $item->partner_id!==null &&
                (int)$item->partner_id===$l['partnerId'] && (int)$item->account_id===$l['accountId'] &&
                $item->counterparty_ref===$l['counterpartyRef'] && $item->reference===$l['openItemRef']);
            $partner=DB::table('partners')->where('id',$item->partner_id)->where('company_id',$company)->first();
            $this->require($partner!==null && $partner->status==='active' && $partner->currency==='EUR' &&
                $partner->country_code==='SI' && $partner->vat_id===null && $partner->tax_number===null &&
                $partner->registration_number===null &&
                $partner->name==='Synthetic VAT partner '.substr($item->counterparty_ref,9));
            $due=$item->due_date;
            $this->require(is_string($due) && (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$due) &&
                checkdate((int)substr($due,5,2),(int)substr($due,8,2),(int)substr($due,0,4)) && $due>=$l['postingDate']);
            foreach ([$item->original_amount,$item->open_amount] as $v)
                $this->require((bool)preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',(string)$v));
            $amount=BalanceCalculator::toCents($item->original_amount);
            $receivable=$accounts[$l['accountId']]['type']==='synthetic_receivable';
            $net=$l['debitCents']-$l['creditCents'];
            $this->require($amount>0 && $amount===BalanceCalculator::toCents($item->open_amount) &&
                $net===($receivable?$amount:-$amount));
            $seen[$entry]=true;$id=$l['accountId'];
            $this->require(!isset($parties[$item->counterparty_ref]) || $parties[$item->counterparty_ref]===$l['partnerId']);
            $parties[$item->counterparty_ref]=$l['partnerId'];
            $remaining=$settled?$settlement['remainingByItem'][(int)$item->id]:$amount;
            $net=$receivable?$remaining:-$remaining;
            $totals[$id]=($totals[$id]??0)+$net;
            $rows[]=['openItemId'=>(int)$item->id,'sourceEntryId'=>$entry,'sourceJournalId'=>$l['journalId'],
                'accountId'=>$id,'accountCode'=>$accounts[$id]['code'],'partnerId'=>$l['partnerId'],
                'counterpartyRef'=>$item->counterparty_ref,'reference'=>$item->reference,
                'sourcePostingDate'=>$l['postingDate'],'dueDate'=>$due,'direction'=>$receivable?'receivable':'payable',
                'openCents'=>$remaining,'netCents'=>$net];
            if ($settled) $rows[count($rows)-1]+=['originalCents'=>$amount,'settledCents'=>$amount-$remaining,
                'status'=>$remaining===0?'closed':($remaining===$amount?'open':'partial')];
        }
        foreach ($payments as $l) $this->require(($parties[$l['counterpartyRef']]??null)===$l['partnerId']);
        foreach ($accounts as $id=>$a) if ($raw[$id]->requires_open_item)
            $this->require(($totals[$id]??0)===$a['closingDebitCents']-$a['closingCreditCents']);
        ksort($totals,SORT_NUMERIC);
        return ['items'=>$rows,'netByAccount'=>$totals,'receivableCents'=>array_sum(array_column(array_filter($rows,
            fn($x)=>$x['direction']==='receivable'),'openCents')),
            'payableCents'=>array_sum(array_column(array_filter($rows,fn($x)=>$x['direction']==='payable'),'openCents')),
            'existingItemIdsRetained'=>true,'createsNewItems'=>false,'unsettledOnly'=>!$settled]
            +($settled?['settlementEvidence'=>$settlement]:[]);
    }

    private function control(int $company,int $actor,int $sourceId,int $targetId,int $retainedId,?int $openingId,bool $withItems=false,bool $settled=false): array
    {
        $this->require(app()->environment('local','testing') && config('finai.synthetic_ledger_reports_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:' && $sourceId!==$targetId);
        return DB::transaction(function() use($company,$actor,$sourceId,$targetId,$retainedId,$openingId,$withItems,$settled) {
            $source=DB::table('fiscal_years')->where('company_id',$company)->where('id',$sourceId)->first();
            $target=DB::table('fiscal_years')->where('company_id',$company)->where('id',$targetId)->first();
            $this->require($source!==null && $target!==null && in_array($source->status,['open','closed'],true) &&
                $target->status==='open' && (int)$target->year===(int)$source->year+1);
            // The existing report independently authorizes, validates the source calendar and all journal evidence.
            $r=$this->reports->preview($company,$actor,$sourceId,$source->starts_on,$source->ends_on);
            $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
                ->join('roles as role','role.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','role.id')
                ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
                ->whereNotNull('u.email_verified_at')->where('p.key','ledger.close_period')
                ->where(fn($q)=>$q->whereNotIn('role.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
            $this->require($r['excludedDrafts']===0 &&
                !DB::table('accounting_periods')->where('fiscal_year_id',$sourceId)->where('status','!=','closed')->exists());
            $next=(new \DateTimeImmutable($source->ends_on))->modify('+1 day')->format('Y-m-d');
            $this->require($target->starts_on===$next);
            $this->require(!DB::table('fiscal_years')->where('company_id',$company)->whereNotIn('id',[$sourceId,$targetId])
                ->where('starts_on','<=',$target->ends_on)->where('ends_on','>=',$source->starts_on)->exists());
            $targetReport=$this->reports->preview($company,$actor,$targetId,$target->starts_on,$target->ends_on);
            $this->require($targetReport['excludedDrafts']===0);
            $first=DB::table('accounting_periods')->where('fiscal_year_id',$targetId)->orderBy('starts_on')->first();
            $this->require($first!==null && $first->starts_on===$next && $first->status==='open');
            $this->require(!DB::table('accounting_periods')->where('fiscal_year_id',$targetId)->where('status','!=','open')->exists());
            if (!$withItems) $this->require(!DB::table('open_items')->where('company_id',$company)->exists());
            $accounts=[];
            foreach ($r['trialBalance'] as $a) $accounts[$a['accountId']]=$a;
            $retained=$accounts[$retainedId]??null;
            $this->require($retained!==null && $retained['group']==='equity' && $retained['type']==='synthetic_equity');
            $raw=DB::table('accounts')->where('company_id',$company)->get()->keyBy('id');
            $subledger=$withItems?$this->subledger($company,$actor,$r,$accounts,$raw,$settled):null;
            foreach ($r['journalHistory'] as $journal) {
                $this->require(!str_starts_with($journal['number'],'SYN-GL-REV-') || $journal['reversalOfId']!==null);
                // Reject the explicit QA closing marker; this contract expects pre-closing nominal balances.
                $this->require(!DB::table('journals')->where('id',$journal['journalId'])
                    ->where('document_ref','like','SYN-GL-CLOSE-%')->exists());
                foreach ($journal['lines'] as $l) {
                    $itemLine=$withItems && $raw[$l['accountId']]->requires_open_item;
                    $this->require(($itemLine || ($l['partnerId']===null && $l['counterpartyRef']===null && $l['openItemRef']===null)) &&
                        $l['costCenterId']===null && $l['taxCodeId']===null);
                }
            }
            $closing=[];$opening=[];$profit=0;
            foreach ($accounts as $id=>$a) {
                $net=$a['closingDebitCents']-$a['closingCreditCents'];
                if ($net===0 && $id!==$retainedId) continue;
                $this->require($raw[$id]->active && $raw[$id]->postable &&
                    (!$raw[$id]->requires_open_item || ($withItems && isset($subledger['netByAccount'][$id]) &&
                        $subledger['netByAccount'][$id]===$net)));
                if (in_array($a['group'],['revenue','expense'],true)) {
                    $closing[]=$this->line($a,-$net);$profit-=$net;
                } else {
                    if ($id!==$retainedId && $net!==0) $opening[]=$this->line($a,$net);
                }
            }
            $this->require($profit===$r['incomeControl']['yearToDateProfitCents']);
            if ($profit!==0) $closing[]=$this->line($retained,-$profit);
            $retainedNet=$retained['closingDebitCents']-$retained['closingCreditCents']-$profit;
            if ($retainedNet!==0) $opening[]=$this->line($retained,$retainedNet);
            foreach (['closing','opening'] as $name) {
                if ($name==='closing') usort($closing,fn($a,$b)=>strcmp($a['code'],$b['code']));
                else usort($opening,fn($a,$b)=>strcmp($a['code'],$b['code']));
            }
            $closeTotals=$this->balance($closing);$openTotals=$this->balance($opening);
            $this->require(count($closing)<=100 && count($opening)<=100);
            $body=['companyId'=>$company,'actorId'=>$actor,'sourceYearId'=>$sourceId,'targetYearId'=>$targetId,
                'sourceStatus'=>$source->status,'closingDate'=>$source->ends_on,'openingDate'=>$next,
                'targetPeriodId'=>(int)$first->id,'targetYearEnd'=>$target->ends_on,
                'targetCalendarSnapshot'=>hash('sha256',json_encode(DB::table('accounting_periods')
                    ->where('fiscal_year_id',$targetId)->orderBy('starts_on')->get(['id','starts_on','ends_on','status']),JSON_THROW_ON_ERROR)),
                'retainedAccountId'=>$retainedId,'sourceReportSnapshot'=>$r['snapshot'],
                'profitCents'=>$profit,'closingLines'=>$closing,'closingTotals'=>$closeTotals,
                'openingLines'=>$opening,'openingTotals'=>$openTotals,
                'syntheticOnly'=>true,'reviewOnly'=>true,'postingAllowed'=>false,'yearCloseAllowed'=>false,
                'subledgerCarryForwardSupported'=>false,'officialStatements'=>false];
            if ($withItems) {
                $body['subledgerCarryForwardSupported']=true;
                $body['subledger']=$subledger;
            }
            $plan=$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
            if ($openingId===null) {
                $this->require($targetReport['journalHistory']===[]);
                return $plan;
            }
            // Verify an independently supplied, already-posted QA opening. Never create it here.
            $this->require($source->status==='closed' && count($opening)>=2 && count($targetReport['journalHistory'])===1);
            $actual=$targetReport['journalHistory'][0];
            $j=DB::table('journals')->where('company_id',$company)->where('id',$openingId)->first();
            $this->require($j!==null && $actual['journalId']===$openingId && $actual['postingDate']===$next &&
                $actual['periodId']===(int)$first->id && $actual['sourceStatus']==='posted' && $actual['reversalOfId']===null &&
                $j->document_ref==='SYN-GL-OPEN-'.$sourceId && $j->description==='Synthetic isolated ledger journal' &&
                count($actual['lines'])===count($opening));
            $seen=[];
            foreach ($actual['lines'] as $l) {
                $id=$l['accountId'];$this->require(!isset($seen[$id]) && $l['partnerId']===null &&
                    $l['counterpartyRef']===null && $l['openItemRef']===null && $l['costCenterId']===null && $l['taxCodeId']===null);
                $seen[$id]=['accountId'=>$id,'code'=>$l['accountCode'],'group'=>$accounts[$id]['group'],
                    'debitCents'=>$l['debitCents'],'creditCents'=>$l['creditCents']];
            }
            $actualLines=array_values($seen);usort($actualLines,fn($a,$b)=>strcmp($a['code'],$b['code']));
            $this->require($actualLines===$opening && $actual['debitCents']===$openTotals['debitCents'] &&
                $actual['creditCents']===$openTotals['creditCents']);
            return ['plan'=>$plan,'openingJournalId'=>$openingId,'targetReportSnapshot'=>$targetReport['snapshot'],
                'fixtureOpeningMatched'=>true,'syntheticOnly'=>true,'postingAllowed'=>false,'yearCloseAllowed'=>false];
        });
    }

    public function preview(int $company,int $actor,int $sourceId,int $targetId,int $retainedId): array
    {
        return $this->control($company,$actor,$sourceId,$targetId,$retainedId,null);
    }

    public function previewWithSettlements(int $company,int $actor,int $sourceId,int $targetId,int $retainedId): array
    {
        return $this->control($company,$actor,$sourceId,$targetId,$retainedId,null,true,true);
    }

    public function verifyOpeningWithSettlements(int $company,int $actor,int $sourceId,int $targetId,int $retainedId,int $openingId,string $expected): array
    {
        $r=$this->control($company,$actor,$sourceId,$targetId,$retainedId,$openingId,true,true);
        $this->require(hash_equals($r['plan']['snapshot'],$expected));
        return $r+['fixtureSubledgerMatched'=>true];
    }

    public function previewWithOpenItems(int $company,int $actor,int $sourceId,int $targetId,int $retainedId): array
    {
        return $this->control($company,$actor,$sourceId,$targetId,$retainedId,null,true);
    }

    public function verifyOpeningWithOpenItems(int $company,int $actor,int $sourceId,int $targetId,int $retainedId,int $openingId,string $expected): array
    {
        $r=$this->control($company,$actor,$sourceId,$targetId,$retainedId,$openingId,true);
        $this->require(hash_equals($r['plan']['snapshot'],$expected));
        return $r+['fixtureSubledgerMatched'=>true];
    }

    public function verifyOpening(int $company,int $actor,int $sourceId,int $targetId,int $retainedId,int $openingId,string $expected): array
    {
        $r=$this->control($company,$actor,$sourceId,$targetId,$retainedId,$openingId);
        $this->require(hash_equals($r['plan']['snapshot'],$expected));
        return $r;
    }
}
