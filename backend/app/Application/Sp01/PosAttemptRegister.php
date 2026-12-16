<?php
declare(strict_types=1);

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Synthetic observations only. No terminal command, real payment or posting authorization. */
final class PosAttemptRegister
{
    private const ENTITY='sp01_pos_attempt';
    private const OBSERVED='sp01.pos.observed';
    private const RECONCILED='sp01.pos.reconciled';

    private function check(bool $valid): void
    {
        if (!$valid) throw new DomainException('Invalid synthetic POS attempt or evidence.');
    }

    private function guard(int $company,int $actor,string $action): void
    {
        $this->check(app()->environment('local','testing') &&
            config('finai.synthetic_commerce_staging_enabled',false));
        foreach (['orders.read','ledger.read'] as $permission) {
            CompanyWorkflowAccess::requirePermission($company,$actor,$permission);
        }
        if ($action==='observe') CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
        if ($action==='reconcile') CompanyWorkflowAccess::requirePermission($company,$actor,'orders.approve');
    }

    private function key(mixed $value): string
    {
        $this->check(is_string($value) && preg_match('/^SYN-[A-Z0-9_-]{1,48}$/D',$value)===1);
        return $value;
    }

    private function rows(int $company,string $attempt)
    {
        return DB::table('audit_logs')->where('company_id',$company)->where('entity_type',self::ENTITY)
            ->where('entity_id',$attempt)->orderBy('id');
    }

    private function digest(int $company,int $actor,string $attempt,string $event,array $body): string
    {
        return hash('sha256',json_encode([$company,$actor,$attempt,$event,$body],JSON_THROW_ON_ERROR));
    }

    private function append(int $company,int $actor,string $attempt,string $event,array $body): void
    {
        $metadata=$body+['digest'=>$this->digest($company,$actor,$attempt,$event,$body)];
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,
            'entity_type'=>self::ENTITY,'entity_id'=>$attempt,'event_type'=>$event,
            'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }

    private function terminal(string $outcome): bool
    {
        return in_array($outcome,['approved','declined','cancelled'],true);
    }

    private function read(int $company,string $attempt): ?array
    {
        $rows=$this->rows($company,$attempt)->limit(3)->get();
        if ($rows->isEmpty()) return null;
        $this->check($rows->count()<=2);
        $history=[];
        foreach ($rows as $index=>$row) {
            $event=$index===0?self::OBSERVED:self::RECONCILED;
            $actor=(int)$row->actor_user_id;
            $data=json_decode($row->metadata ?? '',true);
            $this->check($row->entity_id===$attempt && $row->event_type===$event && $actor>0 &&
                is_array($data) && is_string($data['digest'] ?? null));
            $digest=$data['digest'];
            unset($data['digest']);
            $outcome=$data['outcome'] ?? null;
            $this->check(is_string($outcome));
            $decision=PosFailureContract::decision($outcome);
            if ($index===0) {
                $this->check(count($data)===2 && array_key_exists('amount_cents',$data) &&
                    is_int($data['amount_cents']) && $data['amount_cents']>=1 && $data['amount_cents']<=1000000000);
            } else {
                $initial=$history[0];
                $this->check(count($data)===3 && array_key_exists('evidence',$data) && array_key_exists('previous',$data) &&
                    $actor!==$initial['actor'] && $initial['next_action']!=='close_attempt' &&
                    $this->terminal($outcome) &&
                    ($initial['outcome']!=='approved' || $outcome==='approved') &&
                    $data['previous']===$initial['digest']);
                $this->key($data['evidence']);
            }
            $data=$index===0?['amount_cents'=>$data['amount_cents'],'outcome'=>$outcome]:
                ['outcome'=>$outcome,'evidence'=>$data['evidence'],'previous'=>$data['previous']];
            $this->check(hash_equals($this->digest($company,$actor,$attempt,$event,$data),$digest));
            $history[]=$data+['actor'=>$actor,'digest'=>$digest,'next_action'=>$decision['next_action']];
        }
        $first=$history[0];
        $last=$history[count($history)-1];
        $status=count($history)===2?($last['outcome']==='approved'?'synthetic_approval_verified':'closed'):
            ($first['next_action']==='close_attempt'?'closed':'pending_review');
        return ['attempt'=>$attempt,'amount_cents'=>$first['amount_cents'],'initial_outcome'=>$first['outcome'],
            'outcome'=>$last['outcome'],'status'=>$status,'history'=>$history,
            'next_action'=>$status==='pending_review'?$first['next_action']:'none',
            'demo_only'=>true,'automatic_payment_retry'=>false,'posting_authorized'=>false];
    }

    public function run(int $company,int $actor,array $input,string $action): array
    {
        $this->check(in_array($action,['observe','reconcile','show'],true));
        $this->guard($company,$actor,$action);
        $fields=match($action) {
            'observe'=>['attempt','amount_cents','outcome'],
            'reconcile'=>['attempt','outcome','evidence'],
            'show'=>['attempt'],
        };
        $this->check(count($input)===count($fields) && !array_diff(array_keys($input),$fields));
        $attempt=$this->key($input['attempt'] ?? null);
        return DB::transaction(function () use ($company,$actor,$action,$input,$attempt) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            $this->guard($company,$actor,$action);
            $current=$this->read($company,$attempt);
            if ($action==='show') {
                $this->check($current!==null);
                return $current;
            }
            $outcome=$input['outcome'] ?? null;
            $this->check(is_string($outcome));
            PosFailureContract::decision($outcome);
            if ($action==='observe') {
                $amount=$input['amount_cents'] ?? null;
                $this->check(is_int($amount) && $amount>=1 && $amount<=1000000000);
                if ($current) {
                    $this->check($current['amount_cents']===$amount && $current['initial_outcome']===$outcome);
                    return $current;
                }
                $this->append($company,$actor,$attempt,self::OBSERVED,['amount_cents'=>$amount,'outcome'=>$outcome]);
            } else {
                $evidence=$this->key($input['evidence'] ?? null);
                $this->check($current!==null && $this->terminal($outcome));
                $first=$current['history'][0];
                if (count($current['history'])===2) {
                    $last=$current['history'][1];
                    $this->check($last['actor']===$actor && $last['outcome']===$outcome && $last['evidence']===$evidence);
                    return $current;
                }
                $this->check($current['status']==='pending_review' && $first['actor']!==$actor &&
                    ($first['outcome']!=='approved' || $outcome==='approved'));
                $this->append($company,$actor,$attempt,self::RECONCILED,
                    ['outcome'=>$outcome,'evidence'=>$evidence,'previous'=>$first['digest']]);
            }
            return $this->read($company,$attempt);
        });
    }

    /** Validate the same audit chains after restoring the integrated QA package. */
    public function verifyAll(int $company,int $actor): void
    {
        $this->guard($company,$actor,'show');
        $keys=DB::table('audit_logs')->where('company_id',$company)->where('entity_type',self::ENTITY)
            ->distinct()->limit(10001)->pluck('entity_id');
        $this->check($keys->count()<=10000);
        foreach ($keys as $key) $this->check($this->read($company,$this->key($key))!==null);
    }
}
