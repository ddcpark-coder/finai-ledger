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
        $this->require(Schema::hasTable('qa_payroll_periods') &&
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

    private function plan(int $company,int $employee,int $year,string $month,array $days,int $rate,int $factor): array
    {
        $calculation=$this->control->preview('SYN-COMPANY-'.$company,'SYN-EMPLOYEE-'.$employee,$month,$days,$rate,$factor);
        $p=['companyId'=>$company,'employeeId'=>$employee,'yearId'=>$year,'calculation'=>$calculation];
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
            $this->require((int)$row->employee_id!==$actor && hash_equals($row->snapshot,$expected));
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
                (int)$row->approver_id!==(int)$row->employee_id &&
                $this->audit($company,(int)$row->approver_id,$id,'synthetic_payroll.decided',
                    ['snapshot'=>$row->snapshot,'decision'=>'approved']));
            return $p+['id'=>$id,'snapshot'=>$row->snapshot,'status'=>'approved','approverId'=>(int)$row->approver_id];
        });
    }
}
