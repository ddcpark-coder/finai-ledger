<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticEslogIssuedExport;
use App\Application\Accounting\SyntheticEslogIntake;
use App\Domain\Accounting\SyntheticEslogInvoice;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Fixtures\SyntheticEslogFixture;

final class SyntheticEslogIssuedExportTest extends TestCase
{
    use SyntheticEslogFixture;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php','2026_11_02_000004_create_incoming_invoice_tables.php',
            '2026_11_02_000006_create_issued_invoice_tables.php'] as $m)
            $this->artisan('migrate',['--path'=>'database/migrations/'.$m,'--force'=>true])->assertExitCode(0);
        config(['finai.synthetic_eslog_intake_enabled'=>true]);
    }

    private function actor(int $company,string $name,array $permissions): int
    {
        $u=User::create(['name'=>$name,'email'=>$name.'@example.test','password'=>'synthetic-not-for-login','active'=>true]);
        $u->forceFill(['email_verified_at'=>now()])->save();
        $role=DB::table('roles')->insertGetId(['key'=>'qa-eslog-export-'.$name,'name'=>'Synthetic e-SLOG']);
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
        try {$fn();$this->fail('Invalid e-SLOG export accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    public function test_issued_source_roundtrip_to_isolated_buyer_and_stale_export_guard(): void
    {
        $seller=Company::create(['name'=>'Synthetic e-SLOG partner 1','country_code'=>'SI','active'=>true])->id;
        $buyer=Company::create(['name'=>'Synthetic e-SLOG partner 2','country_code'=>'SI','active'=>true])->id;
        $actor=$this->actor($seller,'seller',['invoices.read','invoices.write']);
        $reader=$this->actor($seller,'reader',['invoices.read']);
        $receiver=$this->actor($buyer,'buyer',['invoices.read','invoices.write']);
        $partner=DB::table('partners')->insertGetId(['company_id'=>$seller,'name'=>'Synthetic e-SLOG partner 2']);
        DB::table('partners')->insert(['company_id'=>$buyer,'name'=>'Synthetic e-SLOG partner 1']);
        $id=DB::table('issued_invoices')->insertGetId(['company_id'=>$seller,'partner_id'=>$partner,
            'number'=>'SYN-ESL-1','status'=>'issued','external_ref'=>'synthetic_eslog_qa','created_by'=>$actor,
            'issued_by'=>$actor,'issued_at'=>now(),'issue_date'=>'2026-12-01','service_date'=>'2026-11-30',
            'due_date'=>'2026-12-31','currency'=>'EUR','net_amount'=>'150.06','tax_amount'=>'26.76','gross_amount'=>'176.82']);
        foreach ([
            [1,'2.5','40.00','100.00',22,'22.00','122.00'],
            [2,'1','50.00','50.00',9.5,'4.75','54.75'],
            [3,'1','0.03','0.03',22,'0.01','0.04'],
            [4,'1','0.03','0.03',22,'0.00','0.03'],
        ] as [$no,$qty,$price,$net,$rate,$tax,$gross]) DB::table('issued_invoice_lines')->insert([
            'issued_invoice_id'=>$id,'line_no'=>$no,'description'=>'Synthetic item '.$no,'quantity'=>$qty,
            'unit_price'=>$price,'net_amount'=>$net,'tax_rate'=>$rate,'tax_amount'=>$tax,'gross_amount'=>$gross]);
        $s=app(SyntheticEslogIssuedExport::class);
        $r=$s->preview($seller,$actor,$id);
        $this->assertSame(17682,$r['grossCents']);
        $this->assertSame($r,$s->preview($seller,$actor,$id));
        $this->assertSame(hash('sha256',$r['qaXml']),$r['xmlSha256']);
        $this->assertSame(SyntheticEslogInvoice::parse($this->fixture()),SyntheticEslogInvoice::parse($r['qaXml']));
        $this->assertFalse($r['officialSchemaValidated']);$this->assertFalse($r['deliveryAllowed']);
        $this->assertSame($r['qaXml'],$s->exportQaXml($seller,$actor,$id,$r['snapshot']));
        $this->denied(fn()=>$s->preview($seller,$reader,$id));
        $this->denied(fn()=>$s->preview($buyer,$receiver,$id));
        $this->denied(fn()=>$s->preview($seller,$receiver,$id));
        $this->denied(fn()=>$s->exportQaXml($seller,$actor,$id,str_repeat('0',64)));
        $this->assertDatabaseCount('invoice_artifacts',0);
        $this->assertDatabaseCount('invoice_deliveries',0);
        $this->assertDatabaseCount('audit_logs',0);
        // Same category total but a different tie-break allocation must be rejected.
        DB::table('issued_invoice_lines')->where('issued_invoice_id',$id)->where('line_no',3)
            ->update(['tax_amount'=>0,'gross_amount'=>'0.03']);
        DB::table('issued_invoice_lines')->where('issued_invoice_id',$id)->where('line_no',4)
            ->update(['tax_amount'=>'0.01','gross_amount'=>'0.04']);
        $this->denied(fn()=>$s->preview($seller,$actor,$id));
        DB::table('issued_invoice_lines')->where('issued_invoice_id',$id)->where('line_no',3)
            ->update(['tax_amount'=>'0.01','gross_amount'=>'0.04']);
        DB::table('issued_invoice_lines')->where('issued_invoice_id',$id)->where('line_no',4)
            ->update(['tax_amount'=>0,'gross_amount'=>'0.03']);
        DB::table('issued_invoices')->where('id',$id)->update(['due_date'=>'2027-01-02']);
        $this->denied(fn()=>$s->exportQaXml($seller,$actor,$id,$r['snapshot']));
        DB::table('issued_invoices')->where('id',$id)->update(['due_date'=>'2026-12-31','status'=>'draft']);
        $this->denied(fn()=>$s->preview($seller,$actor,$id));
        DB::table('issued_invoices')->where('id',$id)->update(['status'=>'issued']);
        $this->assertSame($r,$s->preview($seller,$actor,$id));
        $intake=app(SyntheticEslogIntake::class);
        $p=$intake->intake($buyer,$receiver,$r['qaXml']);
        $this->assertSame($r['roundtripSnapshot'],$p['plan']['invoice']['snapshot']);
        $this->assertSame(array_column($r['sourceLines'],'taxCents'),array_column($p['plan']['allocatedLines'],'taxCents'));
        $applied=$intake->intake($buyer,$receiver,$r['qaXml'],'apply',$p['plan']['snapshot']);
        $this->assertDatabaseHas('incoming_invoices',['id'=>$applied['invoiceId'],'company_id'=>$buyer,'status'=>'qa_received']);
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseCount('invoice_deliveries',0);
        $this->assertDatabaseCount('audit_logs',1);
        config(['finai.synthetic_eslog_intake_enabled'=>false]);
        $this->denied(fn()=>$s->preview($seller,$actor,$id));
    }
}
