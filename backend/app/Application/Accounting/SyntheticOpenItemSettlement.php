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
        $used=0;$snapshots=[];
        foreach ($rows as $r) {
            $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
            $this->require(is_array($p) && ($p['companyId']??null)===$company &&
                ($p['reference']??null)===$r->reference && ($p['item']['id']??null)===(int)$r->open_item_id &&
                ($p['payment']['id']??null)===(int)$r->payment_entry_id &&
                ($p[$key]['snapshot']??null)===$source['snapshot'] &&
                ($p['amountCents']??null)===(int)$r->cents && (int)$r->cents>0 &&
                $this->hash($p)===$r->snapshot);
            $used+=(int)$r->cents;$snapshots[]=$r->snapshot;
        }
        $limit=$source['originalCents']??$source['amountCents'];
        $this->require($used<=$limit);
        return ['used'=>$used,'remaining'=>$limit-$used,'snapshots'=>$snapshots];
    }

    /** Preview/apply one partial allocation, not an actual bank reconciliation or posting. */
    public function allocate(int $company,int $actor,int $itemId,int $paymentId,int $amount,string $reference,
        string $action,?string $expected=null): array
    {
        $this->require($amount>0 && $amount<=1000000000000 &&
            (bool)preg_match('/^SYN-SET-[0-9]{1,12}$/D',$reference) &&
            in_array($action,['preview','apply'],true) &&
            ($action==='preview'?$expected===null:($expected!==null && (bool)preg_match('/^[a-f0-9]{64}$/D',$expected))));
        return $this->transaction($company,$actor,function() use($company,$actor,$itemId,$paymentId,$amount,$reference,$action,$expected) {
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
                return json_decode($prior->plan,true,32,JSON_THROW_ON_ERROR)+['snapshot'=>$prior->snapshot,'replayed'=>true];
            }
            $period=LedgerPostingGuard::openPeriod($company,$payment['yearId'],$payment['periodId']);
            $this->require($payment['postingDate']>=$period->starts_on && $payment['postingDate']<=$period->ends_on &&
                $amount<=$ih['remaining'] && $amount<=$ph['remaining'] &&
                count($ih['snapshots'])<100 && count($ph['snapshots'])<100);
            $body=['companyId'=>$company,'reference'=>$reference,'item'=>$item,'payment'=>$payment,'amountCents'=>$amount,
                'itemHistory'=>$ih['snapshots'],'paymentHistory'=>$ph['snapshots'],
                'itemRemainingCents'=>$ih['remaining']-$amount,'paymentRemainingCents'=>$ph['remaining']-$amount,
                'syntheticOnly'=>true,'posted'=>false];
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
                foreach (DB::table('qa_open_item_allocations')->where('company_id',$company)->where('open_item_id',$id)->get() as $r) {
                    $p=json_decode($r->plan,true,32,JSON_THROW_ON_ERROR);
                    $this->require($p['payment']['postingDate']<=$date);
                }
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
}
