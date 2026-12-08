<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Internal cash-book control, not a fiscal receipt or authority to post. */
final class SyntheticCashRegister
{
    public function __construct(private readonly SyntheticLedgerReports $reports) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic cash register.');
    }

    public function preview(int $company,int $actor,int $year,string $start,string $end,int $cashId,
        array $denominations): array
    {
        $allowed=[1,2,5,10,20,50,100,200,500,1000,2000,5000,10000,20000];
        $this->require(count($denominations)<=count($allowed));
        $counted=0;
        foreach ($denominations as $cents=>$count) {
            $this->require(is_int($cents) && in_array($cents,$allowed,true) && is_int($count) && $count>=0 && $count<=100000);
            $counted+=$cents*$count;
        }
        ksort($denominations,SORT_NUMERIC);
        return DB::transaction(function() use($company,$actor,$year,$start,$end,$cashId,$denominations,$counted) {
            $r=$this->reports->preview($company,$actor,$year,$start,$end);
            $full=$this->reports->preview($company,$actor,$year,$r['fiscalYearStart'],$end);
            $this->require($r['allYearEvidenceSnapshot']===$full['allYearEvidenceSnapshot'] && $full['excludedDrafts']===0);
            $accounts=array_column($r['trialBalance'],null,'accountId');
            $cash=$accounts[$cashId]??null;
            $this->require($cash!==null && $cash['type']==='synthetic_cash' &&
                DB::table('accounts')->where('company_id',$company)->where('id',$cashId)
                    ->where('active',true)->where('postable',true)->where('requires_open_item',false)->exists());
            // Only first-year evidence; reject known unverified carry-forward.
            $this->require(!DB::table('journals')->where('company_id',$company)->where('status','!=','draft')
                ->where(fn($q)=>$q->where('fiscal_year_id','!=',$year)->orWhere('document_ref','like','SYN-GL-OPEN-%'))->exists());
            $opening=$cash['openingDebitCents']-$cash['openingCreditCents'];
            $closing=$cash['closingDebitCents']-$cash['closingCreditCents'];
            $balance=0;$receipts=0;$disbursements=0;$rows=[];$seen=[];
            foreach ($full['journalHistory'] as $j) {
                $lines=array_values(array_filter($j['lines'],fn($l)=>$l['accountId']===$cashId));
                if ($lines===[]) continue;
                $this->require(count($lines)===1 && count($j['lines'])===2 &&
                    $j['sourceStatus']==='posted' && $j['reversalOfId']===null);
                $line=$lines[0];$amount=$line['debitCents']+$line['creditCents'];
                $receipt=$line['debitCents']>0;
                $source=DB::table('journals')->where('company_id',$company)->where('id',$j['journalId'])->first();
                $this->require($source!==null && is_string($source->document_ref) &&
                    (bool)preg_match('/^SYN-CASH-(IN|OUT)-[1-9][0-9]{0,11}$/D',$source->document_ref,$m) &&
                    ($m[1]==='IN')===$receipt && !isset($seen[$source->document_ref]) &&
                    DB::table('journals')->where('company_id',$company)->where('document_ref',$source->document_ref)->count()===1);
                $seen[$source->document_ref]=true;
                $offset=array_values(array_filter($j['lines'],fn($l)=>$l['entryId']!==$line['entryId']))[0];
                $this->require(in_array($accounts[$offset['accountId']]['type'],['synthetic_bank','synthetic_equity',
                    'synthetic_revenue','synthetic_expense'],true) &&
                    $offset['debitCents']===$line['creditCents'] && $offset['creditCents']===$line['debitCents']);
                foreach ($j['lines'] as $l) $this->require($l['partnerId']===null && $l['counterpartyRef']===null &&
                    $l['openItemRef']===null && $l['taxCodeId']===null && $l['costCenterId']===null);
                $balance+=$line['debitCents']-$line['creditCents'];
                $this->require($balance>=0);
                if ($j['postingDate']<$start) continue;
                if ($receipt) $receipts+=$amount;else $disbursements+=$amount;
                $rows[]=['journalId'=>$j['journalId'],'entryId'=>$line['entryId'],'reference'=>$source->document_ref,
                    'date'=>$j['postingDate'],'direction'=>$receipt?'receipt':'disbursement','amountCents'=>$amount,
                    'offsetAccountId'=>$offset['accountId'],'runningBalanceCents'=>$balance];
            }
            $this->require($opening>=0 && $closing===$balance && $closing===$opening+$receipts-$disbursements &&
                $receipts===$cash['periodDebitCents'] && $disbursements===$cash['periodCreditCents']);
            $difference=$counted-$closing;
            $body=['companyId'=>$company,'actorId'=>$actor,'yearId'=>$year,'cashAccountId'=>$cashId,'start'=>$start,'end'=>$end,
                'ledgerSnapshot'=>$r['snapshot'],'openingCents'=>$opening,'receiptsCents'=>$receipts,
                'disbursementsCents'=>$disbursements,'closingCents'=>$closing,'vouchers'=>$rows,
                'declaredDenominations'=>$denominations,'declaredCountCents'=>$counted,'differenceCents'=>$difference,
                'countMatches'=>$difference===0,'physicalCountVerified'=>false,'syntheticOnly'=>true,
                'postingAllowed'=>false,'fiscalReceiptAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }
}
