<?php
namespace Tests\Feature;
use App\Application\Sp01\UnifiedFinancialPreview;
use App\Application\Sp01\StockLedger;
use App\Application\Sp01\FinanceBook;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use DomainException;
final class Sp01UnifiedPreviewTest extends TestCase
{
    public function testDatabasePreviewAndTenantIsolation(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        config()->set('finai.synthetic_commerce_staging_enabled',true);
        $c=Company::query()->create(['name'=>'Synthetic preview','active'=>true]);
        $other=Company::query()->create(['name'=>'Other synthetic','active'=>true]);
        $u=User::query()->create(['name'=>'Preview','email'=>'preview@example.test','password'=>'synthetic-only-test-password','active'=>true]);
        $role=DB::table('roles')->insertGetId(['key'=>'sp01-preview-'.$u->id,'name'=>'Preview','system'=>true]);
        foreach (['orders.read','orders.write','ledger.read','ledger.post'] as $key) {
            $pid=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$pid]);
        }
        $u->companies()->attach($c->id,['role_id'=>$role,'status'=>'active','joined_at'=>now()]);
        try {
            app(StockLedger::class)->receive($c->id,$u->id,'R1','A','L1',2,5000);
            self::fail('Unverified actor must be denied.');
        } catch (DomainException $e) {
            self::assertSame('Company permission required.', $e->getMessage());
            $this->assertDatabaseCount('sp01_movements', 0);
        }
        self::assertTrue($u->markEmailAsVerified());
        $period=now()->format('Y-m');
        app(StockLedger::class)->receive($c->id,$u->id,'R1','A','L1',2,5000);
        app(FinanceBook::class)->run($c->id,$u->id,['period'=>$period,'document'=>'P1','kind'=>'received','net_cents'=>10000,'tax_cents'=>2200],'sp01.invoice');
        $links=[['stock'=>'R1','invoice'=>'P1']];
        $preview=app(UnifiedFinancialPreview::class);
        $before=DB::table('sp01_journal')->count();
        $r=$preview->report($c->id,$u->id,$period,$links);
        self::assertSame(10000,$r['assets']['inventory']);
        self::assertSame(12200,$r['open_items']['payable']);
        self::assertSame(0,$r['result_cents']);
        self::assertFalse($r['persistent']);
        self::assertSame($before,DB::table('sp01_journal')->count());
        $this->expectException(DomainException::class);
        $preview->report($other->id,$u->id,$period,$links);
    }
}
