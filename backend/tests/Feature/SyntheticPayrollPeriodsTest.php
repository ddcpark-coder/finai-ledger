<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticPayrollPeriods;
use App\Application\Accounting\PostJournal;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticPayrollPeriodsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_ledger_reports_enabled'=>true]);
        $this->artisan('migrate',['--path'=>'tests/fixtures/payroll-migrations/2026_12_08_000001_create_qa_payroll_periods.php',
            '--force'=>true])->assertExitCode(0);
    }

    private function actor(int $company,string $name,array $permissions): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-payroll-'.$name,'name'=>'Synthetic payroll']);
        foreach (array_merge(['ledger.read'],$permissions) as $key) {
            $p=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$p]);
        }
        $u->companies()->attach($company,['role_id'=>$role,'status'=>'active']);
        return $u->id;
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Invalid payroll evidence accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    public function test_independent_approval_and_fail_closed_read(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 71','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 72','country_code'=>'SI','active'=>true])->id;
        $employee=$this->actor($c,'payroll-employee',['hr.qa.submit','hr.qa.approve']);
        $approver=$this->actor($c,'payroll-approver',['hr.qa.approve','hr.qa.read']);
        $source=$this->actor($c,'payroll-source',['hr.qa.source','hr.qa.approve']);
        $poster=$this->actor($c,'payroll-poster',['ledger.post']);
        $foreign=$this->actor($other,'payroll-foreign',['hr.qa.approve','hr.qa.read']);
        $y=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$y,'period_no'=>1,'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31','status'=>'open']);
        $expense=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>'7100','name'=>'Synthetic account 7100','type'=>'synthetic_expense']);
        $liability=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>'7101','name'=>'Synthetic account 7101','type'=>'synthetic_liability']);
        $days=[];
        for ($i=1;$i<=30;$i++) $days[]=['company'=>'SYN-COMPANY-'.$c,'employee'=>'SYN-EMPLOYEE-'.$employee,
            'date'=>sprintf('2026-11-%02d',$i),'scheduledMinutes'=>480,'regularMinutes'=>420,
            'paidAbsenceMinutes'=>30,'unpaidAbsenceMinutes'=>30,'overtimeMinutes'=>0];
        $s=app(SyntheticPayrollPeriods::class);
        $schedule=array_fill(0,30,480);
        $this->denied(fn()=>$s->submit($c,$employee,$y,'2026-11',$days,1000,15000));
        $this->denied(fn()=>$s->registerSource($c,$employee,$employee,$y,'2026-11',$schedule,1000,15000));
        $this->assertFalse($s->registerSource($c,$source,$employee,$y,'2026-11',$schedule,1000,15000)['replayed']);
        $this->assertTrue($s->registerSource($c,$source,$employee,$y,'2026-11',$schedule,1000,15000)['replayed']);
        $this->denied(fn()=>$s->registerSource($c,$source,$employee,$y,'2026-11',$schedule,1001,15000));
        $this->denied(fn()=>$s->submit($c,$employee,$y,'2026-11',$days,1001,15000));
        $changed=$days;
        $changed[0]['scheduledMinutes']=481;
        $changed[0]['regularMinutes']=421;
        $this->denied(fn()=>$s->submit($c,$employee,$y,'2026-11',$changed,1000,15000));
        $preview=$s->submit($c,$employee,$y,'2026-11',$days,1000,15000);
        $this->assertSame(225000,$preview['calculation']['illustrativeGrossCents']);
        $this->assertDatabaseCount('qa_payroll_periods',0);
        $this->denied(fn()=>$s->submit($c,$employee,$y,'2026-11',$days,1000,15000,str_repeat('0',64)));
        $submitted=$s->submit($c,$employee,$y,'2026-11',$days,1000,15000,$preview['snapshot']);
        $id=$submitted['id'];$hash=$submitted['snapshot'];
        $this->assertTrue($s->submit($c,$employee,$y,'2026-11',array_reverse($days),1000,15000,$hash)['replayed']);
        $this->denied(fn()=>$s->approved($c,$approver,$y,'2026-11',$id));
        $this->denied(fn()=>$s->decide($c,$employee,$y,'2026-11',$id,$hash,'approved'));
        $this->denied(fn()=>$s->decide($c,$source,$y,'2026-11',$id,$hash,'approved'));
        $this->denied(fn()=>$s->decide($c,$foreign,$y,'2026-11',$id,$hash,'approved'));
        $this->denied(fn()=>$s->decide($c,$approver,$y,'2026-11',$id,str_repeat('0',64),'approved'));
        $this->assertFalse($s->decide($c,$approver,$y,'2026-11',$id,$hash,'approved')['replayed']);
        $this->assertTrue($s->decide($c,$approver,$y,'2026-11',$id,$hash,'approved')['replayed']);
        $this->denied(fn()=>$s->decide($c,$approver,$y,'2026-11',$id,$hash,'rejected'));
        $this->assertSame($approver,$s->approved($c,$approver,$y,'2026-11',$id)['approverId']);
        $this->denied(fn()=>$s->approved($c,$employee,$y,'2026-11',$id));
        $this->assertDatabaseCount('audit_logs',3);
        $this->assertDatabaseCount('journals',0);
        $this->assertSame('awaiting_journal',$s->reconcile($c,$approver,$y,'2026-11',$id,$expense,$liability)['status']);
        $j=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$y,'accounting_period_id'=>$period,
            'number'=>'SYN-GL-J-71','posting_date'=>'2026-11-30','description'=>'Synthetic isolated ledger journal',
            'document_ref'=>'SYN-PAYROLL-'.$id,'status'=>'draft','created_by'=>$poster]);
        DB::table('journal_entries')->insert([
            ['journal_id'=>$j,'line_no'=>1,'account_id'=>$expense,'debit'=>2250,'credit'=>0],
            ['journal_id'=>$j,'line_no'=>2,'account_id'=>$liability,'debit'=>0,'credit'=>2250],
        ]);
        $this->denied(fn()=>$s->reconcile($c,$approver,$y,'2026-11',$id,$expense,$liability));
        app(PostJournal::class)->execute($j,$poster);
        $matched=$s->reconcile($c,$approver,$y,'2026-11',$id,$expense,$liability);
        $this->assertSame('journal_matched',$matched['status']);
        $this->assertSame($j,$matched['journalId']);
        $this->assertSame(225000,$matched['grossCents']);
        $this->assertFalse($matched['postingAllowed']);
        $this->denied(fn()=>$s->reconcile($c,$approver,$y,'2026-11',$id,$liability,$expense));
        DB::table('audit_logs')->where('event_type','synthetic_payroll.source')->delete();
        $this->denied(fn()=>$s->approved($c,$approver,$y,'2026-11',$id));
        DB::table('audit_logs')->where('event_type','synthetic_payroll.decided')->delete();
        $this->denied(fn()=>$s->approved($c,$approver,$y,'2026-11',$id));
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->submit($c,$employee,$y,'2026-11',$days,1000,15000));
    }
}
