<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\BalanceCalculator;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Bounded QA report over current posted evidence and effective posting dates, not a statutory report. */
final class SyntheticLedgerReports
{
    private const GROUPS=[
        'synthetic_bank'=>'asset','synthetic_cash'=>'asset','synthetic_receivable'=>'asset','synthetic_vat_input'=>'asset',
        'synthetic_asset'=>'asset','synthetic_inventory'=>'asset','synthetic_wip'=>'asset',
        'synthetic_payable'=>'liability','synthetic_vat_output'=>'liability','synthetic_liability'=>'liability',
        'synthetic_equity'=>'equity','synthetic_revenue'=>'revenue','synthetic_expense'=>'expense',
    ];

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic ledger report evidence.');
    }

    private function date(mixed $v): string
    {
        $this->require(is_string($v) && (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$v) &&
            checkdate((int)substr($v,5,2),(int)substr($v,8,2),(int)substr($v,0,4)));
        return $v;
    }

    private function money(mixed $v): int
    {
        $this->require($v!==null && (bool)preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D',(string)$v));
        return BalanceCalculator::toCents($v);
    }

    private function gate(): void
    {
        $this->require(app()->environment('local','testing') && config('finai.synthetic_ledger_reports_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:');
    }

    private function authorize(int $company,int $actor): void
    {
        $c=DB::table('companies')->where('id',$company)->where('active',true)->first();
        $this->require($c!==null && $c->tax_number===null && $c->country_code==='SI' &&
            (bool)preg_match('/^Synthetic (?:ledger report [1-9][0-9]{0,11}|VAT [A-Za-z0-9 -]{1,60})$/D',$c->name));
        $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
            ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
            ->whereNotNull('u.email_verified_at')->where('p.key','ledger.read')
            ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
    }

    private function account(object $a): array
    {
        $this->require((bool)preg_match('/^[0-9]{3,8}$/D',$a->code) && $a->name==='Synthetic account '.$a->code &&
            isset(self::GROUPS[$a->type]));
        return ['accountId'=>(int)$a->id,'code'=>$a->code,'name'=>$a->name,'type'=>$a->type,'group'=>self::GROUPS[$a->type],
            'openingDebitCents'=>0,'openingCreditCents'=>0,'periodDebitCents'=>0,'periodCreditCents'=>0,
            'closingDebitCents'=>0,'closingCreditCents'=>0];
    }

    private function journal(int $company,object $j,array $accounts,array $periods,array $productionProofs): array
    {
        $date=$this->date($j->posting_date);$p=$periods[(int)$j->accounting_period_id]??null;
        $this->require($p!==null && $date>=$p->starts_on && $date<=$p->ends_on &&
            $j->posted_by!==null && $j->posted_at!==null &&
            (((bool)preg_match('/^SYN-(?:GL-J|VAT-J|GL-REV)-[1-9][0-9]{0,11}$/D',$j->number) &&
            in_array($j->description,['Synthetic isolated ledger journal','Synthetic isolated VAT journal',
                'STORNO: Synthetic isolated ledger journal','STORNO: Synthetic isolated VAT journal'],true)) ||
            ((bool)preg_match('/^SYN-(?:INV|PAY)-[1-9][0-9]{0,11}$/D',$j->number) &&
                $j->description==='Synthetic isolated journal' && $j->status==='posted' && $j->reversal_of_id===null) ||
            (isset($productionProofs[(int)$j->id]) && $j->status==='posted' && $j->reversal_of_id===null &&
                (($j->description==='Synthetic production cost journal' &&
                    preg_match('/^SYN-PROD-[0-9]{1,12}-[1-9][0-9]{0,2}$/D',$j->number)===1) ||
                 ($j->description==='Synthetic production compensation journal' &&
                    preg_match('/^SYN-PROD-COMP-[0-9]{1,12}$/D',$j->number)===1)))));
        $raw=DB::table('journal_entries')->where('journal_id',$j->id)->orderBy('line_no')->limit(101)->get();
        $this->require($raw->count()>=2 && $raw->count()<=100);
        foreach ($raw as $l) {$this->money($l->debit);$this->money($l->credit);}
        $entries=isset($productionProofs[(int)$j->id])?
            LedgerPostingGuard::historicalProductionEntries($company,(int)$j->id):
            LedgerPostingGuard::journalEntries($company,(int)$j->id);
        $this->require(count($entries)===$raw->count());
        $lines=[];$debit=0;$credit=0;$seen=[];
        foreach ($entries as $l) {
            $id=(int)$l->account_id;$no=(int)$l->line_no;
            $this->require(isset($accounts[$id]) && $no>0 && !isset($seen[$no]));
            $seen[$no]=true;$d=$this->money($l->debit);$c=$this->money($l->credit);
            $partner=$l->partner_id??null;
            if ($partner!==null) {
                $party=DB::table('partners')->where('id',$partner)->where('company_id',$company)->first();
                $this->require($party!==null && (bool)preg_match('/^Synthetic VAT partner [0-9]{1,12}$/D',$party->name) &&
                    $party->tax_number===null && $party->registration_number===null &&
                    ($party->vat_id===null || (bool)preg_match('/^[A-Z]{2}-SYN-[1-9][0-9]{0,11}$/D',$party->vat_id)));
            }
            $debit+=$d;$credit+=$c;
            $lines[]=['lineNo'=>$no,'entryId'=>(int)$l->id,'accountId'=>$id,'accountCode'=>$accounts[$id]['code'],
                'costCenterId'=>$l->cost_center_id===null?null:(int)$l->cost_center_id,
                'taxCodeId'=>$l->tax_code_id===null?null:(int)$l->tax_code_id,
                'partnerId'=>$partner===null?null:(int)$partner,'counterpartyRef'=>$l->counterparty_ref,
                'openItemRef'=>$l->open_item_ref,'debitCents'=>$d,'creditCents'=>$c];
        }
        $this->require($debit===$credit);
        return ['journalId'=>(int)$j->id,'number'=>$j->number,'postingDate'=>$date,'periodId'=>(int)$j->accounting_period_id,
            'sourceStatus'=>$j->status,'reversalOfId'=>$j->reversal_of_id===null?null:(int)$j->reversal_of_id,
            'debitCents'=>$debit,'creditCents'=>$credit,'lines'=>$lines];
    }

    private function verifyReversals(array $journals): void
    {
        $pairs=[];
        foreach ($journals as $id=>$j) {
            $original=$j['reversalOfId'];
            if ($original===null) continue;
            $o=$journals[$original]??null;
            $this->require($o!==null && $o['reversalOfId']===null && $o['sourceStatus']==='reversed' &&
                $j['sourceStatus']==='posted' && $j['postingDate']>=$o['postingDate'] &&
                !isset($pairs[$original]) && count($j['lines'])===count($o['lines']));
            foreach ($j['lines'] as $i=>$line) {
                $old=$o['lines'][$i];
                foreach (['lineNo','accountId','costCenterId','taxCodeId','partnerId','counterpartyRef','openItemRef'] as $field)
                    $this->require($line[$field]===$old[$field]);
                $this->require($line['debitCents']===$old['creditCents'] && $line['creditCents']===$old['debitCents']);
            }
            $pairs[$original]=$id;
        }
        foreach ($journals as $id=>$j) $this->require(($j['sourceStatus']==='reversed')===isset($pairs[$id]));
    }

    private function split(array &$a,string $prefix,int $net): void
    {
        $a[$prefix.'DebitCents']=max(0,$net);$a[$prefix.'CreditCents']=max(0,-$net);
    }

    public function preview(int $company,int $actor,int $yearId,string $start,string $end): array
    {
        $this->gate();$this->date($start);$this->date($end);$this->require($start<=$end);
        return DB::transaction(function() use($company,$actor,$yearId,$start,$end) {
            $this->authorize($company,$actor);
            $year=DB::table('fiscal_years')->where('company_id',$company)->where('id',$yearId)->first();
            $this->require($year!==null && $this->date($year->starts_on)<=$start && $this->date($year->ends_on)>=$end &&
                $year->starts_on<=$year->ends_on && in_array($year->status,['open','closed'],true));
            $ps=DB::table('accounting_periods')->where('fiscal_year_id',$yearId)->orderBy('starts_on')->limit(37)->get();
            $this->require($ps->count()>=1 && $ps->count()<=36);
            $periods=[];$next=$year->starts_on;
            foreach ($ps as $p) {
                $this->require($this->date($p->starts_on)===$next && $this->date($p->ends_on)>=$p->starts_on &&
                    $p->ends_on<=$year->ends_on && in_array($p->status,['open','closed','locked'],true));
                if ($p->status==='locked') LedgerPostingGuard::historicalPeriod($company,$yearId,(int)$p->id);
                $next=(new \DateTimeImmutable($p->ends_on))->modify('+1 day')->format('Y-m-d');$periods[(int)$p->id]=$p;
            }
            $this->require($ps->last()->ends_on===$year->ends_on);
            $as=DB::table('accounts')->where('company_id',$company)->orderBy('code')->limit(501)->get();
            $this->require($as->count()<=500);$accounts=[];
            foreach ($as as $a) $accounts[(int)$a->id]=$this->account($a);
            // Detect conflicting year assignments; inspect every finalized journal in the selected fiscal year.
            $js=DB::table('journals')->where('company_id',$company)->where(fn($q)=>$q->where('fiscal_year_id',$yearId)
                ->orWhereBetween('posting_date',[$year->starts_on,$year->ends_on]))
                ->orderBy('posting_date')->orderBy('id')->limit(201)->get();
            $this->require($js->count()<=200);
            // A balanced production journal is insufficient: require its full
            // source/approval/audit proof, even when every linked journal vanished.
            $productionProofs=[];
            $records=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_production_ledger')
                ->where('event_type','synthetic_production.ledger_posted')->limit(201)->get();
            $this->require($records->count()<=200);
            $refs=[];
            foreach ($records as $record) {
                $m=json_decode($record->metadata,true,64,JSON_THROW_ON_ERROR);
                $y=$m['plan']['calendar']['yearId']??null;
                $this->require(is_int($y) && $y>0);
                if ($y!==$yearId) continue;
                $ref=(string)$record->entity_id;
                $this->require(!isset($refs[$ref]));
                $refs[$ref]=true;
                $proof=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class)->qaReadPostedProduction($company,$actor,$ref);
                $this->require($proof['fiscalYearId']===$yearId && $proof['readOnly']===true);
                foreach ($proof['events'] as $event) {
                    $id=$event['journalId'];
                    if ($id===null) continue;
                    $this->require(!isset($productionProofs[$id]));
                    $productionProofs[$id]=['reference'=>$ref,'planSnapshot'=>$proof['planSnapshot'],
                        'sourceEventId'=>$event['sourceEventId'],'proposalId'=>$event['proposalId']];
                }
                $comp=app(\App\Application\Inventory\SyntheticWarehouseTransfer::class)->qaReadProductionCompensation($company,$actor,$ref);
                if ($comp!==null) {
                    $id=$comp['journalId'];
                    $this->require($comp['fiscalYearId']===$yearId && !isset($productionProofs[$id]));
                    $productionProofs[$id]=['reference'=>$ref,'planSnapshot'=>$comp['planSnapshot'],
                        'sourceEventId'=>$comp['sourceEventId'],'proposalId'=>$comp['proposalId'],
                        'originalJournalId'=>$comp['originalJournalId'],'compensation'=>true];
                }
            }
            $journals=[];$drafts=0;$lineCount=0;
            foreach ($js as $j) {
                $this->require((int)$j->fiscal_year_id===$yearId && isset($periods[(int)$j->accounting_period_id]) &&
                    $this->date($j->posting_date)>=$periods[(int)$j->accounting_period_id]->starts_on &&
                    $j->posting_date<=$periods[(int)$j->accounting_period_id]->ends_on);
                if ($j->status==='draft') {
                    $this->require($j->posted_by===null && $j->posted_at===null && $j->reversal_of_id===null);
                    if ($j->posting_date<=$end) $drafts++;
                    continue;
                }
                $this->require(in_array($j->status,['posted','reversed'],true));
                $r=$this->journal($company,$j,$accounts,$periods,$productionProofs);
                if (isset($productionProofs[(int)$j->id])) $r['productionEvidence']=$productionProofs[(int)$j->id];
                $lineCount+=count($r['lines']);$this->require($lineCount<=5000);
                $journals[$r['journalId']]=$r;
            }
            $this->require(array_diff_key($productionProofs,$journals)===[]);
            $this->verifyReversals($journals);
            $history=[];$cards=[];$running=[];
            foreach ($accounts as $id=>$unused) {$cards[$id]=[];$running[$id]=0;}
            $ytdRevenue=0;$ytdExpense=0;$periodRevenue=0;$periodExpense=0;
            foreach ($journals as $j) {
                if ($j['postingDate']>$end) continue;
                $before=$j['postingDate']<$start;
                if (!$before) $history[]=$j;
                foreach ($j['lines'] as $line) {
                    $id=$line['accountId'];$a=&$accounts[$id];$d=$line['debitCents'];$c=$line['creditCents'];
                    $running[$id]+=$d-$c;
                    if (!$before) {
                        $a['periodDebitCents']+=$d;$a['periodCreditCents']+=$c;
                        $cards[$id][]=$line+['journalId'=>$j['journalId'],'number'=>$j['number'],'postingDate'=>$j['postingDate'],
                            'runningNetCents'=>$running[$id]];
                    }
                    if ($a['group']==='revenue') {$ytdRevenue+=$c-$d;if (!$before) $periodRevenue+=$c-$d;}
                    if ($a['group']==='expense') {$ytdExpense+=$d-$c;if (!$before) $periodExpense+=$d-$c;}
                    unset($a);
                }
            }
            $totals=['openingDebitCents'=>0,'openingCreditCents'=>0,'periodDebitCents'=>0,'periodCreditCents'=>0,
                'closingDebitCents'=>0,'closingCreditCents'=>0];
            $assets=0;$liabilities=0;$equity=0;
            foreach ($accounts as $id=>&$a) {
                $close=$running[$id];$open=$close-$a['periodDebitCents']+$a['periodCreditCents'];
                $this->split($a,'opening',$open);$this->split($a,'closing',$close);
                foreach ($totals as $key=>$unused) $totals[$key]+=$a[$key];
                if ($a['group']==='asset') $assets+=$close;
                if ($a['group']==='liability') $liabilities-=$close;
                if ($a['group']==='equity') $equity-=$close;
            }
            unset($a);
            foreach (['opening','period','closing'] as $k) $this->require($totals[$k.'DebitCents']===$totals[$k.'CreditCents']);
            $profit=$ytdRevenue-$ytdExpense;
            $this->require($assets===$liabilities+$equity+$profit);
            $body=['companyId'=>$company,'fiscalYearId'=>$yearId,'fiscalYearStart'=>$year->starts_on,'start'=>$start,'end'=>$end,
                'currency'=>'EUR','trialBalance'=>array_values($accounts),'totals'=>$totals,'journalHistory'=>$history,
                'accountCards'=>$cards,'excludedDrafts'=>$drafts,
                'incomeControl'=>['periodRevenueCents'=>$periodRevenue,'periodExpenseCents'=>$periodExpense,
                    'periodProfitCents'=>$periodRevenue-$periodExpense,'yearToDateRevenueCents'=>$ytdRevenue,
                    'yearToDateExpenseCents'=>$ytdExpense,'yearToDateProfitCents'=>$profit],
                'balanceSheetControl'=>['assetsCents'=>$assets,'liabilitiesCents'=>$liabilities,'equityBeforeProfitCents'=>$equity,
                    'yearToDateProfitCents'=>$profit,'equityIncludingProfitCents'=>$equity+$profit,'differenceCents'=>0],
                'allYearEvidenceSnapshot'=>hash('sha256',json_encode(array_values($journals),JSON_THROW_ON_ERROR)),
                'syntheticOnly'=>true,'currentEvidenceByPostingDate'=>true,'priorYearCarryForwardVerified'=>false,
                'officialStatements'=>false,'postingAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    public function accountCard(int $company,int $actor,int $yearId,string $start,string $end,int $accountId,string $expected): array
    {
        $r=$this->preview($company,$actor,$yearId,$start,$end);
        $this->require(hash_equals($r['snapshot'],$expected) && array_key_exists($accountId,$r['accountCards']));
        foreach ($r['trialBalance'] as $a) if ($a['accountId']===$accountId)
            return ['account'=>$a,'lines'=>$r['accountCards'][$accountId],'reportSnapshot'=>$r['snapshot'],'syntheticOnly'=>true];
        throw new DomainException('Account not in synthetic report.');
    }
}
