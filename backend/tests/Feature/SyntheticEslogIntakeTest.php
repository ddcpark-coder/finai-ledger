<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticEslogIntake;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Fixtures\SyntheticEslogFixture;

final class SyntheticEslogIntakeTest extends TestCase
{
    use SyntheticEslogFixture;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php','2026_11_02_000004_create_incoming_invoice_tables.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_eslog_intake_enabled'=>true]);
    }

    private function actor(int $company,string $name,array $permissions): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-eslog-'.$name,'name'=>'Synthetic e-SLOG']);
        foreach ($permissions as $key) {
            $p=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$p]);
        }
        $u->companies()->attach($company,['role_id'=>$role,'status'=>'active']);
        return $u->id;
    }

    private function rejected(callable $fn): void
    {
        try {$fn();$this->fail('Invalid e-SLOG intake accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    public function test_reviewed_import_and_exact_replay_on_canonical_tables(): void
    {
        $c=Company::create(['name'=>'Synthetic e-SLOG partner 2','country_code'=>'SI','active'=>true])->id;
        $foreign=Company::create(['name'=>'Synthetic e-SLOG partner 3','country_code'=>'SI','active'=>true])->id;
        $actor=$this->actor($c,'writer',['invoices.read','invoices.write']);
        $reader=$this->actor($c,'reader',['invoices.read']);
        $other=$this->actor($foreign,'foreign',['invoices.read','invoices.write']);
        $partner=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic e-SLOG partner 1']);
        DB::table('partners')->insert(['company_id'=>$foreign,'name'=>'Synthetic e-SLOG partner 1']);
        $s=app(SyntheticEslogIntake::class);$xml=$this->fixture();
        $this->rejected(fn()=>$s->intake($c,$reader,$xml));
        $this->rejected(fn()=>$s->intake($c,$other,$xml));
        $this->rejected(fn()=>$s->intake($foreign,$other,$xml));
        $p=$s->intake($c,$actor,$xml);
        $this->assertSame('ready_for_review',$p['status']);
        $this->assertSame($p,$s->intake($c,$actor,$xml));
        $this->assertSame($partner,$p['plan']['partnerId']);
        $this->assertSame([2200,475,1,0],array_column($p['plan']['allocatedLines'],'taxCents'));
        $this->assertSame(2676,array_sum(array_column($p['plan']['allocatedLines'],'taxCents')));
        $this->assertFalse($p['plan']['postingAllowed']);
        $this->assertDatabaseCount('incoming_invoices',0);
        $this->rejected(fn()=>$s->intake($c,$actor,$xml,'apply',str_repeat('0',64)));
        $dup=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic e-SLOG partner 1']);
        $this->rejected(fn()=>$s->intake($c,$actor,$xml,'apply',$p['plan']['snapshot']));
        DB::table('partners')->where('id',$dup)->delete();
        $r=$s->intake($c,$actor,$xml,'apply',$p['plan']['snapshot']);
        $this->assertSame('imported',$r['status']);
        $this->assertDatabaseHas('incoming_invoices',['id'=>$r['invoiceId'],'company_id'=>$c,'partner_id'=>$partner,
            'source_type'=>'synthetic_eslog_qa','status'=>'qa_received','journal_id'=>null]);
        $this->assertDatabaseHas('documents',['id'=>$r['documentId'],'storage_disk'=>'synthetic_eslog_qa','status'=>'qa_only']);
        $this->assertDatabaseCount('incoming_invoice_lines',4);
        $this->assertDatabaseCount('document_extractions',1);
        $this->assertDatabaseCount('accounting_proposals',0);
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseCount('audit_logs',1);
        $replay=$s->intake($c,$actor,$xml,'apply',$p['plan']['snapshot']);
        $this->assertSame('already_imported',$replay['status']);
        $this->assertSame($r['invoiceId'],$replay['invoiceId']);
        $this->assertSame($replay,$s->intake($c,$actor,$xml));
        // Same business identity but different bytes is blocked, even with identical parsed meaning.
        $this->rejected(fn()=>$s->intake($c,$actor,str_replace('><',">\n<",$xml)));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$r['invoiceId'])->where('line_no',3)
            ->update(['tax_amount'=>0]);
        $this->rejected(fn()=>$s->intake($c,$actor,$xml,'apply',$p['plan']['snapshot']));
        DB::table('incoming_invoice_lines')->where('incoming_invoice_id',$r['invoiceId'])->where('line_no',3)
            ->update(['tax_amount'=>'0.01']);
        $this->assertSame($replay,$s->intake($c,$actor,$xml));
        $this->assertDatabaseCount('incoming_invoices',1);
        $this->assertDatabaseCount('documents',1);
        $this->assertDatabaseCount('audit_logs',1);
        config(['finai.synthetic_eslog_intake_enabled'=>false]);
        $this->rejected(fn()=>$s->intake($c,$actor,$xml));
    }
}
