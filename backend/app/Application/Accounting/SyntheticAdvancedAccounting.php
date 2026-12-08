<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Internal bounded QA controls; never writes a journal or a financial record. */
final class SyntheticAdvancedAccounting
{
    public function __construct(private readonly SyntheticLedgerReports $reports) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic advanced accounting evidence.');
    }

    private function date(string $s): \DateTimeImmutable
    {
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return new \DateTimeImmutable($s,new \DateTimeZone('UTC'));
    }

    private function center(int $company,int $id): array
    {
        $c=DB::table('cost_centers')->where('company_id',$company)->where('id',$id)->where('active',true)->first();
        $this->require($c!==null && (bool)preg_match('/^SYN-CC-([1-9][0-9]{0,8})$/D',$c->code,$m) &&
            $c->name==='Synthetic cost center '.$m[1]);
        return ['costCenterId'=>$id,'code'=>$c->code,'name'=>$c->name];
    }

    /** Exact period and YTD P&L by cost center, including unassigned nominal lines. */
    public function costCenters(int $company,int $actor,int $year,string $start,string $end): array
    {
        return DB::transaction(function() use($company,$actor,$year,$start,$end) {
            $r=$this->reports->preview($company,$actor,$year,$start,$end);
            $ytd=$this->reports->preview($company,$actor,$year,$r['fiscalYearStart'],$end);
            $this->require($r['allYearEvidenceSnapshot']===$ytd['allYearEvidenceSnapshot']);
            $accounts=array_column($r['trialBalance'],null,'accountId');
            $groups=[];$trace=[];
            foreach ($ytd['journalHistory'] as $j) foreach ($j['lines'] as $l) {
                $group=$accounts[$l['accountId']]['group'];
                if (!in_array($group,['revenue','expense'],true)) continue;
                $id=$l['costCenterId'];$key=$id===null?'unassigned':'cc:'.$id;
                if (!isset($groups[$key])) {
                    $identity=$id===null?['costCenterId'=>null,'code'=>'UNASSIGNED','name'=>'Unassigned']:$this->center($company,$id);
                    $groups[$key]=$identity+['periodRevenueCents'=>0,'periodExpenseCents'=>0,
                        'yearToDateRevenueCents'=>0,'yearToDateExpenseCents'=>0];
                }
                $part=$group==='revenue'?'RevenueCents':'ExpenseCents';
                $amount=$group==='revenue'?$l['creditCents']-$l['debitCents']:$l['debitCents']-$l['creditCents'];
                $groups[$key]['yearToDate'.$part]+=$amount;
                if ($j['postingDate']>=$start) $groups[$key]['period'.$part]+=$amount;
                $trace[]=['journalId'=>$j['journalId'],'entryId'=>$l['entryId'],'accountId'=>$l['accountId'],
                    'postingDate'=>$j['postingDate'],'costCenterId'=>$id,'group'=>$group,'amountCents'=>$amount];
            }
            ksort($groups);$totals=[];
            foreach ($groups as &$g) {
                $g['periodProfitCents']=$g['periodRevenueCents']-$g['periodExpenseCents'];
                $g['yearToDateProfitCents']=$g['yearToDateRevenueCents']-$g['yearToDateExpenseCents'];
            }
            unset($g);
            foreach (['periodRevenueCents','periodExpenseCents','periodProfitCents','yearToDateRevenueCents',
                'yearToDateExpenseCents','yearToDateProfitCents'] as $field) {
                $totals[$field]=array_sum(array_column($groups,$field));
                $this->require($totals[$field]===$r['incomeControl'][$field]);
            }
            $body=['companyId'=>$company,'fiscalYearId'=>$year,'start'=>$start,'end'=>$end,'groups'=>array_values($groups),
                'totals'=>$totals,'trace'=>$trace,'ledgerSnapshot'=>$r['snapshot'],'yearToDateSnapshot'=>$ytd['snapshot'],
                'syntheticOnly'=>true,'postingAllowed'=>false,'officialStatements'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    /**
     * A prepaid expense (asset) or deferred revenue (liability) already booked against bank.
     * Recognize over inclusive service days within one fiscal year; no actual posting.
     */
    public function accrual(int $company,int $actor,int $year,int $sourceEntry,int $nominalAccount,
        string $serviceStart,string $serviceEnd,?int $costCenter=null): array
    {
        $start=$this->date($serviceStart);$end=$this->date($serviceEnd);
        $days=(int)$start->diff($end)->format('%r%a')+1;
        $this->require($days>=1 && $days<=366);
        return DB::transaction(function() use($company,$actor,$year,$sourceEntry,$nominalAccount,$serviceStart,$serviceEnd,$costCenter,$start,$end,$days) {
            // Gate and authorize before any source-specific lookup.
            $r=$this->reports->preview($company,$actor,$year,$serviceStart,$serviceEnd);
            $full=$this->reports->preview($company,$actor,$year,$r['fiscalYearStart'],$serviceEnd);
            $this->require($r['allYearEvidenceSnapshot']===$full['allYearEvidenceSnapshot']);
            $accounts=array_column($r['trialBalance'],null,'accountId');
            $journal=null;$line=null;
            foreach ($full['journalHistory'] as $j) foreach ($j['lines'] as $l) {
                if ($l['entryId']!==$sourceEntry) continue;
                $this->require($line===null);$line=$l;$journal=$j;
            }
            $this->require($line!==null && $journal['sourceStatus']==='posted' && $journal['reversalOfId']===null &&
                $journal['postingDate']<=$serviceStart && count($journal['lines'])===2);
            $source=DB::table('journals')->where('company_id',$company)->where('id',$journal['journalId'])->first();
            $this->require($source!==null && $source->document_ref==='SYN-ACCRUAL-'.$sourceEntry &&
                $source->description==='Synthetic isolated ledger journal');
            // No second proposal is issued once a linked recognition journal exists, including drafts.
            $this->require(!DB::table('journals')->where('company_id',$company)
                ->where('document_ref','like','SYN-ACCRUAL-REC-'.$sourceEntry.'-%')->exists());
            $a=$accounts[$line['accountId']];$n=$accounts[$nominalAccount]??null;
            $this->require($n!==null);
            $prepaid=$a['type']==='synthetic_asset';
            $this->require(($prepaid && $n['type']==='synthetic_expense' && $line['debitCents']>0 && $line['creditCents']===0) ||
                ($a['type']==='synthetic_liability' && $n['type']==='synthetic_revenue' && $line['creditCents']>0 && $line['debitCents']===0));
            $amount=$line['debitCents']+$line['creditCents'];
            $offset=array_values(array_filter($journal['lines'],fn($l)=>$l['entryId']!==$sourceEntry))[0];
            $this->require($accounts[$offset['accountId']]['type']==='synthetic_bank' &&
                $offset['debitCents']===$line['creditCents'] && $offset['creditCents']===$line['debitCents']);
            foreach ($journal['lines'] as $l)
                $this->require($l['partnerId']===null && $l['counterpartyRef']===null && $l['openItemRef']===null &&
                    $l['taxCodeId']===null && $l['costCenterId']===null);
            foreach ([$a['accountId'],$n['accountId']] as $id)
                $this->require(DB::table('accounts')->where('company_id',$company)->where('id',$id)
                    ->where('active',true)->where('postable',true)->where('requires_open_item',false)->exists());
            // Require a dedicated deferred balance account, not an ambiguous balance shared by other transactions.
            $this->require(DB::table('journal_entries as e')->join('journals as j','j.id','=','e.journal_id')
                ->where('j.company_id',$company)->where('j.fiscal_year_id',$year)->where('e.account_id',$a['accountId'])
                ->where('e.id','!=',$sourceEntry)->count()===0);
            $cc=$costCenter===null?null:$this->center($company,$costCenter);
            $periods=DB::table('accounting_periods')->where('fiscal_year_id',$year)
                ->where('starts_on','<=',$serviceEnd)->where('ends_on','>=',$serviceStart)->orderBy('starts_on')->get();
            $rows=[];$elapsed=0;$allocated=0;
            foreach ($periods as $p) {
                $from=max($serviceStart,$p->starts_on);$to=min($serviceEnd,$p->ends_on);
                $partDays=(int)$this->date($from)->diff($this->date($to))->format('%r%a')+1;
                $this->require($partDays>0);
                $elapsed+=$partDays;
                // Cumulative half-up allocation gives exact total, without repeated rounding drift.
                $cumulative=intdiv($amount*$elapsed+intdiv($days,2),$days);
                $part=$cumulative-$allocated;$allocated=$cumulative;
                $rows[]=['periodId'=>(int)$p->id,'serviceFrom'=>$from,'serviceTo'=>$to,'recognitionDate'=>$to,
                    'days'=>$partDays,'amountCents'=>$part,'remainingCents'=>$amount-$allocated,
                    'periodOpen'=>$p->status==='open','reference'=>'SYN-ACCRUAL-REC-'.$sourceEntry.'-'.$p->id,
                    'lines'=>$part===0?[]:[
                        ['accountId'=>$a['accountId'],'debitCents'=>$prepaid?0:$part,'creditCents'=>$prepaid?$part:0,'costCenterId'=>null],
                        ['accountId'=>$n['accountId'],'debitCents'=>$prepaid?$part:0,'creditCents'=>$prepaid?0:$part,'costCenterId'=>$costCenter],
                    ]];
            }
            $this->require($elapsed===$days && $allocated===$amount);
            $body=['companyId'=>$company,'actorId'=>$actor,'fiscalYearId'=>$year,'sourceEntryId'=>$sourceEntry,
                'sourceJournalId'=>$journal['journalId'],'sourceReportSnapshot'=>$full['snapshot'],
                'kind'=>$prepaid?'prepaid_expense':'deferred_revenue','costCenter'=>$cc,
                'serviceStart'=>$serviceStart,'serviceEnd'=>$serviceEnd,'days'=>$days,'amountCents'=>$amount,
                'schedule'=>$rows,'syntheticOnly'=>true,'postingAllowed'=>false,'officialStatements'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }
}
