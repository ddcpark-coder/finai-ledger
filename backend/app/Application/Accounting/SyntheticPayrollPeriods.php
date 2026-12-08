<?php

declare(strict_types=1);

namespace App\Application\Accounting;

use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Isolated QA only. No payroll payment, posting, statutory calculation or public API. */
final class SyntheticPayrollPeriods
{
    public function __construct(private readonly SyntheticLedgerReports $reports,
        private readonly SyntheticPayrollControl $control) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid synthetic payroll period.');
    }

    private function authorize(int $company,int $actor,int $year,string $month,string $permission): void
    {
        $this->require(preg_match('/\A20[0-9]{2}-(0[1-9]|1[0-2])\z/D',$month)===1);
        $end=(new DateTimeImmutable($month.'-01'))->format('Y-m-t');
        $this->reports->preview($company,$actor,$year,$month.'-01',$end);
        $this->require(Schema::hasTable('qa_payroll_periods') && Schema::hasTable('qa_payroll_sources') &&
            DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
                ->join('permission_role as pr','pr.role_id','=','m.role_id')
                ->join('permissions as p','p.id','=','pr.permission_id')
                ->where('m.company_id',$company)->where('m.user_id',$actor)->where('m.status','active')
                ->where('u.active',true)->whereNotNull('u.email_verified_at')->where('p.key',$permission)->exists());
    }

    private function audit(int $company,int $actor,int $id,string $event,array $metadata,bool $write=false): bool
    {
        $data=['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>$event,
            'entity_type'=>'synthetic_payroll_period','entity_id'=>(string)$id,
            'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR)];
        if ($write) {DB::table('audit_logs')->insert($data+['created_at'=>now()]);return true;}
        return DB::table('audit_logs')->where($data)->count()===1;
    }

    /** Independent, immutable declared schedule and rate; never an actual attendance feed. */
    public function registerSource(int $company,int $actor,int $employee,int $year,string $month,
        array $scheduled,int $rate,int $factor): array
    {
        return DB::transaction(function() use($company,$actor,$employee,$year,$month,$scheduled,$rate,$factor) {
            $this->authorize($company,$actor,$year,$month,'hr.qa.source');
            $this->authorize($company,$employee,$year,$month,'hr.qa.submit');
            $this->require($actor!==$employee && array_is_list($scheduled) &&
                count($scheduled)===(int)(new DateTimeImmutable($month.'-01'))->format('t') &&
                $rate>=1 && $rate<=100000 && $factor>=10000 && $factor<=30000);
            foreach ($scheduled as $v) $this->require(is_int($v) && $v>=0 && $v<=1440);
            $plan=['companyId'=>$company,'employeeId'=>$employee,'yearId'=>$year,'month'=>$month,
                'sourceActorId'=>$actor,'scheduled'=>$scheduled,'rate'=>$rate,'factor'=>$factor];
            $hash=$this->hash($plan);
            $row=DB::table('qa_payroll_sources')->where('company_id',$company)->where('employee_id',$employee)->where('month',$month)->first();
            if ($row!==null) {
                $this->require($row->snapshot===$hash && (int)$row->source_actor_id===$actor &&
                    (int)$row->fiscal_year_id===$year && json_decode($row->plan,true,32,JSON_THROW_ON_ERROR)===$plan &&
                    $this->audit($company,$actor,(int)$row->id,'synthetic_payroll.source',['snapshot'=>$hash]));
                return $plan+['snapshot'=>$hash,'replayed'=>true];
            }
            $this->require(DB::table('qa_payroll_sources')->where('company_id',$company)->count()<100);
            $id=DB::table('qa_payroll_sources')->insertGetId(['company_id'=>$company,'employee_id'=>$employee,
                'source_actor_id'=>$actor,'fiscal_year_id'=>$year,'month'=>$month,'snapshot'=>$hash,
                'plan'=>json_encode($plan,JSON_THROW_ON_ERROR)]);
            $this->audit($company,$actor,$id,'synthetic_payroll.source',['snapshot'=>$hash],true);
            return $plan+['snapshot'=>$hash,'replayed'=>false];
        });
    }

    private function source(int $company,int $employee,int $year,string $month,array $calculation): array
    {
        $row=DB::table('qa_payroll_sources')->where('company_id',$company)->where('employee_id',$employee)
            ->where('fiscal_year_id',$year)->where('month',$month)->first();
        $this->require($row!==null && (int)$row->source_actor_id!==$employee);
        $p=['companyId'=>$company,'employeeId'=>$employee,'yearId'=>$year,'month'=>$month,
            'sourceActorId'=>(int)$row->source_actor_id,'scheduled'=>array_column($calculation['days'],'scheduledMinutes'),
            'rate'=>$calculation['hourlyCents'],'factor'=>$calculation['overtimeFactorBps']];
        $this->require($this->hash($p)===$row->snapshot && json_decode($row->plan,true,32,JSON_THROW_ON_ERROR)===$p &&
            $this->audit($company,(int)$row->source_actor_id,(int)$row->id,'synthetic_payroll.source',['snapshot'=>$row->snapshot]));
        return ['sourceActorId'=>(int)$row->source_actor_id,'sourceSnapshot'=>$row->snapshot];
    }

    private function plan(int $company,int $employee,int $year,string $month,array $days,int $rate,int $factor): array
    {
        $calculation=$this->control->preview('SYN-COMPANY-'.$company,'SYN-EMPLOYEE-'.$employee,$month,$days,$rate,$factor);
        $p=['companyId'=>$company,'employeeId'=>$employee,'yearId'=>$year,'calculation'=>$calculation]+$this->source($company,$employee,$year,$month,$calculation);
        return $p;
    }

    private function hash(array $plan): string
    {
        return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
    }

    public function submit(int $company,int $actor,int $year,string $month,array $days,int $rate,int $factor,
        ?string $expected=null): array
    {
        return DB::transaction(function() use($company,$actor,$year,$month,$days,$rate,$factor,$expected) {
            $this->authorize($company,$actor,$year,$month,'hr.qa.submit');
            $p=$this->plan($company,$actor,$year,$month,$days,$rate,$factor);$hash=$this->hash($p);
            $row=DB::table('qa_payroll_periods')->where('company_id',$company)
                ->where('employee_id',$actor)->where('month',$month)->first();
            if ($row!==null) {
                $this->require($expected!==null && hash_equals($hash,$expected) && $row->snapshot===$hash &&
                    json_decode($row->plan,true,32,JSON_THROW_ON_ERROR)===$p &&
                    $row->status==='submitted' && $row->approver_id===null &&
                    $this->audit($company,$actor,(int)$row->id,'synthetic_payroll.submitted',['snapshot'=>$hash]));
                return $p+['id'=>(int)$row->id,'snapshot'=>$hash,'replayed'=>true];
            }
            if ($expected===null) return $p+['snapshot'=>$hash];
            $this->require(hash_equals($hash,$expected) &&
                DB::table('qa_payroll_periods')->where('company_id',$company)->count()<100);
            $id=DB::table('qa_payroll_periods')->insertGetId(['company_id'=>$company,'employee_id'=>$actor,
                'fiscal_year_id'=>$year,'month'=>$month,'status'=>'submitted','snapshot'=>$hash,
                'plan'=>json_encode($p,JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
            $this->audit($company,$actor,$id,'synthetic_payroll.submitted',['snapshot'=>$hash],true);
            return $p+['id'=>$id,'snapshot'=>$hash,'replayed'=>false];
        });
    }

    private function load(int $company,int $year,int $id,string $month): array
    {
        $row=DB::table('qa_payroll_periods')->where('id',$id)->where('company_id',$company)
            ->where('fiscal_year_id',$year)->where('month',$month)->first();
        $this->require($row!==null);
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && $this->hash($p)===$row->snapshot && isset($p['calculation']));
        $v=$p['calculation'];
        $this->require($this->plan($company,(int)$row->employee_id,$year,$month,$v['days'],
            $v['hourlyCents'],$v['overtimeFactorBps'])===$p &&
            $this->audit($company,(int)$row->employee_id,$id,'synthetic_payroll.submitted',['snapshot'=>$row->snapshot]));
        return [$row,$p];
    }

    public function decide(int $company,int $actor,int $year,string $month,int $id,string $expected,string $decision): array
    {
        $this->require(in_array($decision,['approved','rejected'],true));
        return DB::transaction(function() use($company,$actor,$year,$month,$id,$expected,$decision) {
            $this->authorize($company,$actor,$year,$month,'hr.qa.approve');
            [$row,$p]=$this->load($company,$year,$id,$month);
            $this->require((int)$row->employee_id!==$actor && $p['sourceActorId']!==$actor && hash_equals($row->snapshot,$expected));
            $meta=['snapshot'=>$expected,'decision'=>$decision];
            if ($row->status===$decision) {
                $this->require((int)$row->approver_id===$actor &&
                    $this->audit($company,$actor,$id,'synthetic_payroll.decided',$meta));
                return $p+['id'=>$id,'snapshot'=>$expected,'status'=>$decision,'replayed'=>true];
            }
            $this->require($row->status==='submitted' && $row->approver_id===null &&
                DB::table('qa_payroll_periods')->where('company_id',$company)->where('id',$id)
                    ->where('status','submitted')->whereNull('approver_id')
                    ->update(['status'=>$decision,'approver_id'=>$actor,'updated_at'=>now()])===1);
            $this->audit($company,$actor,$id,'synthetic_payroll.decided',$meta,true);
            return $p+['id'=>$id,'snapshot'=>$expected,'status'=>$decision,'replayed'=>false];
        });
    }

    public function approved(int $company,int $actor,int $year,string $month,int $id): array
    {
        return DB::transaction(function() use($company,$actor,$year,$month,$id) {
            $this->authorize($company,$actor,$year,$month,'hr.qa.read');
            [$row,$p]=$this->load($company,$year,$id,$month);
            $this->require($row->status==='approved' && $row->approver_id!==null &&
                (int)$row->approver_id!==(int)$row->employee_id && (int)$row->approver_id!==$p['sourceActorId'] &&
                $this->audit($company,(int)$row->approver_id,$id,'synthetic_payroll.decided',
                    ['snapshot'=>$row->snapshot,'decision'=>'approved']));
            return $p+['id'=>$id,'snapshot'=>$row->snapshot,'status'=>'approved','approverId'=>(int)$row->approver_id];
        });
    }

    /** Read-only control of one independently posted, illustrative gross journal in the same month. */
    public function reconcile(int $company,int $actor,int $year,string $month,int $id,int $expense,int $liability): array
    {
        return DB::transaction(function() use($company,$actor,$year,$month,$id,$expense,$liability) {
            $p=$this->approved($company,$actor,$year,$month,$id);
            $r=$this->reports->preview($company,$actor,$year,$month.'-01',(new DateTimeImmutable($month.'-01'))->format('Y-m-t'));
            $a=array_column($r['trialBalance'],null,'accountId');
            $gross=$p['calculation']['illustrativeGrossCents'];
            $this->require($expense!==$liability && ($a[$expense]['type']??null)==='synthetic_expense' &&
                ($a[$liability]['type']??null)==='synthetic_liability' && $gross>0);
            $matches=DB::table('journals')->where('company_id',$company)->where('document_ref','SYN-PAYROLL-'.$id)->limit(2)->get();
            $this->require($matches->count()<=1);
            $journalId=null;
            if ($matches->count()===1) {
                $row=$matches[0];
                $j=array_column($r['journalHistory'],null,'journalId')[(int)$row->id]??null;
                $this->require($j!==null && $j['sourceStatus']==='posted' && $j['reversalOfId']===null &&
                    $row->posted_by!==null && (int)$row->posted_by!==$p['employeeId'] &&
                    (int)$row->posted_by!==$p['sourceActorId'] && (int)$row->posted_by!==$p['approverId'] && count($j['lines'])===2);
                $actual=[];
                foreach ($j['lines'] as $l) {
                    $this->require(!isset($actual[$l['accountId']]));
                    foreach (['costCenterId','taxCodeId','partnerId','counterpartyRef','openItemRef'] as $key)
                        $this->require($l[$key]===null);
                    $actual[$l['accountId']]=[$l['debitCents'],$l['creditCents']];
                }
                $this->require(($actual[$expense]??null)===[$gross,0] && ($actual[$liability]??null)===[0,$gross]);
                $journalId=$j['journalId'];
            }
            $body=['companyId'=>$company,'periodId'=>$id,'status'=>$journalId===null?'awaiting_journal':'journal_matched',
                'journalId'=>$journalId,'periodSnapshot'=>$p['snapshot'],'ledgerSnapshot'=>$r['snapshot'],
                'grossCents'=>$gross,'expenseAccountId'=>$expense,'liabilityAccountId'=>$liability,
                'syntheticOnly'=>true,'postingAllowed'=>false,'paymentAllowed'=>false,'statutoryCalculation'=>false];
            return $body+['snapshot'=>$this->hash($body)];
        });
    }
}
