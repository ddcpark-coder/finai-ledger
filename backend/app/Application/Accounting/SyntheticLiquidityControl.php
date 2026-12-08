<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** First-year, fully reconciled synthetic liquidity controls. No bank action or message delivery. */
final class SyntheticLiquidityControl
{
    public function __construct(private readonly SyntheticLedgerReports $reports,
        private readonly SyntheticOpenItemSettlement $settlements) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic liquidity evidence.');
    }

    private function date(string $s): \DateTimeImmutable
    {
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return new \DateTimeImmutable($s,new \DateTimeZone('UTC'));
    }

    public function preview(int $company,int $actor,int $yearId,string $asOf,int $horizonDays,
        int $collectionBps,int $bankId,int $reserveCents): array
    {
        $date=$this->date($asOf);
        $this->require(in_array($horizonDays,[14,30,60,90],true) && in_array($collectionBps,[5000,7500,10000],true) &&
            $reserveCents>=0 && $reserveCents<=1_000_000_000_000);
        $end=$date->modify('+'.$horizonDays.' days')->format('Y-m-d');$this->date($end);
        return DB::transaction(function() use($company,$actor,$yearId,$asOf,$horizonDays,$collectionBps,$bankId,$reserveCents,$date,$end) {
            // Gate and authorize before any company-specific source lookup.
            $scope=$this->reports->preview($company,$actor,$yearId,$asOf,$asOf);
            $r=$this->reports->preview($company,$actor,$yearId,$scope['fiscalYearStart'],$asOf);
            $this->require($r['allYearEvidenceSnapshot']===$scope['allYearEvidenceSnapshot'] && $r['excludedDrafts']===0 &&
                Schema::hasTable('qa_open_item_allocations') && Schema::hasTable('qa_open_item_reversals'));
            foreach (['bank.read','bank.reconcile'] as $permission)
                $this->require(DB::table('company_user as m')->join('permission_role as pr','pr.role_id','=','m.role_id')
                    ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                    ->where('m.user_id',$actor)->where('m.status','active')->where('p.key',$permission)->exists());
            // Current first-year evidence only: no unverified prior carry-forward or later finalized posting.
            $this->require(!DB::table('journals')->where('company_id',$company)->where('status','!=','draft')
                ->where(fn($q)=>$q->where('fiscal_year_id','!=',$yearId)->orWhere('posting_date','>',$asOf)
                    ->orWhere('document_ref','like','SYN-GL-OPEN-%'))->exists());
            $accounts=array_column($r['trialBalance'],null,'accountId');
            $raw=DB::table('accounts')->where('company_id',$company)->get()->keyBy('id');
            $bank=[];$bankTotal=0;$control=[];$entries=[];$payments=[];
            foreach ($accounts as $id=>$a) {
                $net=$a['closingDebitCents']-$a['closingCreditCents'];
                if ($a['type']==='synthetic_bank') {
                    $this->require($raw[$id]->active && $raw[$id]->postable && !$raw[$id]->requires_open_item);
                    $bank[]=['accountId'=>$id,'code'=>$a['code'],'balanceCents'=>$net];$bankTotal+=$net;
                }
                $isItem=in_array($a['type'],['synthetic_receivable','synthetic_payable'],true);
                $this->require((bool)$raw[$id]->requires_open_item===$isItem);
                if ($isItem) $control[$id]=$net;
            }
            $selected=array_column($bank,null,'accountId')[$bankId]??null;
            $this->require($selected!==null);
            foreach ($r['journalHistory'] as $j) foreach ($j['lines'] as $l) {
                if (!array_key_exists($l['accountId'],$control)) continue;
                $this->require($j['sourceStatus']==='posted' && $j['reversalOfId']===null && $l['partnerId']!==null &&
                    $l['costCenterId']===null && $l['taxCodeId']===null);
                $entry=$l+['postingDate'=>$j['postingDate'],'journalId'=>$j['journalId']];
                if (str_starts_with($j['number'],'SYN-INV-')) {
                    $entries[$l['entryId']]=$entry;
                } else {
                    $this->require(str_starts_with($j['number'],'SYN-PAY-') && $l['openItemRef']===null);
                    $offset=array_values(array_filter($j['lines'],fn($x)=>$x['entryId']!==$l['entryId']));
                    $this->require(count($offset)===1 && $accounts[$offset[0]['accountId']]['type']==='synthetic_bank' &&
                        $offset[0]['debitCents']===$l['creditCents'] && $offset[0]['creditCents']===$l['debitCents'] &&
                        $offset[0]['partnerId']===null && $offset[0]['counterpartyRef']===null &&
                        $offset[0]['openItemRef']===null && $offset[0]['taxCodeId']===null && $offset[0]['costCenterId']===null);
                    $payments[$l['entryId']]=$entry;
                }
            }
            $items=DB::table('open_items')->where('company_id',$company)->orderBy('id')->limit(101)->get();
            $this->require($items->count()<=100 && $items->count()===count($entries));
            $evidence=$this->settlements->yearEndEvidence($company,$actor,$items->pluck('id')->map(fn($id)=>(int)$id)->all(),
                array_keys($payments),$r['fiscalYearStart'],$asOf);
            $rows=[];$netByAccount=array_fill_keys(array_keys($control),0);$partyIds=[];$seen=[];
            foreach ($items as $item) {
                $entryId=(int)$item->source_journal_entry_id;$l=$entries[$entryId]??null;
                $this->require($l!==null && !isset($seen[$entryId]) && (int)$item->partner_id===$l['partnerId'] &&
                    (int)$item->account_id===$l['accountId'] && $item->counterparty_ref===$l['counterpartyRef'] &&
                    $item->reference===$l['openItemRef']);
                $seen[$entryId]=true;
                $party=DB::table('partners')->where('company_id',$company)->where('id',$l['partnerId'])->first();
                $this->require($party!==null && $party->status==='active' && $party->country_code==='SI' && $party->currency==='EUR' &&
                    $party->tax_number===null && $party->vat_id===null && $party->registration_number===null &&
                    (bool)preg_match('/^SYN-PART-([1-9][0-9]{0,11})$/D',$item->counterparty_ref,$m) &&
                    $party->name==='Synthetic VAT partner '.$m[1] &&
                    (!isset($partyIds[$item->counterparty_ref]) || $partyIds[$item->counterparty_ref]===$l['partnerId']));
                $partyIds[$item->counterparty_ref]=$l['partnerId'];
                $remaining=$evidence['remainingByItem'][(int)$item->id];
                $receivable=$accounts[$l['accountId']]['type']==='synthetic_receivable';
                $netByAccount[$l['accountId']]+=$receivable?$remaining:-$remaining;
                $due=$this->date($item->due_date);
                $rows[]=['itemId'=>(int)$item->id,'sourceEntryId'=>$entryId,'sourceJournalId'=>$l['journalId'],
                    'accountId'=>$l['accountId'],'partnerId'=>$l['partnerId'],'counterpartyRef'=>$item->counterparty_ref,
                    'reference'=>$item->reference,'direction'=>$receivable?'receivable':'payable','dueDate'=>$item->due_date,
                    'remainingCents'=>$remaining,'daysOverdue'=>max(0,(int)$due->diff($date)->format('%r%a'))];
            }
            foreach ($payments as $l)
                $this->require(($partyIds[$l['counterpartyRef']]??null)===$l['partnerId']);
            $this->require($netByAccount===$control);
            usort($rows,fn($a,$b)=>strcmp($a['dueDate'],$b['dueDate']) ?: $a['itemId']<=>$b['itemId']);
            $events=[];$reminders=[];$proposals=[];$cash=$selected['balanceCents'];$blocked=false;
            foreach ($rows as $item) {
                $amount=$item['remainingCents'];
                if ($amount===0) continue;
                $ar=$item['direction']==='receivable';
                if ($item['dueDate']<=$end) {
                    $day=max($asOf,$item['dueDate']);
                    $events[$day]??=['date'=>$day,'grossReceiptsCents'=>0,'expectedReceiptsCents'=>0,'payablesCents'=>0,'itemIds'=>[]];
                    if ($ar) {
                        $events[$day]['grossReceiptsCents']+=$amount;
                        $events[$day]['expectedReceiptsCents']+=intdiv($amount*$collectionBps+5000,10000);
                    } else $events[$day]['payablesCents']+=$amount;
                    $events[$day]['itemIds'][]=$item['itemId'];
                }
                if ($ar && $item['daysOverdue']>0)
                    $reminders[]=$item+['stage'=>$item['daysOverdue']<=30?'1_30':($item['daysOverdue']<=60?'31_60':'over_60'),
                        'sendAllowed'=>false];
                if (!$ar && $item['dueDate']<=$asOf) {
                    // Do not skip earlier unaffordable items or spend hypothetical future receipts.
                    $eligible=!$blocked && $cash-$amount>=$reserveCents;
                    if ($eligible) $cash-=$amount;else $blocked=true;
                    $proposals[]=$item+['bankAccountId'=>$bankId,'proposedCents'=>$eligible?$amount:0,
                        'reason'=>$eligible?'covered_by_booked_cash':'reserve_or_earlier_item_blocks',
                        'remainingBankCents'=>$cash,'paymentAllowed'=>false];
                }
            }
            ksort($events);$forecast=$bankTotal;$minimum=$forecast;$receipts=0;$payables=0;
            foreach ($events as &$event) {
                $receipts+=$event['expectedReceiptsCents'];$payables+=$event['payablesCents'];
                $forecast+=$event['expectedReceiptsCents']-$event['payablesCents'];
                $event['forecastClosingCents']=$forecast;$minimum=min($minimum,$forecast);
            }
            unset($event);
            $body=['companyId'=>$company,'actorId'=>$actor,'fiscalYearId'=>$yearId,'asOf'=>$asOf,'forecastThrough'=>$end,
                'horizonDays'=>$horizonDays,'collectionBps'=>$collectionBps,'ledgerSnapshot'=>$r['snapshot'],
                'settlementEvidence'=>$evidence,'bankAccounts'=>$bank,'bookedBankTotalCents'=>$bankTotal,'items'=>$rows,
                'netByAccount'=>$netByAccount,'forecast'=>array_values($events),'expectedReceiptsCents'=>$receipts,
                'duePayablesCents'=>$payables,'forecastClosingCents'=>$forecast,'minimumDailyClosingCents'=>$minimum,
                'selectedBankId'=>$bankId,'reserveCents'=>$reserveCents,'duePaymentProposals'=>$proposals,
                'proposedPaymentTotalCents'=>$selected['balanceCents']-$cash,'bankAfterProposalsCents'=>$cash,
                'overdueReminderPreviews'=>$reminders,'syntheticOnly'=>true,'bankStatementBalanceVerified'=>false,
                'forecastIsScenario'=>true,'completeCashForecast'=>false,'postingAllowed'=>false,'paymentAllowed'=>false,'sendAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }
}
