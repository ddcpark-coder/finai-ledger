<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source-bound QA register; no hosted schema or actual depreciation posting. */
final class SyntheticFixedAssets
{
    public function __construct(private readonly SyntheticLedgerReports $reports) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic fixed asset evidence.');
    }

    private function hash(array $body): string
    {
        return hash('sha256',json_encode($body,JSON_THROW_ON_ERROR));
    }

    private function date(string $s): \DateTimeImmutable
    {
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return new \DateTimeImmutable($s,new \DateTimeZone('UTC'));
    }

    private function report(int $company,int $actor,int $year,string $end): array
    {
        $scope=$this->reports->preview($company,$actor,$year,$end,$end);
        $r=$this->reports->preview($company,$actor,$year,$scope['fiscalYearStart'],$end);
        $this->require($r['allYearEvidenceSnapshot']===$scope['allYearEvidenceSnapshot'] &&
            Schema::hasTable('qa_fixed_assets') && $r['excludedDrafts']===0);
        return $r;
    }

    private function clean(array $line): void
    {
        foreach (['costCenterId','taxCodeId','partnerId','counterpartyRef','openItemRef'] as $k)
            $this->require($line[$k]===null);
    }

    private function plan(int $company,int $registrationActor,int $year,array $r,int $source,string $reference,int $contra,int $expense,
        int $months,int $residual): array
    {
        $this->require((bool)preg_match('/^SYN-FA-[1-9][0-9]{0,11}$/D',$reference) &&
            $months>=1 && $months<=120 && $residual>=0);
        $accounts=array_column($r['trialBalance'],null,'accountId');
        $j=null;$entry=null;
        foreach ($r['journalHistory'] as $candidate) foreach ($candidate['lines'] as $l)
            if ($l['entryId']===$source) {$this->require($j===null);$j=$candidate;$entry=$l;}
        $this->require($j!==null && $j['sourceStatus']==='posted' && $j['reversalOfId']===null &&
            count($j['lines'])===2 && $entry['debitCents']>0 && $entry['creditCents']===0);
        $gross=$entry['debitCents'];$asset=$entry['accountId'];
        $this->require($gross<=100_000_000_000 && $residual<$gross &&
            count(array_unique([$asset,$contra,$expense]))===3);
        foreach ([$asset=>'synthetic_asset',$contra=>'synthetic_asset',$expense=>'synthetic_expense'] as $id=>$type) {
            $this->require(($accounts[$id]['type']??null)===$type &&
                DB::table('accounts')->where('company_id',$company)->where('id',$id)->where('active',true)
                    ->where('postable',true)->where('requires_open_item',false)->exists());
        }
        $offset=array_values(array_filter($j['lines'],fn($l)=>$l['entryId']!==$source))[0];
        $this->require($accounts[$offset['accountId']]['type']==='synthetic_bank' &&
            $offset['creditCents']===$gross && $offset['debitCents']===0);
        foreach ($j['lines'] as $line) $this->clean($line);
        $this->require(DB::table('journals')->where('company_id',$company)->where('id',$j['journalId'])
            ->where('document_ref',$reference)->count()===1 &&
            DB::table('journals')->where('company_id',$company)->where('document_ref',$reference)->count()===1);
        // Chosen synthetic convention: activation on acquisition day, straight-line from next calendar month.
        $start=$this->date($j['postingDate'])->modify('first day of next month');
        $schedule=[];$allocated=0;$base=$gross-$residual;
        for ($i=1;$i<=$months;$i++) {
            $period=$start->modify('+'.($i-1).' months');
            $cumulative=intdiv($base*$i+intdiv($months,2),$months);
            $part=$cumulative-$allocated;$allocated=$cumulative;
            $schedule[]=['month'=>$period->format('Y-m'),'postingDate'=>$period->modify('last day of this month')->format('Y-m-d'),
                'reference'=>$reference.'-DEP-'.$period->format('Ym'),'amountCents'=>$part,
                'accumulatedCents'=>$allocated,'bookValueCents'=>$gross-$allocated,
                'lines'=>$part===0?[]:[
                    ['accountId'=>$expense,'debitCents'=>$part,'creditCents'=>0],
                    ['accountId'=>$contra,'debitCents'=>0,'creditCents'=>$part],
                ]];
        }
        $this->require($allocated===$base);
        return ['companyId'=>$company,'registrationActorId'=>$registrationActor,'yearId'=>$year,'reference'=>$reference,'sourceEntryId'=>$source,
            'sourceJournal'=>$j,'assetAccountId'=>$asset,'contraAccountId'=>$contra,'expenseAccountId'=>$expense,
            'acquisitionDate'=>$j['postingDate'],'grossCents'=>$gross,'residualCents'=>$residual,'usefulLifeMonths'=>$months,
            'schedule'=>$schedule,'syntheticOnly'=>true,'taxTreatmentVerified'=>false,'postingAllowed'=>false];
    }

    private function reconcile(int $company,array $r,array $p): array
    {
        $asset=$p['assetAccountId'];$contra=$p['contraAccountId'];
        $expected=array_column($p['schedule'],null,'reference');
        $posted=[];$actual=0;$gross=0;$disposal=null;
        foreach ($r['journalHistory'] as $j) {
            $relevant=array_values(array_filter($j['lines'],fn($l)=>in_array($l['accountId'],[$asset,$contra],true)));
            if ($relevant===[]) continue;
            $this->require($disposal===null);
            if ($j['journalId']===$p['sourceJournal']['journalId']) {
                $this->require($j===$p['sourceJournal']);$gross+=$p['grossCents'];continue;
            }
            $ref=DB::table('journals')->where('company_id',$company)->where('id',$j['journalId'])->value('document_ref');
            if (in_array($ref,[$p['reference'].'-WRITE-OFF',$p['reference'].'-SALE'],true)) {
                $date=$j['postingDate'];
                $this->require($date>=$p['acquisitionDate'] &&
                    $this->date($date)->modify('last day of this month')->format('Y-m-d')===$date &&
                    $j['sourceStatus']==='posted' && $j['reversalOfId']===null &&
                    DB::table('journals')->where('company_id',$company)->where('document_ref',$ref)->count()===1);
                $dueThrough=0;
                foreach ($p['schedule'] as $m) {
                    if ($m['postingDate']>$date) continue;
                    $dueThrough+=$m['amountCents'];
                    $this->require($m['amountCents']===0 || isset($posted[$m['reference']]));
                }
                $this->require($actual===$dueThrough && $gross===$p['grossCents']);
                $byAccount=[];
                foreach ($j['lines'] as $l) {
                    $this->clean($l);$id=$l['accountId'];
                    $this->require(!isset($byAccount[$id]));
                    $byAccount[$id]=$l;
                }
                $this->require(isset($byAccount[$asset]) && $byAccount[$asset]['debitCents']===0 &&
                    $byAccount[$asset]['creditCents']===$gross);
                unset($byAccount[$asset]);
                if ($actual>0) {
                    $this->require(isset($byAccount[$contra]) && $byAccount[$contra]['debitCents']===$actual &&
                        $byAccount[$contra]['creditCents']===0);
                    unset($byAccount[$contra]);
                } else $this->require(!isset($byAccount[$contra]));
                $book=$gross-$actual;$proceeds=0;$result=0;$bankCount=0;$resultCount=0;
                $accountMap=array_column($r['trialBalance'],null,'accountId');
                foreach ($byAccount as $id=>$l) {
                    $type=$accountMap[$id]['type'];
                    if ($type==='synthetic_bank') {
                        $this->require(++$bankCount===1 && $l['debitCents']>0 && $l['creditCents']===0);
                        $proceeds=$l['debitCents'];
                    } elseif ($type==='synthetic_expense') {
                        $this->require(++$resultCount===1 && $l['debitCents']>0 && $l['creditCents']===0);
                        $result=-$l['debitCents'];
                    } elseif ($type==='synthetic_revenue') {
                        $this->require(++$resultCount===1 && $l['creditCents']>0 && $l['debitCents']===0);
                        $result=$l['creditCents'];
                    } else $this->require(false);
                }
                $this->require(($ref===$p['reference'].'-SALE'?$proceeds>0:$proceeds===0) && $result===$proceeds-$book);
                $disposal=['journalId'=>$j['journalId'],'reference'=>$ref,'date'=>$date,'proceedsCents'=>$proceeds,
                    'bookValueAtDisposalCents'=>$book,'gainLossCents'=>$result,'accumulatedCents'=>$actual];
                continue;
            }
            $this->require(count($relevant)===1);
            $due=$expected[$ref]??null;
            $this->require($due!==null && $due['amountCents']>0 && !isset($posted[$ref]) &&
                DB::table('journals')->where('company_id',$company)->where('document_ref',$ref)->count()===1 &&
                $j['sourceStatus']==='posted' && $j['reversalOfId']===null && $j['postingDate']===$due['postingDate'] &&
                count($j['lines'])===2);
            $actualLines=[];
            foreach ($j['lines'] as $l) {
                $this->clean($l);
                $actualLines[$l['accountId']]=['accountId'=>$l['accountId'],'debitCents'=>$l['debitCents'],'creditCents'=>$l['creditCents']];
            }
            $this->require(count($actualLines)===2);
            foreach ($due['lines'] as $l) $this->require(($actualLines[$l['accountId']]??null)===$l);
            $posted[$ref]=$j['journalId'];$actual+=$due['amountCents'];
        }
        $accounts=array_column($r['trialBalance'],null,'accountId');
        $this->require($gross===$p['grossCents'] &&
            $accounts[$asset]['closingDebitCents']-$accounts[$asset]['closingCreditCents']===($disposal===null?$gross:0) &&
            $accounts[$contra]['closingCreditCents']-$accounts[$contra]['closingDebitCents']===($disposal===null?$actual:0));
        $dueTotal=0;$rows=[];
        foreach ($p['schedule'] as $month) {
            if ($month['postingDate']>($disposal['date']??$r['end'])) continue;
            $dueTotal+=$month['amountCents'];
            $rows[]=$month+['journalId'=>$posted[$month['reference']]??null,
                'state'=>$month['amountCents']===0?'zero':(isset($posted[$month['reference']])?'posted':'missing')];
        }
        return ['grossCents'=>$gross,'postedDepreciationCents'=>$actual,'scheduledDepreciationCents'=>$dueTotal,
            'missingDepreciationCents'=>$dueTotal-$actual,'bookValueCents'=>$disposal===null?$gross-$actual:0,
            'activeGrossCents'=>$disposal===null?$gross:0,'activeAccumulatedCents'=>$disposal===null?$actual:0,
            'status'=>$disposal===null?'active':'disposed','disposal'=>$disposal,
            'scheduleCompleteThroughDate'=>$dueTotal===$actual,'months'=>$rows];
    }

    public function register(int $company,int $actor,int $year,string $end,int $source,string $reference,
        int $contra,int $expense,int $months,int $residual,string $action='preview',?string $expected=null): array
    {
        $this->require(in_array($action,['preview','apply'],true) && ($action==='preview'?$expected===null:
            is_string($expected) && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected)));
        return DB::transaction(function() use($company,$actor,$year,$end,$source,$reference,$contra,$expense,$months,$residual,$action,$expected) {
            $r=$this->report($company,$actor,$year,$end);
            LedgerPostingGuard::requireWriter($company,$actor);
            $p=$this->plan($company,$actor,$year,$r,$source,$reference,$contra,$expense,$months,$residual);
            $hash=$this->hash($p);
            $existing=DB::table('qa_fixed_assets')->where('company_id',$company)->where('reference',$reference)->first();
            if ($existing!==null) {
                $this->require($action==='apply' && (int)$existing->actor_id===$actor &&
                    (int)$existing->source_entry_id===$source && (int)$existing->asset_account_id===$p['assetAccountId'] &&
                    (int)$existing->contra_account_id===$contra && $existing->snapshot===$hash &&
                    json_decode($existing->plan,true,64,JSON_THROW_ON_ERROR)===$p && hash_equals($hash,$expected));
                $this->require(DB::table('audit_logs')->where('company_id',$company)->where('actor_user_id',$actor)
                    ->where('event_type','synthetic_fixed_asset.registered')->where('entity_type','synthetic_fixed_asset')
                    ->where('entity_id',$reference)->where('metadata',json_encode(['snapshot'=>$hash],JSON_THROW_ON_ERROR))->count()===1);
                $this->reconcile($company,$r,$p);
                return $p+['snapshot'=>$hash,'assetId'=>(int)$existing->id,'replayed'=>true];
            }
            $ids=[$p['assetAccountId'],$contra];
            $this->require(!DB::table('qa_fixed_assets')->where(fn($q)=>$q->where('source_entry_id',$source)
                ->orWhereIn('asset_account_id',$ids)->orWhereIn('contra_account_id',$ids))->exists() &&
                DB::table('qa_fixed_assets')->where('company_id',$company)->count()<100);
            $state=$this->reconcile($company,$r,$p);
            $this->require($state['postedDepreciationCents']===0 && $state['status']==='active');
            if ($action==='preview') return $p+['snapshot'=>$hash];
            $this->require(hash_equals($hash,$expected));
            $id=DB::table('qa_fixed_assets')->insertGetId(['company_id'=>$company,'source_entry_id'=>$source,
                'asset_account_id'=>$p['assetAccountId'],'contra_account_id'=>$contra,'actor_id'=>$actor,'reference'=>$reference,
                'snapshot'=>$hash,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>'synthetic_fixed_asset.registered',
                'entity_type'=>'synthetic_fixed_asset','entity_id'=>$reference,'metadata'=>json_encode(['snapshot'=>$hash],JSON_THROW_ON_ERROR),'created_at'=>now()]);
            return $p+['snapshot'=>$hash,'assetId'=>$id,'replayed'=>false];
        });
    }

    /** Compare declared physical observations with the registered references; no inventory adjustment. */
    public function inventory(int $company,int $actor,int $year,string $end,array $observed): array
    {
        $this->require(array_is_list($observed) && count($observed)<=100);
        foreach ($observed as $ref) $this->require(is_string($ref) && (bool)preg_match('/^SYN-FA-[1-9][0-9]{0,11}$/D',$ref));
        $this->require(count(array_unique($observed))===count($observed));
        sort($observed,SORT_STRING);
        $r=$this->overview($company,$actor,$year,$end);
        $known=array_column(array_filter($r['assets'],fn($a)=>$a['status']==='active'),'reference');sort($known,SORT_STRING);
        $body=['companyId'=>$company,'actorId'=>$actor,'yearId'=>$year,'end'=>$end,'registerSnapshot'=>$r['snapshot'],
            'observed'=>$observed,'matched'=>array_values(array_intersect($known,$observed)),
            'missing'=>array_values(array_diff($known,$observed)),'unregisteredObservations'=>array_values(array_diff($observed,$known)),
            'physicalCountVerified'=>false,'syntheticOnly'=>true,'adjustmentAllowed'=>false];
        return $body+['snapshot'=>$this->hash($body)];
    }

    /** Zero-proceeds write-off proposal at a month end after complete scheduled depreciation. */
    public function writeOff(int $company,int $actor,int $year,string $end,int $assetId,int $lossAccount): array
    {
        $date=$this->date($end);
        $this->require($date->modify('last day of this month')->format('Y-m-d')===$end);
        return DB::transaction(function() use($company,$actor,$year,$end,$assetId,$lossAccount) {
            $r=$this->overview($company,$actor,$year,$end);
            LedgerPostingGuard::requireWriter($company,$actor);
            $a=array_column($r['assets'],null,'assetId')[$assetId]??null;
            $this->require($a!==null && $a['status']==='active' && $a['scheduleCompleteThroughDate'] && $end>=$a['acquisitionDate']);
            $loss=DB::table('accounts')->where('company_id',$company)->where('id',$lossAccount)->where('active',true)
                ->where('postable',true)->where('requires_open_item',false)->where('type','synthetic_expense')->first();
            $this->require($loss!==null && $loss->name==='Synthetic account '.$loss->code);
            $p=DB::table('accounting_periods as ap')->join('fiscal_years as fy','fy.id','=','ap.fiscal_year_id')
                ->where('fy.company_id',$company)->where('fy.id',$year)->where('fy.status','open')->where('ap.status','open')
                ->where('ap.starts_on','<=',$end)->where('ap.ends_on','>=',$end)->get(['ap.id']);
            $this->require($p->count()===1);
            $ref=$a['reference'].'-WRITE-OFF';
            $this->require(!DB::table('journals')->where('company_id',$company)->where('document_ref',$ref)->exists());
            $lines=[['accountId'=>$a['assetAccountId'],'debitCents'=>0,'creditCents'=>$a['grossCents']]];
            if ($a['postedDepreciationCents']>0) $lines[]=['accountId'=>$a['contraAccountId'],'debitCents'=>$a['postedDepreciationCents'],'creditCents'=>0];
            if ($a['bookValueCents']>0) $lines[]=['accountId'=>$lossAccount,'debitCents'=>$a['bookValueCents'],'creditCents'=>0];
            $this->require(array_sum(array_column($lines,'debitCents'))===array_sum(array_column($lines,'creditCents')));
            $body=['companyId'=>$company,'actorId'=>$actor,'assetId'=>$assetId,'date'=>$end,'periodId'=>(int)$p[0]->id,
                'reference'=>$ref,'registerSnapshot'=>$r['snapshot'],'grossCents'=>$a['grossCents'],
                'accumulatedCents'=>$a['postedDepreciationCents'],'lossCents'=>$a['bookValueCents'],'proceedsCents'=>0,
                'lines'=>$lines,'syntheticOnly'=>true,'postingAllowed'=>false,'disposalApplied'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }

    public function overview(int $company,int $actor,int $year,string $end): array
    {
        return DB::transaction(function() use($company,$actor,$year,$end) {
            $r=$this->report($company,$actor,$year,$end);
            $assets=DB::table('qa_fixed_assets')->where('company_id',$company)->orderBy('reference')->limit(101)->get();
            $this->require($assets->count()<=100);
            $rows=[];$used=[];
            foreach ($assets as $asset) {
                $p=json_decode($asset->plan,true,64,JSON_THROW_ON_ERROR);
                $this->require(is_array($p) && $this->hash($p)===$asset->snapshot && $p['yearId']===$year);
                $fresh=$this->plan($company,(int)$asset->actor_id,$year,$r,(int)$asset->source_entry_id,$asset->reference,
                    (int)$asset->contra_account_id,$p['expenseAccountId'],$p['usefulLifeMonths'],$p['residualCents']);
                $this->require($fresh===$p && (int)$asset->asset_account_id===$p['assetAccountId']);
                foreach ([$p['assetAccountId'],$p['contraAccountId']] as $id) {
                    $this->require(!isset($used[$id]));$used[$id]=true;
                }
                $this->require(DB::table('audit_logs')->where('company_id',$company)->where('actor_user_id',$asset->actor_id)
                    ->where('event_type','synthetic_fixed_asset.registered')->where('entity_type','synthetic_fixed_asset')
                    ->where('entity_id',$asset->reference)->where('metadata',json_encode(['snapshot'=>$asset->snapshot],JSON_THROW_ON_ERROR))->count()===1);
                $rows[]=['assetId'=>(int)$asset->id,'reference'=>$asset->reference,'acquisitionDate'=>$p['acquisitionDate'],
                    'assetAccountId'=>$p['assetAccountId'],'contraAccountId'=>$p['contraAccountId'],
                    'registrationSnapshot'=>$asset->snapshot]+$this->reconcile($company,$r,$p);
            }
            $totals=[];
            foreach (['grossCents','postedDepreciationCents','scheduledDepreciationCents','missingDepreciationCents','bookValueCents','activeGrossCents','activeAccumulatedCents'] as $k)
                $totals[$k]=array_sum(array_column($rows,$k));
            $body=['companyId'=>$company,'yearId'=>$year,'end'=>$end,'assets'=>$rows,'totals'=>$totals,
                'ledgerSnapshot'=>$r['snapshot'],'registeredAssetsOnly'=>true,'syntheticOnly'=>true,'postingAllowed'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }
}
