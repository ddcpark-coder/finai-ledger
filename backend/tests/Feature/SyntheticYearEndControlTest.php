<?php

namespace Tests\Feature;

use App\Application\Accounting\PostJournal;
use App\Application\Accounting\SyntheticYearEndControl;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticYearEndControlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_ledger_reports_enabled'=>true]);
    }

    private function actor(int $company,string $name,array $permissions): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-year-'.$name,'name'=>'Synthetic year end']);
        foreach ($permissions as $key) {
            $p=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$p]);
        }
        $u->companies()->attach($company,['role_id'=>$role,'status'=>'active']);
        return $u->id;
    }

    private function denied(callable $fn): void
    {
        try {$fn();$this->fail('Invalid year-end evidence accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    private function journal(int $c,int $u,int $y,int $p,int $seq,string $date,array $lines,?string $ref=null,bool $post=true): int
    {
        $id=DB::table('journals')->insertGetId(['company_id'=>$c,'fiscal_year_id'=>$y,'accounting_period_id'=>$p,
            'number'=>'SYN-GL-J-'.$seq,'posting_date'=>$date,'document_ref'=>$ref,
            'description'=>'Synthetic isolated ledger journal','status'=>'draft','created_by'=>$u]);
        foreach ($lines as $i=>[$account,$d,$cr]) DB::table('journal_entries')->insert([
            'journal_id'=>$id,'line_no'=>$i+1,'account_id'=>$account,'debit'=>$d,'credit'=>$cr]);
        if ($post) app(PostJournal::class)->execute($id,$u);
        return $id;
    }

    public function test_profit_transfer_and_exact_opening_verification(): void
    {
        $c=Company::create(['name'=>'Synthetic ledger report 1','country_code'=>'SI','active'=>true])->id;
        $other=Company::create(['name'=>'Synthetic ledger report 2','country_code'=>'SI','active'=>true])->id;
        $u=$this->actor($c,'writer',['ledger.read','ledger.post','ledger.close_period']);
        $reader=$this->actor($c,'reader',['ledger.read']);
        $foreign=$this->actor($other,'foreign',['ledger.read','ledger.close_period']);
        $years=[];$periods=[];
        foreach ([2026,2027] as $year) {
            $years[]=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
            $periods[]=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>end($years),
                'period_no'=>1,'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','status'=>'open']);
        }
        [$y,$next]=$years;[$p,$np]=$periods;
        $a=[];
        foreach (['bank','capital','retained','revenue','expense','payable'] as $i=>$type) {
            $code=(string)(1000+$i);
            $a[$type]=DB::table('accounts')->insertGetId(['company_id'=>$c,'code'=>$code,
                'name'=>'Synthetic account '.$code,'type'=>'synthetic_'.(in_array($type,['capital','retained'],true)?'equity':$type)]);
        }
        $this->journal($c,$u,$y,$p,1,'2026-01-01',[[$a['bank'],1000,0],[$a['capital'],0,1000]]);
        $this->journal($c,$u,$y,$p,2,'2026-11-01',[[$a['bank'],100,0],[$a['revenue'],0,100]]);
        $expense=$this->journal($c,$u,$y,$p,3,'2026-12-01',[[$a['expense'],50,0],[$a['payable'],0,50]]);
        $draft=$this->journal($c,$u,$y,$p,4,'2026-12-31',[[$a['bank'],1,0],[$a['revenue'],0,1]],null,false);
        $s=app(SyntheticYearEndControl::class);$args=[$c,$u,$y,$next,$a['retained']];
        $this->denied(fn()=>$s->preview(...$args)); // period still open
        DB::table('accounting_periods')->where('id',$p)->update(['status'=>'closed']);
        $this->denied(fn()=>$s->preview(...$args)); // draft still present
        DB::table('journals')->where('id',$draft)->delete();
        $this->denied(fn()=>$s->preview($c,$reader,$y,$next,$a['retained']));
        $this->denied(fn()=>$s->preview($c,$foreign,$y,$next,$a['retained']));
        $this->denied(fn()=>$s->preview($c,$u,$y,$next,$a['revenue']));
        $r=$s->preview(...$args);
        $this->assertSame(5000,$r['profitCents']);
        $this->assertSame(['debitCents'=>10000,'creditCents'=>10000],$r['closingTotals']);
        $this->assertSame(['debitCents'=>110000,'creditCents'=>110000],$r['openingTotals']);
        $lines=array_column($r['closingLines'],null,'accountId');
        $this->assertSame(10000,$lines[$a['revenue']]['debitCents']);
        $this->assertSame(5000,$lines[$a['expense']]['creditCents']);
        $this->assertSame(5000,$lines[$a['retained']]['creditCents']);
        $opening=array_column($r['openingLines'],null,'accountId');
        $this->assertSame(5000,$opening[$a['retained']]['creditCents']);
        $this->assertArrayNotHasKey($a['revenue'],$opening);
        $this->assertArrayNotHasKey($a['expense'],$opening);
        $this->assertFalse($r['postingAllowed']);
        $this->assertSame($r,$s->preview(...$args));
        // A loss reverses the retained-earnings side. This is a separate synthetic fixture mutation.
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',1)->update(['debit'=>150]);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',2)->update(['credit'=>150]);
        $loss=$s->preview(...$args);
        $this->assertSame(-5000,$loss['profitCents']);
        $this->assertSame(5000,array_column($loss['openingLines'],null,'accountId')[$a['retained']]['debitCents']);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',1)->update(['debit'=>50]);
        DB::table('journal_entries')->where('journal_id',$expense)->where('line_no',2)->update(['credit'=>50]);
        DB::table('accounts')->where('id',$a['payable'])->update(['requires_open_item'=>true]);
        $this->denied(fn()=>$s->preview(...$args));
        DB::table('accounts')->where('id',$a['payable'])->update(['requires_open_item'=>false]);
        $this->assertSame($r,$s->preview(...$args));
        // Simulate a closed source fixture without enabling any actual year-close operation.
        DB::table('fiscal_years')->where('id',$y)->update(['status'=>'closed']);
        $closed=$s->preview(...$args);
        $this->assertNotSame($r['snapshot'],$closed['snapshot']);
        $id=$this->journal($c,$u,$next,$np,5,'2027-01-01',[
            [$a['bank'],1100,0],[$a['capital'],0,1000],[$a['retained'],0,50],[$a['payable'],0,50]],'SYN-GL-OPEN-'.$y);
        $this->denied(fn()=>$s->preview(...$args));
        $this->denied(fn()=>$s->verifyOpening(...[...$args,$id,$r['snapshot']]));
        $v=$s->verifyOpening(...[...$args,$id,$closed['snapshot']]);
        $this->assertTrue($v['fixtureOpeningMatched']);
        $this->assertSame($closed,$v['plan']);
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',3)->update(['credit'=>49]);
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',4)->update(['credit'=>51]);
        $this->denied(fn()=>$s->verifyOpening(...[...$args,$id,$closed['snapshot']]));
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',3)->update(['credit'=>50]);
        DB::table('journal_entries')->where('journal_id',$id)->where('line_no',4)->update(['credit'=>50]);
        $this->assertSame($v,$s->verifyOpening(...[...$args,$id,$closed['snapshot']]));
        $this->assertDatabaseCount('journals',4);
        $this->assertDatabaseCount('audit_logs',4);
        config(['finai.synthetic_ledger_reports_enabled'=>false]);
        $this->denied(fn()=>$s->verifyOpening(...[...$args,$id,$closed['snapshot']]));
    }
}
