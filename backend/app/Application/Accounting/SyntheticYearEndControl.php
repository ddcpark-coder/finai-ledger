<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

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

    private function control(int $company,int $actor,int $sourceId,int $targetId,int $retainedId,?int $openingId): array
    {
        $this->require(app()->environment('local','testing') && config('finai.synthetic_ledger_reports_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:' && $sourceId!==$targetId);
        return DB::transaction(function() use($company,$actor,$sourceId,$targetId,$retainedId,$openingId) {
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
            // Do not silently drop subledger balances or analytical dimensions. This slice is GL-only.
            $this->require(!DB::table('open_items')->where('company_id',$company)->exists());
            $accounts=[];
            foreach ($r['trialBalance'] as $a) $accounts[$a['accountId']]=$a;
            $retained=$accounts[$retainedId]??null;
            $this->require($retained!==null && $retained['group']==='equity' && $retained['type']==='synthetic_equity');
            $raw=DB::table('accounts')->where('company_id',$company)->get()->keyBy('id');
            foreach ($r['journalHistory'] as $journal) {
                $this->require(!str_starts_with($journal['number'],'SYN-GL-REV-') || $journal['reversalOfId']!==null);
                // Reject the explicit QA closing marker; this contract expects pre-closing nominal balances.
                $this->require(!DB::table('journals')->where('id',$journal['journalId'])
                    ->where('document_ref','like','SYN-GL-CLOSE-%')->exists());
                foreach ($journal['lines'] as $l) {
                    $this->require($l['partnerId']===null && $l['counterpartyRef']===null && $l['openItemRef']===null &&
                        $l['costCenterId']===null && $l['taxCodeId']===null);
                }
            }
            $closing=[];$opening=[];$profit=0;
            foreach ($accounts as $id=>$a) {
                $net=$a['closingDebitCents']-$a['closingCreditCents'];
                if ($net===0 && $id!==$retainedId) continue;
                $this->require($raw[$id]->active && $raw[$id]->postable && !$raw[$id]->requires_open_item);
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

    public function verifyOpening(int $company,int $actor,int $sourceId,int $targetId,int $retainedId,int $openingId,string $expected): array
    {
        $r=$this->control($company,$actor,$sourceId,$targetId,$retainedId,$openingId);
        $this->require(hash_equals($r['plan']['snapshot'],$expected));
        return $r;
    }
}
