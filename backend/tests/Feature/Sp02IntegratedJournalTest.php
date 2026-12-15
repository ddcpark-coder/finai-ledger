<?php
declare(strict_types=1);
namespace Tests\Feature;

use App\Application\Accounting\ReverseJournal;
use App\Application\Sp01\{StockLedger,CommerceEngine,MaterialPlan,WorkDocument,Procurement,ProductionOrder,LedgerArchive,
    FinanceBook,BankBook,UnifiedFinancialPreview,UnifiedJournal,FullRecovery};
use App\Models\{Company,User};
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use DomainException;

final class Sp02IntegratedJournalTest extends TestCase
{
    private int $c;
    private int $a;
    private User $user;
    private string $m;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['database/migrations/2026_11_01_000002_create_accounting_core_tables.php','database/sp01','database/sp02'] as $path) {
            $this->artisan('migrate',['--path'=>$path,'--force'=>true])->assertExitCode(0);
        }
        config()->set('finai.synthetic_commerce_staging_enabled',true);
        $this->m=now()->format('Y-m');
        $this->c=Company::create(['name'=>'Synthetic factory','active'=>true])->id;
        $this->user=$this->member('writer',true);
        $this->a=$this->user->id;
        $year=DB::table('fiscal_years')->insertGetId(['company_id'=>$this->c,'year'=>now()->year,
            'starts_on'=>now()->format('Y-01-01'),'ends_on'=>now()->format('Y-12-31')]);
        DB::table('accounting_periods')->insert(['fiscal_year_id'=>$year,'period_no'=>now()->month,
            'starts_on'=>$this->m.'-01','ends_on'=>now()->format('Y-m-t')]);
        foreach (['receivable','payable','inventory','cost_of_sales','revenue','bank','input_tax','output_tax',
            'expense','customer_advances','labor_accrual','overhead_accrual','wip'] as $name) {
            DB::table('accounts')->insert(['company_id'=>$this->c,'code'=>'SP02:'.$name,'name'=>$name,
                'type'=>'sp02_'.$name,'requires_open_item'=>in_array($name,['receivable','payable'],true)]);
        }
    }

    private function member(string $login,bool $post): User
    {
        $u=User::create(['name'=>$login,'email'=>$login.'@example.test','password'=>bin2hex(random_bytes(24)),'active'=>true]);
        $u->markEmailAsVerified();
        $role=DB::table('roles')->insertGetId(['key'=>'sp02-'.$u->id,'name'=>$login,'system'=>true]);
        foreach (array_merge(['orders.read','orders.write','ledger.read'],$post?['ledger.post','ledger.close_period']:[]) as $key) {
            $pid=DB::table('permissions')->where('key',$key)->value('id') ??
                DB::table('permissions')->insertGetId(compact('key')+['name'=>$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$pid]);
        }
        $u->companies()->attach($this->c,['role_id'=>$role,'status'=>'active','joined_at'=>now()]);
        return $u;
    }

    private function denied(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected rejection.');
        } catch (DomainException $e) {
            self::assertNotEmpty($e->getMessage());
        }
    }

    private function invoice(string $document,string $kind,int $net,array $extra=[]): array
    {
        return app(FinanceBook::class)->run($this->c,$this->a,$extra+compact('document','kind')+
            ['net_cents'=>$net,'vat_bps'=>2200,'period'=>$this->m],'sp01.invoice');
    }

    private function preview(array $links=[]): array
    {
        return app(UnifiedFinancialPreview::class)->report($this->c,$this->a,$this->m,$links);
    }

    private function commitBatch(array $links=[],?string $digest=null,bool $close=false): array
    {
        return app(UnifiedJournal::class)->run($this->c,$this->a,$this->m,$links,$digest ?? $this->preview($links)['digest'],$close);
    }

    public function test_procurement_production_serial_pos_linked_return_and_reopen(): void
    {
        $c=$this->c; $a=$this->a; $b=$this->member('inspector',false)->id;
        $service=app(Procurement::class);
        $plan=app(MaterialPlan::class);
        $work=app(WorkDocument::class);
        $order=app(ProductionOrder::class);
        $engine=app(CommerceEngine::class);
        foreach (['V'=>'supplier','X'=>'subcontractor'] as $partner=>$kind) {
            $service->run($c,$a,compact('partner','kind'),'sp01.partner');
        }
        $bom=['units'=>2,'lines'=>[['sku'=>'P','per_unit'=>1]]];
        $save=function ($document) use ($plan,$c,$a,$bom) {
            $digest=$plan->run($c,$a,$bom,'sp01.plan')['digest'];
            $plan->run($c,$a,$bom+compact('document','digest'),'sp01.savePlan');
        };
        $save('PO');
        $doc=['document'=>'PO'];
        $work->run($c,$a,$doc,'sp01.purchase');
        $service->run($c,$a,$doc+['partner'=>'V'],'sp01.purchaseOrder');
        $service->run($c,$a,$doc+['receipt'=>'R','sku'=>'P','lot'=>'L','quantity'=>2,'unit_cents'=>500],'sp01.goodsReceipt');
        $save('WO');
        $doc=['document'=>'WO'];
        $work->run($c,$a,$doc+['labor_cents'=>51,'overhead_cents'=>10],'sp01.issue');
        $order->run($c,$a,$doc+['partner'=>'X','external_cents'=>100,'sku'=>'F'],'sp01.startOrder');
        $qa=$doc+['reference'=>'Q','decision'=>'pass'];
        $this->denied(fn()=>$order->run($c,$a,$qa,'sp01.inspectOrder'));
        $order->run($c,$b,$qa,'sp01.inspectOrder');
        $done=$order->run($c,$a,$doc+['serials'=>['A','B']],'sp01.finishOrder');
        self::assertSame([580,581],array_column($done['stock']['lots'],'unit_cents'));
        $archive=app(LedgerArchive::class);
        $archive->run($c,$a,'sp01.archive',$doc);
        $archive->run($c,$a,'sp01.restoreCheck',$doc);
        $item=['sku'=>'F','serial'=>'A','quantity'=>1,'unit_cents'=>900];
        $sale=$item+['lot'=>'FG_WO_1','event_key'=>'POS','channel'=>'pos'];
        self::assertSame('processed',$engine->ingest($c,$a,$sale)['status']);
        $this->invoice('P','received',1000);
        $this->invoice('E','received',100);
        $this->invoice('S','issued',900);
        $links=[['stock'=>'GR:R','invoice'=>'P'],['stock'=>'COST:WO:external','invoice'=>'E'],
            ['stock'=>'SP01:POS','invoice'=>'S']];
        $this->denied(fn()=>$this->preview(array_slice($links,1)));
        $preview=$this->preview($links);
        self::assertSame(320,$preview['result_cents']);
        self::assertSame(581,$preview['assets']['inventory']);
        self::assertSame(0,$preview['assets']['wip']);
        self::assertSame(1342,$preview['open_items']['payable']);
        self::assertSame(-44,$preview['tax_due_cents']);
        $this->denied(fn()=>app(UnifiedJournal::class)->run($c,$b,$this->m,$links,$preview['digest']));
        // Reject after some entries were already prepared. No partial GL, archive or audit mutation.
        $account=DB::table('accounts')->where('code','SP02:revenue');
        $account->update(['active'=>false]);
        $this->denied(fn()=>$this->commitBatch($links));
        foreach (['journals','journal_entries','sp02_postings','sp01_gl_lines','open_items','audit_logs'] as $table) {
            $this->assertDatabaseCount($table,0);
        }
        $account->update(['active'=>true]);
        $posted=$this->commitBatch($links);
        self::assertSame($posted['debit_cents'],$posted['credit_cents']);
        self::assertSame(0,$this->commitBatch()['new_journals']);
        $this->denied(fn()=>app(ReverseJournal::class)->execute($posted['journals']['invoice:S'],$a,'VOID',now()->format('Y-m-t')));
        $engine->ingest($c,$a,$item+['channel'=>'rma','event_key'=>'RET','source_key'=>'POS']);
        $this->invoice('CN','credit',900,['source'=>'S']);
        $return=$this->commitBatch([['stock'=>'SP01:RET','invoice'=>'CN']]);
        self::assertSame(2,$return['new_journals']);
        self::assertSame(0,$return['result_cents']);
        self::assertSame(1161,$return['assets']['inventory']);
        self::assertSame(2,DB::table('journals')->where('status','reversed')->count());
        self::assertSame(2,DB::table('audit_logs')->where('event_type','journal.reversed')->count());
        self::assertSame(0,$this->commitBatch()['new_journals']);
        $this->reopen($return['digest']);
        $this->assertTrue(app(FullRecovery::class)->run($c,$a)['verified']);
        DB::table('journal_entries')->where('journal_id',$posted['journals']['invoice:S'])->where('line_no',1)->update(['debit'=>200]);
        $this->denied(fn()=>$this->commitBatch());
    }

    private function reopen(string $digest): void
    {
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        $path=tempnam(sys_get_temp_dir(),'finai-sp02-');
        try {
            DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($path));
            config()->set('database.connections.reopen',['database'=>$path]+config('database.connections.sqlite'));
            DB::setDefaultConnection('reopen');
            self::assertSame($digest,$this->preview()['digest']);
            self::assertSame(0,$this->commitBatch()['new_journals']);
        } finally {
            DB::setDefaultConnection('sqlite');
            DB::purge('reopen');
            unlink($path);
        }
    }

    public function test_http_advance_credit_bank_open_items_and_period_lock(): void
    {
        $this->invoice('ADV','advance',200);
        $this->invoice('S','issued',1000,['advance'=>'ADV']);
        $this->invoice('P','received',400);
        $this->invoice('CN','credit',100,['source'=>'S']);
        $path='/api/companies/'.$this->c.'/demo/sp01/';
        $this->actingAs($this->user,'web')->withHeader('Origin','http://localhost:3000');
        $request=['period'=>$this->m,'links'=>[]];
        $digest=$this->postJson($path.'unifiedPreview',$request)->assertOk()->json('data.digest');
        $this->postJson($path.'unifiedPost',$request+['digest'=>$digest,'amount'=>1])->assertStatus(422);
        $this->postJson('/api/companies/9999/demo/sp01/unifiedPost',$request+compact('digest'))->assertForbidden();
        $this->postJson($path.'unifiedPost',$request+compact('digest'))->assertOk()->assertJsonPath('data.new_journals',4);
        $bank=['period'=>$this->m,'statement'=>'B','lines'=>[
            ['reference'=>'S','direction'=>'in','amount_cents'=>500],
            ['reference'=>'P','direction'=>'out','amount_cents'=>488]]];
        $this->postJson($path.'statement',$bank)->assertOk();
        $this->postJson($path.'unifiedPost',$request+compact('digest'))->assertStatus(409);
        $next=$this->preview();
        self::assertSame(354,$next['open_items']['receivable']);
        self::assertSame(256,$next['net_cash_cents']);
        self::assertSame(110,$next['tax_due_cents']);
        self::assertSame(500,$next['result_cents']);
        $digest=$next['digest'];
        $this->postJson($path.'unifiedClose',$request+compact('digest'))->assertStatus(409);
        $this->postJson($path.'unifiedPost',$request+compact('digest'))->assertOk()->assertJsonPath('data.new_journals',2);
        $this->assertDatabaseHas('open_items',['reference'=>'SP02:S','open_amount'=>'3.54']);
        $this->assertDatabaseHas('open_items',['reference'=>'SP02:P','status'=>'closed']);
        $this->postJson($path.'unifiedClose',$request+compact('digest'))->assertOk()->assertJsonPath('data.closed',true);
        $this->assertDatabaseHas('accounting_periods',['status'=>'locked']);
        $this->denied(fn()=>$this->invoice('LATE','issued',100));
        self::assertSame(0,$this->commitBatch()['new_journals']);
    }
}
