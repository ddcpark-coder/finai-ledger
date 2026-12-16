<?php
declare(strict_types=1);
namespace App\Application\Sp01;

use App\Application\Accounting\{LedgerPostingGuard,LockAccountingPeriod,PostJournal,ReverseJournal};
use App\Application\Integrations\CompanyWorkflowAccess;
use App\Domain\Accounting\BalanceCalculator;
use DomainException;
use Illuminate\Support\Facades\{DB,Schema};

/** Synthetic adapter to the existing journal. No HTTP-supplied accounts or amounts. */
final class UnifiedJournal
{
    private ?array $permit=null;

    public function consumeReversal(int $journal,int $actor,string $number,string $date): bool
    {
        $ok=$this->permit===[$journal,$actor,$number,$date] && DB::transactionLevel()>1;
        $this->permit=null;
        return $ok;
    }

    private function check(bool $valid): void
    {
        if (!$valid) throw new DomainException('Posting evidence, calendar or account conflict.');
    }

    private static function decimal(int $cents): string
    {
        return sprintf('%d.%02d',intdiv($cents,100),$cents%100);
    }

    private function calendar(int $company,string $month): object
    {
        $start=$month.'-01';
        $end=(new \DateTimeImmutable($start))->format('Y-m-t');
        $rows=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
            ->where('y.company_id',$company)->where('p.starts_on','<=',$end)->where('p.ends_on','>=',$start)
            ->select('p.*')->lockForUpdate()->limit(2)->get();
        $this->check($rows->count()===1 && $rows[0]->starts_on===$start && $rows[0]->ends_on===$end);
        return $rows[0];
    }

    private function lines(array $event,array $accounts): array
    {
        $lines=[];
        foreach ($event['entries'] as $entry) {
            foreach (['debit','credit'] as $side) {
                $name=$entry[$side];
                $account=$accounts[$name] ?? null;
                $item=in_array($name,['receivable','payable'],true);
                $this->check($account && $account->type==='sp02_'.$name && $account->active &&
                    $account->postable && (bool)$account->requires_open_item===$item);
                $reference=($event['refund_account'] ?? null)===$name?$event['credit_note']:($event['reference'] ?? null);
                $lines[]=['line_no'=>count($lines)+1,'account_id'=>(int)$account->id,
                    'open_item_ref'=>$item?'SP02:'.$reference:null,
                    'debit'=>$side==='debit'?$entry['amount_cents']:0,'credit'=>$side==='credit'?$entry['amount_cents']:0];
            }
        }
        // ReverseJournal keeps original line numbers, swapping sides in place.
        if ($event['reverse']!==null) {
            for ($i=0;$i<count($lines);$i+=2) {
                [$lines[$i],$lines[$i+1]]=[$lines[$i+1],$lines[$i]];
                $lines[$i]['line_no']=$i+1;
                $lines[$i+1]['line_no']=$i+2;
            }
        }
        return $lines;
    }

    private function verify(int $company,int $id,string $number,object $p,array $lines,?int $original,int $actor,bool $reversed): array
    {
        $j=DB::table('journals')->where('company_id',$company)->lockForUpdate()->find($id);
        $this->check($j && $j->number===$number && (int)$j->accounting_period_id===(int)$p->id &&
            (int)$j->fiscal_year_id===(int)$p->fiscal_year_id && $j->posting_date===$p->ends_on &&
            $j->status===($reversed?'reversed':'posted') && (int)$j->posted_by===$actor &&
            (int)$j->created_by===$actor && (int)$j->reversal_of_id===(int)$original &&
            ($original!==null || $j->document_ref===$number));
        $rows=LedgerPostingGuard::journalEntries($company,$id);
        $this->check(count($rows)===count($lines));
        foreach ($rows as $i=>$line) {
            $this->check($line->cost_center_id===null && $line->tax_code_id===null &&
                $line->counterparty_ref===null && ($line->partner_id ?? null)===null &&
                ['line_no'=>(int)$line->line_no,'account_id'=>(int)$line->account_id,
                'open_item_ref'=>$line->open_item_ref,'debit'=>BalanceCalculator::toCents($line->debit),
                'credit'=>BalanceCalculator::toCents($line->credit)]===$lines[$i]);
        }
        return $rows;
    }

    public function run(int $company,int $actor,string $period,array $links,string $digest,bool $close=false): array
    {
        $this->check(app()->environment('local','testing') && config('finai.synthetic_commerce_staging_enabled',false)
            && Schema::hasTable('sp02_postings') && Schema::hasTable('journals'));
        return DB::transaction(function () use ($company,$actor,$period,$links,$digest,$close) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            LedgerPostingGuard::requireWriter($company,$actor);
            CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
            if ($close) CompanyWorkflowAccess::requirePermission($company,$actor,'ledger.close_period');
            $plan=app(UnifiedFinancialPreview::class)->prepare($company,$actor,$period,$links);
            $report=$plan['report'];
            $this->check(hash_equals($report['digest'],$digest));
            // The operational GL posts the full pending stream. Never advance past this cut-off.
            $this->check(!DB::table('sp01_journal')->where('company_id',$company)
                ->where('posted_at','>',date('Y-m-t',strtotime($period.'-01')).' 23:59:59')->exists());
            $gl=app(GeneralLedger::class)->run($company,$actor,true);
            $this->check(!$gl['pending']);
            $existing=DB::table('sp02_postings')->where('company_id',$company)->lockForUpdate()->get()->keyBy('event_key');
            $this->check($existing->every(fn($row)=>$row->period<=$period));
            $accounts=[];
            foreach (DB::table('accounts')->where('company_id',$company)->where('code','like','SP02:%')->lockForUpdate()->get() as $a) {
                $accounts[substr($a->code,5)]=$a;
            }
            $calendar=$ids=$oldItems=$newItems=$sources=$originals=[];
            $created=0;
            foreach ($plan['events'] as $key=>$event) {
                if ($event['reverse']!==null && $existing->has($key)) $originals[$event['reverse']]=true;
            }
            foreach ($plan['events'] as $key=>$event) {
                $month=$event['period'];
                $p=$calendar[$month] ??= $this->calendar($company,$month);
                $snapshot=json_encode([$company,$key,$event],JSON_THROW_ON_ERROR);
                $hash=hash('sha256',$snapshot);
                $number='SP02-'.substr(hash('sha256',$key),0,40);
                $lines=$this->lines($event,$accounts);
                $original=null;
                if ($event['reverse']!==null) {
                    $original=$ids[$event['reverse']] ?? null;
                    $this->check($original!==null);
                }
                $saved=$existing->pull($key);
                $identity=['company_id'=>$company,'event_key'=>$key,'period'=>$month,
                    'stock_source'=>$event['link']['stock'] ?? null,'invoice'=>$event['document'] ?? null,
                    'digest'=>$hash,'snapshot'=>$snapshot];
                if ($saved) {
                    foreach ($identity as $field=>$value) $this->check($saved->$field===$value);
                    $id=(int)$saved->journal_id;
                    $writer=(int)$saved->actor_id;
                } else {
                    $this->check(!$close && $month===$period && !FinanceBook::closed($company,$month));
                    LedgerPostingGuard::openPeriod($company,(int)$p->fiscal_year_id,(int)$p->id);
                    $writer=$actor;
                    if ($original!==null) {
                        $this->permit=[$original,$actor,$number,$p->ends_on];
                        try {
                            $id=app(ReverseJournal::class)->execute($original,$actor,$number,$p->ends_on,null,$this);
                        } finally {
                            $this->permit=null;
                        }
                    } else {
                        $id=DB::table('journals')->insertGetId(['company_id'=>$company,'fiscal_year_id'=>$p->fiscal_year_id,
                            'accounting_period_id'=>$p->id,'number'=>$number,'posting_date'=>$p->ends_on,
                            'document_date'=>$p->ends_on,'document_ref'=>$number,'description'=>'FinAI synthetic '.$key,
                            'status'=>'draft','created_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                        foreach ($lines as $line) {
                            DB::table('journal_entries')->insert(['journal_id'=>$id,'debit'=>self::decimal($line['debit']),
                                'credit'=>self::decimal($line['credit']),'created_at'=>now(),'updated_at'=>now()]+$line);
                        }
                        app(PostJournal::class)->execute($id,$actor);
                    }
                    DB::table('sp02_postings')->insert($identity+['journal_id'=>$id,'actor_id'=>$actor,'created_at'=>now()]);
                    DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,
                        'entity_type'=>'journal','entity_id'=>(string)$id,'event_type'=>'sp02.recognized',
                        'metadata'=>json_encode(['event'=>$key,'digest'=>$hash],JSON_THROW_ON_ERROR),'created_at'=>now()]);
                    $created++;
                }
                if (isset($event['crm'])) $this->check($writer!==$event['crm']['issued_by']);
                $audit=DB::table('audit_logs')->where(['company_id'=>$company,'actor_user_id'=>$writer,
                    'entity_type'=>'journal','entity_id'=>(string)$id,'event_type'=>'sp02.recognized'])->limit(2)->get();
                $this->check(count($audit)===1 && json_decode($audit[0]->metadata,true,8,JSON_THROW_ON_ERROR)
                    ==['event'=>$key,'digest'=>$hash]);
                $rows=$this->verify($company,$id,$number,$p,$lines,$original,$writer,isset($originals[$key]));
                $ids[$key]=$id;
                foreach ($lines as $i=>$line) {
                    if ($line['open_item_ref']===null) continue;
                    $ref=$line['open_item_ref'];
                    $sign=$line['account_id']===(int)($accounts['receivable']->id ?? 0)?1:-1;
                    $delta=$sign*($line['debit']-$line['credit']);
                    $newItems[$ref]=($newItems[$ref] ?? 0)+$delta;
                    if ($saved) $oldItems[$ref]=($oldItems[$ref] ?? 0)+$delta;
                    if ($delta>0) $sources[$ref] ??= [$line['account_id'],(int)$rows[$i]->id];
                }
            }
            $this->check($existing->isEmpty());
            $this->syncItems($company,$plan['open']['items'],$sources,$oldItems,$newItems);
            if ($close && !$report['closed']) {
                $p=$calendar[$period] ?? $this->calendar($company,$period);
                LedgerPostingGuard::openPeriod($company,(int)$p->fiscal_year_id,(int)$p->id);
                $this->check(!DB::table('journals')->where('company_id',$company)->where('accounting_period_id',$p->id)
                    ->whereNotIn('id',array_values($ids))->exists());
                app(LockAccountingPeriod::class)->execute((int)$p->id,$actor);
                app(FinanceBook::class)->run($company,$actor,compact('period'),'sp01.closePeriod');
                $report['closed']=true;
            }
            if ($close) $this->check($this->calendar($company,$period)->status==='locked');
            return ['persistent'=>true,'journals'=>$ids,'new_journals'=>$created]+$report;
        },3);
    }

    private function syncItems(int $company,array $open,array $sources,array $old,array $new): void
    {
        $stored=DB::table('open_items')->where('company_id',$company)->where('reference','like','SP02:%')
            ->lockForUpdate()->get();
        $this->check(count($stored)===count($old) && count($new)===count($open));
        $stored=$stored->keyBy('reference');
        foreach ($open as $item) {
            $ref='SP02:'.$item['document'];
            $this->check(isset($sources[$ref]) && $new[$ref]===$item['open_cents'] && $new[$ref]>=0);
            [$account,$line]=$sources[$ref];
            $row=$stored->pull($ref);
            $original=DB::table('journal_entries')->find($line);
            $gross=BalanceCalculator::toCents($original->debit)+BalanceCalculator::toCents($original->credit);
            $status=fn($n)=>$n===0?'closed':'open';
            $values=['open_amount'=>self::decimal($new[$ref]),'status'=>$status($new[$ref]),'updated_at'=>now()];
            if ($row) {
                $this->check(isset($old[$ref]) && (int)$row->source_journal_entry_id===$line &&
                    (int)$row->account_id===$account && $row->currency==='EUR' &&
                    BalanceCalculator::toCents($row->original_amount)===$gross &&
                    BalanceCalculator::toCents($row->open_amount)===$old[$ref] && $row->status===$status($old[$ref]));
                if ($new[$ref]!==$old[$ref]) DB::table('open_items')->where('id',$row->id)->update($values);
            } else {
                $this->check(!isset($old[$ref]));
                DB::table('open_items')->insert($values+['company_id'=>$company,'account_id'=>$account,
                    'source_journal_entry_id'=>$line,'reference'=>$ref,'original_amount'=>self::decimal($gross),
                    'currency'=>'EUR','created_at'=>now()]);
            }
        }
        $this->check($stored->isEmpty());
    }
}
