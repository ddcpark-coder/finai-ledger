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

    private function member(string $login,bool $post,array $extra=[]): User
    {
        $u=User::create(['name'=>$login,'email'=>$login.'@example.test','password'=>bin2hex(random_bytes(24)),'active'=>true]);
        $u->markEmailAsVerified();
        $role=DB::table('roles')->insertGetId(['key'=>'sp02-'.$u->id,'name'=>$login,'system'=>true]);
        foreach (array_merge($extra,['orders.read','orders.write','ledger.read'],$post?['ledger.post','ledger.close_period','backup.restore']:[]) as $key) {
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

    private function portable(array $expected): void
    {
        $service=app(\App\Application\Sp01\IntegratedRecovery::class);
        $c=$this->c; $a=$this->a; $key=FullRecovery::newKey();
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        $package=$service->export($c,$a,$this->m,$key);
        $this->denied(fn()=>$service->restore($c,$a,$key,$package));
        // Recreate only the trusted test schema and a fresh authority context, never DDL from the package.
        $schema=DB::select("SELECT sql FROM sqlite_master WHERE type IN ('table','index') ".
            "AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY type DESC, rowid");
        $acl=[];
        foreach (['companies','users','roles','permissions','permission_role','company_user'] as $name) {
            $acl[$name]=DB::table($name)->get()->map(fn($row)=>(array)$row)->all();
        }
        foreach ($acl['users'] as &$user) {
            $user['password']=bin2hex(random_bytes(24));
            $user['two_factor_secret']=$user['two_factor_recovery_codes']=$user['remember_token']=null;
        }
        unset($user);
        $source=DB::connection()->getPdo();
        DB::purge('sqlite');
        $target=DB::connection()->getPdo();
        self::assertNotSame($source,$target);
        foreach ($schema as $ddl) $target->exec($ddl->sql);
        foreach ($acl as $name=>$rows) DB::table($name)->insert($rows);
        $this->assertDatabaseCount('journals',0);
        $bad=$package;
        $bad[67]=$bad[67]==='A'?'B':'A';
        $this->denied(fn()=>$service->restore($c,$a,FullRecovery::newKey(),$package));
        $this->denied(fn()=>$service->restore($c,$a,$key,$bad));
        $this->denied(fn()=>$service->restore($c+1,$a,$key,$package));
        $this->assertDatabaseCount('sp02_postings',0);
        // Induce a fault after the source invoices, ledger and journal rows have been loaded.
        $target->exec("CREATE TRIGGER stop_restore BEFORE INSERT ON sp02_postings ".
            "BEGIN SELECT RAISE(ABORT,'rollback rehearsal'); END");
        $this->denied(fn()=>$service->restore($c,$a,$key,$package));
        $this->assertDatabaseCount('journals',0);
        $this->assertDatabaseCount('sp01_invoices',0);
        $target->exec('DROP TRIGGER stop_restore');
        $proof=$service->restore($c,$a,$key,$package);
        sodium_memzero($key);
        self::assertTrue($proof['verified']);
        self::assertGreaterThanOrEqual(26,$proof['tables']);
        self::assertSame($expected['digest'],$proof['digest']);
        self::assertSame($expected['journals'],$proof['journals']);
        self::assertSame($expected['open_items'],$proof['items']);
        self::assertSame($expected['tax_due_cents'],$proof['tax']);
        self::assertSame($expected['closed'],$proof['closed']);
        self::assertSame($expected['debit_cents'],$proof['credit']);
        self::assertSame($expected['result_cents'],$proof['result']);
    }

    public function test_mrp_rejects_unsafe_cost_before_multiplication(): void
    {
        $plan=app(MaterialPlan::class);
        // Exercise the arithmetic guard independently of receipt input limits.
        $method=new \ReflectionMethod($plan,'calculate');
        $this->manufacture();
        $lot=DB::table('sp01_lots')->where('company_id',$this->c)->where('sku','F');
        $lot->update(['unit_cost'=>9007199254740991]);
        $this->denied(fn()=>$method->invoke($plan,$this->c,2,[['sku'=>'F','per_unit'=>1]]));
    }

    public function test_mrp_rejects_unknown_action_and_requires_write_permission(): void
    {
        $plan=app(MaterialPlan::class);
        $reader=$this->member('planning-reader',false)->id;
        $role=DB::table('company_user')->where('company_id',$this->c)->where('user_id',$reader)->value('role_id');
        DB::table('permission_role')->where('role_id',$role)
            ->where('permission_id',DB::table('permissions')->where('key','orders.write')->value('id'))->delete();
        $bom=['units'=>1,'lines'=>[['sku'=>'P','per_unit'=>1]]];
        $preview=$plan->run($this->c,$reader,$bom,'sp01.plan');
        $input=$bom+['document'=>'MRP-ACL','digest'=>$preview['digest']];
        $this->denied(fn()=>$plan->run($this->c,$reader,$input,'sp01.unknown'));
        $this->denied(fn()=>$plan->run($this->c,$this->a,$input,'sp01.unknown'));
        $this->denied(fn()=>$plan->run($this->c,$reader,$input,'sp01.savePlan'));
        $this->assertDatabaseCount('sp01_plans',0);
        $plan->run($this->c,$this->a,$input,'sp01.savePlan');
        $this->assertDatabaseCount('sp01_plans',1);
        $this->denied(fn()=>$plan->run($this->c,$reader,$input,'sp01.unknown'));
        $this->assertDatabaseCount('sp01_plans',1);
    }

    public function test_pos_attempt_evidence_is_tenant_scoped_idempotent_and_never_posts(): void
    {
        $service=app(\App\Application\Sp01\PosAttemptRegister::class);
        $reviewer=$this->member('pos-reviewer',false,['orders.approve']);
        $reader=$this->member('pos-reader',false);
        // Remove write capability for the reader: member() grants it by default.
        $role=DB::table('company_user')->where('company_id',$this->c)->where('user_id',$reader->id)->value('role_id');
        DB::table('permission_role')->where('role_id',$role)->where('permission_id',
            DB::table('permissions')->where('key','orders.write')->value('id'))->delete();
        $path='/api/companies/'.$this->c.'/demo/sp01/';
        $request=['attempt'=>'SYN-TIMEOUT','amount_cents'=>610,'outcome'=>'timeout'];
        $this->flushSession()->actingAs($this->user,'web')->withHeader('Origin','http://localhost:3000');
        $this->postJson($path.'posObserve',['amount_cents'=>'610']+$request)->assertStatus(422);
        $first=$this->postJson($path.'posObserve',$request)->assertOk()
            ->assertJsonPath('data.next_action','reconcile_original')
            ->assertJsonPath('data.posting_authorized',false)->json('data');
        $this->postJson($path.'posObserve',$request)->assertOk()->assertJsonPath('data',$first);
        $this->postJson($path.'posObserve',['amount_cents'=>611]+$request)->assertStatus(409);
        $proof=['attempt'=>'SYN-TIMEOUT','outcome'=>'approved','evidence'=>'SYN-READBACK'];
        $this->postJson($path.'posReconcile',$proof)->assertForbidden();
        $this->flushSession()->actingAs($reader,'web');
        $this->postJson($path.'posAttempt',['attempt'=>'SYN-TIMEOUT'])->assertOk()
            ->assertJsonPath('data.status','pending_review');
        $this->postJson($path.'posObserve',$request)->assertForbidden();
        $this->postJson($path.'posReconcile',$proof)->assertForbidden();
        $other=Company::create(['name'=>'Other QA','active'=>true])->id;
        $this->postJson('/api/companies/'.$other.'/demo/sp01/posAttempt',['attempt'=>'SYN-TIMEOUT'])->assertForbidden();
        $reader->companies()->attach($other,['role_id'=>$role,'status'=>'active','joined_at'=>now()]);
        $this->postJson('/api/companies/'.$other.'/demo/sp01/posAttempt',['attempt'=>'SYN-TIMEOUT'])->assertStatus(409);
        $this->flushSession()->actingAs($reviewer,'web');
        $this->postJson($path.'posObserve',['attempt'=>'SYN-SELF','outcome'=>'unknown']+$request)->assertOk();
        $this->postJson($path.'posReconcile',['attempt'=>'SYN-SELF']+$proof)->assertStatus(409);
        $result=$this->postJson($path.'posReconcile',$proof)->assertOk()
            ->assertJsonPath('data.status','synthetic_approval_verified')
            ->assertJsonPath('data.automatic_payment_retry',false)
            ->assertJsonPath('data.posting_authorized',false)->json('data');
        self::assertSame($first['history'][0]['digest'],$result['history'][1]['previous']);
        $this->postJson($path.'posReconcile',$proof)->assertOk()->assertJsonPath('data',$result);
        $this->postJson($path.'posReconcile',['outcome'=>'declined']+$proof)->assertStatus(409);
        $this->flushSession()->actingAs($this->user,'web');
        $this->postJson($path.'posObserve',$request)->assertOk()->assertJsonPath('data',$result);
        $this->postJson($path.'posObserve',['attempt'=>'SYN-DECLINED','outcome'=>'declined']+$request)
            ->assertOk()->assertJsonPath('data.status','closed');
        $this->flushSession()->actingAs($reviewer,'web');
        $this->postJson($path.'posReconcile',['attempt'=>'SYN-DECLINED']+$proof)->assertStatus(409);
        $this->assertDatabaseCount('audit_logs',4);
        foreach (['sp01_events','sp01_movements','sp01_invoices','sp01_bank_entries','journals','sp02_postings'] as $table)
            $this->assertDatabaseCount($table,0);
        $service->verifyAll($this->c,$this->a);
        $row=DB::table('audit_logs')->where('event_type','sp01.pos.reconciled')->first();
        $bad=json_decode($row->metadata,true);
        $bad['evidence']='SYN-DAMAGED';
        DB::table('audit_logs')->where('id',$row->id)->update(['metadata'=>json_encode($bad)]);
        $this->denied(fn()=>$service->verifyAll($this->c,$this->a));
    }

    public function test_paid_credits_refund_both_directions_replay_and_recovery(): void
    {
        $this->invoice('S','issued',1000);
        $this->invoice('P','received',400);
        $path='/api/companies/'.$this->c.'/demo/sp01/';
        $this->actingAs($this->user,'web')->withHeader('Origin','http://localhost:3000');
        $statement=function(string $statement,array $lines) use ($path) {
            return $this->postJson($path.'statement',['period'=>$this->m]+compact('statement','lines'));
        };
        $line=fn($reference,$direction,$amount_cents)=>compact('reference','direction','amount_cents');
        $statement('PAY',[$line('S','in',900),$line('P','out',488)])->assertOk();
        $original=$this->commitBatch();
        self::assertSame(320,$original['open_items']['receivable']);
        $credit=['kind'=>'credit','document'=>'CS','source'=>'S','period'=>$this->m,'net_cents'=>500,'vat_bps'=>2200];
        $this->postJson($path.'invoice',$credit)->assertStatus(409);
        $credit['refund']=true;
        $this->postJson($path.'invoice',$credit+['refund_cents'=>999])->assertStatus(422);
        $this->postJson($path.'invoice',['vat_bps'=>900]+$credit)->assertStatus(409);
        $this->postJson('/api/companies/9999/demo/sp01/invoice',$credit)->assertForbidden();
        $reader=$this->member('refund-reader',false)->id;
        $this->denied(fn()=>app(FinanceBook::class)->run($this->c,$reader,$credit,'sp01.invoice'));
        $this->postJson($path.'invoice',$credit)->assertOk()->assertJsonPath('data.refund_cents',290);
        $this->postJson($path.'invoice',$credit)->assertOk()->assertJsonPath('data.refund_cents',290);
        $this->invoice('CP','credit',400,['source'=>'P','refund'=>true]);
        $this->assertDatabaseCount('sp01_invoices',4);
        $this->denied(fn()=>$this->commitBatch([],$original['digest']));
        $mid=$this->commitBatch();
        self::assertSame(['receivable'=>488,'payable'=>290],$mid['open_items']);
        self::assertSame(110,$mid['tax_due_cents']);
        self::assertSame(500,$mid['result_cents']);
        self::assertSame(412,$mid['net_cash_cents']);
        $this->assertDatabaseHas('open_items',['reference'=>'SP02:CS','open_amount'=>'2.90']);
        $this->assertDatabaseHas('open_items',['reference'=>'SP02:S','status'=>'closed']);
        $statement('BAD',[$line('CS','in',1)])->assertStatus(409);
        $statement('BAD',[$line('CP','in',488),$line('CS','out',291)])->assertStatus(409);
        $this->assertDatabaseCount('sp01_statements',1);
        $part=[$line('CS','out',100),$line('CP','in',488)];
        $statement('PART',$part)->assertOk();
        $statement('PART',$part)->assertOk();
        $statement('PART',[$line('CS','out',1)])->assertStatus(409);
        $this->postJson($path.'statements',['period'=>$this->m])->assertOk()
            ->assertJsonPath('data.refund_payable_cents',190)->assertJsonPath('data.refund_receivable_cents',0);
        $statement('REST',[$line('CS','out',190)])->assertOk();
        $final=$this->commitBatch();
        self::assertSame(['receivable'=>0,'payable'=>0],$final['open_items']);
        self::assertSame(610,$final['net_cash_cents']);
        self::assertSame($final['debit_cents'],$final['credit_cents']);
        self::assertSame(0,$this->commitBatch()['new_journals']);
        $this->assertDatabaseHas('audit_logs',['event_type'=>'sp02.recognized',
            'entity_id'=>(string)$final['journals']['refundDue:CS']]);
        $this->portable($final);
    }

    public function test_refund_after_locked_sale_keeps_historical_cutoff(): void
    {
        $first=$this->m;
        $this->invoice('S','issued',500);
        $bank=app(BankBook::class);
        $record=fn($period,$statement,$reference,$direction)=>$bank->run($this->c,$this->a,
            compact('period','statement')+['lines'=>[compact('reference','direction')+['amount_cents'=>610]]],'sp01.statement');
        $record($first,'B1','S','in');
        $origin=$this->commitBatch();
        $this->commitBatch([],null,true);
        $this->denied(fn()=>$this->invoice('C','credit',500,['source'=>'S','refund'=>true]));
        $next=now()->addMonthNoOverflow();
        $this->m=$next->format('Y-m');
        $year=DB::table('fiscal_years')->where('company_id',$this->c)->where('year',$next->year)->value('id')
            ?? DB::table('fiscal_years')->insertGetId(['company_id'=>$this->c,'year'=>$next->year,
                'starts_on'=>$next->format('Y-01-01'),'ends_on'=>$next->format('Y-12-31')]);
        DB::table('accounting_periods')->insert(['fiscal_year_id'=>$year,'period_no'=>$next->month,
            'starts_on'=>$this->m.'-01','ends_on'=>$next->format('Y-m-t')]);
        $this->invoice('C','credit',500,['source'=>'S','refund'=>true]);
        $this->denied(fn()=>$record($first,'B2','C','out'));
        $record($this->m,'B2','C','out');
        $final=$this->commitBatch();
        self::assertSame(-500,$final['month_result_cents']);
        self::assertSame(-110,$final['tax_register'][0]['output_tax_cents']);
        self::assertSame([0,0,0],[$final['result_cents'],$final['net_cash_cents'],$final['tax_due_cents']]);
        $before=app(UnifiedFinancialPreview::class)->report($this->c,$this->a,$first,[]);
        self::assertSame($origin['digest'],$before['digest']);
        self::assertSame(610,$before['net_cash_cents']);
        self::assertTrue($before['closed']);
    }

    public function test_nested_materials_use_free_lots_once_and_reject_cross_branch_cycle(): void
    {
        $stock=app(StockLedger::class);
        $stock->receive($this->c,$this->a,'RA','X','A',5,100);
        $stock->receive($this->c,$this->a,'RB','X','B',6,120);
        $stock->sell($this->c,$this->a,'HOLD','X','A',2,300,true);
        $plan=app(MaterialPlan::class);
        $node=fn($sku,$child)=>['sku'=>$sku,'per_unit'=>2,'components'=>[['sku'=>$child,'per_unit'=>2]]];
        $run=fn($lines)=>$plan->run($this->c,$this->a,['units'=>2,'lines'=>$lines],'sp01.plan');
        $this->denied(fn()=>$run([$node('A','B'),$node('B','A')]));
        $r=$run([$node('KIT','X'),['sku'=>'X','per_unit'=>1]]);
        self::assertCount(1,$r['items']);
        $x=$r['items'][0];
        self::assertSame([10,9,1,1020],[$x['required'],$x['allocated'],$x['shortage'],$r['cost_cents']]);
        self::assertSame([3,6],array_column($x['lots'],'quantity'));
        $this->assertDatabaseCount('sp01_movements',3);
    }

    public function test_supplier_return_partial_serial_refund_and_atomic_replay(): void
    {
        $c=$this->c; $a=$this->a;
        $service=app(Procurement::class);
        $plan=app(MaterialPlan::class);
        $work=app(WorkDocument::class);
        foreach (['V'=>'supplier','X'=>'subcontractor'] as $partner=>$kind) {
            $service->run($c,$a,compact('partner','kind'),'sp01.partner');
        }
        $bom=['units'=>3,'lines'=>[['sku'=>'P','per_unit'=>1]]];
        $save=function ($document) use ($plan,$c,$a,$bom) {
            $digest=$plan->run($c,$a,$bom,'sp01.plan')['digest'];
            $plan->run($c,$a,$bom+compact('document','digest'),'sp01.savePlan');
        };
        $save('PO');
        $doc=['document'=>'PO'];
        $work->run($c,$a,$doc,'sp01.purchase');
        $service->run($c,$a,$doc+['partner'=>'V'],'sp01.purchaseOrder');
        $service->run($c,$a,$doc+['receipt'=>'R','sku'=>'P','lot'=>'L','quantity'=>2,'unit_cents'=>500],'sp01.goodsReceipt');
        $single=$doc+['receipt'=>'R2','sku'=>'P','lot'=>'L2','quantity'=>1,'serial'=>'SN2'];
        $service->run($c,$a,$single+['unit_cents'=>500],'sp01.goodsReceipt');
        $this->invoice('P','received',1000);
        $this->invoice('P2','received',500);
        app(BankBook::class)->run($c,$a,['period'=>$this->m,'statement'=>'PAY',
            'lines'=>[['reference'=>'P','direction'=>'out','amount_cents'=>1220]]],'sp01.statement');
        $posted=$this->commitBatch([['stock'=>'GR:R','invoice'=>'P'],['stock'=>'GR:R2','invoice'=>'P2']]);
        $this->actingAs($this->user,'web')->withHeader('Origin','http://localhost:3000');
        $url="/api/companies/{$c}/demo/sp01/supplierReturn";
        $request=$doc+['receipt'=>'R','sku'=>'P','lot'=>'L','quantity'=>1,'period'=>$this->m,
            'credit'=>'CN','invoice'=>'P','digest'=>$posted['digest']];
        $this->postJson('/api/companies/9999/demo/sp01/supplierReturn',$request)->assertForbidden();
        $this->postJson($url,['quantity'=>3]+$request)->assertStatus(409);
        $this->postJson($url,['lot'=>'L2']+$request)->assertStatus(409);
        // Reserved stock cannot be returned; failed requests must not create credits.
        $lot=DB::table('sp01_lots')->where('company_id',$c)->where('sku','P')->where('lot','L');
        $lot->update(['reserved'=>2]);
        $this->postJson($url,$request)->assertStatus(409);
        $this->assertDatabaseCount('sp01_invoices',2);
        $this->assertDatabaseCount('sp01_document_notes',0);
        $lot->update(['reserved'=>0]);
        $account=DB::table('accounts')->where('company_id',$c)->where('code','SP02:inventory');
        $account->update(['active'=>false]);
        $this->postJson($url,$request)->assertStatus(409);
        $this->assertDatabaseCount('sp01_invoices',2);
        $this->assertDatabaseCount('sp01_document_notes',0);
        $this->assertDatabaseHas('sp01_lots',['lot'=>'L','on_hand'=>2]);
        $account->update(['active'=>true]);
        $result=app(\App\Application\Sp01\SupplierReturn::class)->run($c,$a,$request);
        self::assertSame(2,$result['new_journals']);
        self::assertSame($this->m,$result['period']);
        self::assertTrue($result['demo_only']);
        self::assertTrue($result['persistent']);
        self::assertSame($result['debit_cents'],$result['credit_cents']);
        self::assertSame($result['assets_cents'],$result['liabilities_cents']+$result['result_cents']);
        $this->postJson($url,$request)->assertStatus(409);
        $mid=$this->preview();
        self::assertSame(1000,$mid['assets']['inventory']);
        self::assertSame(610,$mid['open_items']['receivable']);
        $next=$single+['invoice'=>'P2','credit'=>'CN2','digest'=>$mid['digest'],'period'=>$this->m];
        $this->postJson($url,['serial'=>'WRONG']+$next)->assertStatus(409);
        $this->postJson($url,$next)->assertOk();
        $this->assertDatabaseCount('sp01_document_notes',2);
        app(BankBook::class)->run($c,$a,['period'=>$this->m,'statement'=>'REFUND',
            'lines'=>[['reference'=>'CN','direction'=>'in','amount_cents'=>610]]],'sp01.statement');
        $final=$this->commitBatch();
        self::assertSame(500,$final['assets']['inventory']);
        self::assertSame(0,$final['open_items']['receivable']);
        self::assertSame(0,$final['open_items']['payable']);
        self::assertSame(0,$this->commitBatch()['new_journals']);
        $this->portable($final);
    }

    public function test_repeated_supplier_returns_allocate_original_tax_and_respect_lock(): void
    {
        $c=$this->c; $a=$this->a; $period=$this->m;
        $proc=app(Procurement::class);
        $proc->run($c,$a,['partner'=>'V','kind'=>'supplier'],'sp01.partner');
        $plan=app(MaterialPlan::class);
        $bom=['units'=>3,'lines'=>[['sku'=>'P','per_unit'=>1]]];
        $digest=$plan->run($c,$a,$bom,'sp01.plan')['digest'];
        $document='PO';
        $plan->run($c,$a,$bom+compact('document','digest'),'sp01.savePlan');
        app(WorkDocument::class)->run($c,$a,compact('document'),'sp01.purchase');
        $proc->run($c,$a,compact('document')+['partner'=>'V'],'sp01.purchaseOrder');
        $proc->run($c,$a,compact('document')+['receipt'=>'R','sku'=>'P','lot'=>'L',
            'quantity'=>3,'unit_cents'=>3],'sp01.goodsReceipt');
        $original=$this->invoice('P','received',9);
        self::assertSame(2,$original['tax_cents']);
        app(BankBook::class)->run($c,$a,compact('period')+['statement'=>'PAY',
            'lines'=>[['reference'=>'P','direction'=>'out','amount_cents'=>11]]],'sp01.statement');
        $posted=$this->commitBatch([['stock'=>'GR:R','invoice'=>'P']]);
        $service=app(\App\Application\Sp01\SupplierReturn::class);
        $request=compact('document','period')+['receipt'=>'R','sku'=>'P','lot'=>'L','quantity'=>1,
            'invoice'=>'P','digest'=>$posted['digest'],'credit'=>'C1'];
        // A locked calendar must leave stock, invoice, archive notes and journals unchanged.
        $calendar=DB::table('accounting_periods')->where('starts_on',$period.'-01');
        $calendar->update(['status'=>'locked']);
        $this->denied(fn()=>$service->run($c,$a,$request));
        $this->assertDatabaseCount('sp01_invoices',1);
        $this->assertDatabaseCount('sp01_document_notes',0);
        $this->assertDatabaseHas('sp01_lots',['lot'=>'L','on_hand'=>3]);
        self::assertSame($posted['digest'],$this->preview()['digest']);
        $calendar->update(['status'=>'open']);
        $refunds=[];
        foreach ([1,0,1] as $i=>$tax) {
            $credit='C'.($i+1);
            $result=$service->run($c,$a,['credit'=>$credit,'digest'=>$this->preview()['digest']]+$request);
            $snapshot=json_decode(DB::table('sp01_invoices')->where('company_id',$c)
                ->where('document',$credit)->value('snapshot'),true,32,JSON_THROW_ON_ERROR);
            self::assertSame($tax,$snapshot['tax_cents']);
            self::assertSame(3+$tax,$snapshot['refund_cents']);
            self::assertSame($result['debit_cents'],$result['credit_cents']);
            self::assertSame((2-$i)*3,$result['assets']['inventory']);
            $refunds[]=['reference'=>$credit,'direction'=>'in','amount_cents'=>3+$tax];
        }
        $this->assertDatabaseCount('sp01_document_notes',3);
        $this->denied(fn()=>$service->run($c,$a,['credit'=>'C4','digest'=>$this->preview()['digest']]+$request));
        self::assertSame(11,$this->preview()['open_items']['receivable']);
        app(BankBook::class)->run($c,$a,compact('period')+['statement'=>'REFUND','lines'=>$refunds],'sp01.statement');
        $final=$this->commitBatch();
        self::assertSame([0,0,0,0],[$final['tax_due_cents'],$final['net_cash_cents'],
            $final['open_items']['receivable'],$final['open_items']['payable']]);
        self::assertSame(0,$this->commitBatch()['new_journals']);
    }

    private function manufacture(): void
    {
        $c=$this->c; $a=$this->a; $b=$this->member('inspector',false)->id;
        $service=app(Procurement::class);
        $plan=app(MaterialPlan::class);
        $work=app(WorkDocument::class);
        $order=app(ProductionOrder::class);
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
    }

    public function test_procurement_production_serial_pos_linked_return_and_reopen(): void
    {
        $this->manufacture();
        $prior=now()->subMonthNoOverflow()->format('Y-m');
        DB::beginTransaction();
        try {
            $this->invoice('PAST','issued',500,['period'=>$prior]);
            $oldDigest=app(UnifiedFinancialPreview::class)->report($this->c,$this->a,$prior,[])['digest'];
            $this->denied(fn()=>app(UnifiedJournal::class)->run($this->c,$this->a,$prior,[],$oldDigest));
            $this->assertDatabaseCount('sp01_gl_lines',0);
        } finally {
            DB::rollBack();
        }
        $c=$this->c; $a=$this->a; $b=$this->member('reader',false)->id;
        $engine=app(CommerceEngine::class);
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
        $this->portable($return);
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
        $this->postJson($path.'finance',['period'=>$this->m])->assertOk()
            ->assertJsonPath('data.unified_close_required',true)->assertJsonPath('data.crm_import_available',false);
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
        $this->portable($this->commitBatch());
        $this->denied(fn()=>$this->invoice('LATE','issued',100));
        self::assertSame(0,$this->commitBatch()['new_journals']);
    }

    public function test_policy_approved_crm_order_manufacture_delivery_payment_and_reopen(): void
    {
        $this->commercialChain(true);
    }

    public function test_direct_crm_order_manufacture_delivery_payment_and_reopen(): void
    {
        $this->commercialChain(false);
    }

    private function commercialChain(bool $requiresApproval): void
    {
        foreach ([
            '2026_11_02_000003_create_partners_tables.php',
            '2026_11_02_000004_create_incoming_invoice_tables.php',
            '2026_11_02_000006_create_issued_invoice_tables.php',
            '2026_11_03_000010_create_document_delivery_tables.php',
            '2026_11_03_000011_create_catalog_tables.php',
            '2026_11_03_000012_create_crm_tables.php',
            '2026_11_03_000013_create_quote_tables.php',
            '2026_11_03_000014_create_sales_order_tables.php',
            '2026_11_03_000015_create_procurement_tables.php',
            '2026_12_01_000027_create_company_document_approval_policies.php',
            '2026_11_14_000023_create_business_units_and_commerce_inbox.php',
            '2026_11_15_000024_create_synthetic_crm_opportunities.php',
        ] as $migration) {
            if (str_contains($migration,'000023') && !\Illuminate\Support\Facades\Schema::hasTable('warehouses')) {
                \Illuminate\Support\Facades\Schema::create('warehouses',function($t) {
                    $t->id();$t->unsignedBigInteger('company_id');$t->boolean('active')->default(true);
                });
            }
            $this->artisan('migrate',['--path'=>'database/migrations/'.$migration,'--force'=>true])->assertExitCode(0);
        }
        config(['finai.synthetic_commercial_chain_enabled'=>true,'finai.synthetic_crm_persistence_enabled'=>true,
            'finai.synthetic_issued_invoice_policy_enabled'=>true]);
        $c=$this->c;
        $this->user=$this->member('accountant',true,['crm.read','invoices.write']);
        $a=$this->a=$this->user->id;
        $issuer=$this->member('sales',true,['crm.read','crm.write','quotes.write','quotes.read','invoices.write']);
        $w=$issuer->id;
        $r=$this->member('approver',false,['quotes.approve','orders.approve','invoices.approve'])->id;
        $partner=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic issued invoice partner']);
        DB::table('business_units')->insert(['company_id'=>$c,'code'=>'PE-01','name'=>'Synthetic business unit','active'=>true]);
        DB::table('company_document_approval_policies')->insert(['company_id'=>$c,'default_mode'=>$requiresApproval?'approval_required':'direct',
            'overrides'=>'{}','version'=>1]);
        $day=now()->toDateString();
        $due=now()->format('Y-m-t');
        $crm=app(\App\Application\CRM\SyntheticCrmPipeline::class);
        $chain=app(\App\Application\Documents\SyntheticCommercialDocumentChain::class);
        $issue=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
        $deal='SYN-CRM-SP02';
        $crm->register($c,$w,['demoOnly'=>true,'dealId'=>$deal,'unitCode'=>'PE-01','initialStage'=>'qualification','valueCents'=>900]);
        $crm->advance($c,$w,$deal,1,'discovery');
        $crm->advance($c,$w,$deal,2,'proposal');
        $release=function(string $kind,array $d) use ($chain,$c,$r,$w,$requiresApproval): int {
            $id=$d['documentId'];
            self::assertSame($requiresApproval,$d['requiresApproval']);
            if ($requiresApproval) {
                $this->denied(fn()=>$chain->release($c,$w,$kind,$id,$d['snapshot']));
                $chain->approve($c,$r,$kind,$id,$d['snapshot']);
            } else {
                $this->denied(fn()=>$chain->approve($c,$r,$kind,$id,$d['snapshot']));
            }
            $chain->release($c,$w,$kind,$id,$d['snapshot']);
            return $id;
        };
        $quote=$release('quote',$chain->createFromCrm($c,$w,$deal,3,$partner,$day,$due,220));
        $chain->simulateCustomerAcceptance($c,$w,$quote);
        $order=$release('sales_order',$chain->deriveDraft($c,$w,'sales_order',$quote,$day));
        $this->manufacture();
        $delivery=$release('delivery_note',$chain->deriveDraft($c,$w,'delivery_note',$order,$day));
        DB::table('invoice_sequences')->insert(['company_id'=>$c,'key'=>'sales_invoice',
            'year'=>now()->year,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
        $draft=$issue->createFromDelivery($c,$w,$delivery,'SYN-OUT-441',$day,$due);
        $id=$draft['invoiceId'];
        if ($requiresApproval) {
            $this->denied(fn()=>$issue->issue($c,$id,$w,$draft['snapshot']));
            $issue->approve($c,$id,$r,$draft['snapshot']);
        } else {
            $this->denied(fn()=>$issue->approve($c,$id,$r,$draft['snapshot']));
        }
        $issue->issue($c,$id,$w,$draft['snapshot']);
        $path='/api/companies/'.$c.'/demo/sp01/';
        $body=['invoice_id'=>$id,'period'=>$this->m];
        $this->actingAs($this->user,'web')->withHeader('Origin','http://localhost:3000');
        $this->postJson($path.'crmInvoice',$body+['net_cents'=>10])->assertStatus(422);
        $this->postJson($path.'crmInvoice',$body)->assertStatus(409);
        $sale=['sku'=>'F','serial'=>'A','quantity'=>1,'unit_cents'=>900,'lot'=>'FG_WO_1',
            'event_key'=>'SP02CRM_'.$order,'channel'=>'commerce'];
        self::assertSame('processed',app(CommerceEngine::class)->ingest($c,$a,$sale)['status']);
        $this->denied(fn()=>app(\App\Application\Sp01\CrmInvoiceBridge::class)->import($c,$w,$id,$this->m));
        $this->assertDatabaseCount('sp01_invoices',0);
        $ref='SP02CRM_'.$id;
        $this->postJson($path.'crmInvoice',$body)->assertOk()
            ->assertJsonPath('data.document',$ref)->assertJsonPath('data.gross_cents',1098)
            ->assertJsonPath('data.crm.delivery_id',$delivery)->assertJsonPath('data.crm.unit','PE-01');
        $this->postJson($path.'crmInvoice',$body)->assertOk();
        $this->assertDatabaseCount('sp01_invoices',1);
        $this->invoice('P','received',1000);
        $this->invoice('E','received',100);
        $links=[['stock'=>'GR:R','invoice'=>'P'],['stock'=>'COST:WO:external','invoice'=>'E']];
        $this->denied(fn()=>$this->preview([...$links,['stock'=>'SP01:SP02CRM_'.$order,'invoice'=>'P']]));
        $this->postJson($path.'statement',['period'=>$this->m,'statement'=>'PAY','lines'=>[
            ['reference'=>$ref,'direction'=>'in','amount_cents'=>400],
            ['reference'=>$ref,'direction'=>'in','amount_cents'=>698]]])->assertOk();
        $posted=$this->commitBatch($links);
        self::assertSame(1098,$posted['net_cash_cents']);
        self::assertSame(0,$posted['open_items']['receivable']);
        self::assertSame(320,$posted['result_cents']);
        self::assertSame(-44,$posted['tax_due_cents']);
        self::assertSame(581,$posted['assets']['inventory']);
        self::assertSame($posted['credit_cents'],$posted['debit_cents']);
        self::assertSame(0,$this->commitBatch()['new_journals']);
        $this->portable($posted);
        $dir=realpath(sys_get_temp_dir()).'/finai-crm-qa-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($dir,0700));
        $file=$dir.'/ledger.sqlite';
        try {
            DB::connection()->getPdo()->exec('VACUUM INTO '.DB::connection()->getPdo()->quote($file));
            chmod($file,0600);
            config(['database.connections.sqlite.database'=>$file,'finai.synthetic_crm_qa_file'=>$file]);
            DB::purge('sqlite');
            self::assertSame($posted['digest'],$this->preview()['digest']);
            self::assertSame(0,$this->commitBatch()['new_journals']);
            DB::table('company_document_approval_policies')->where('company_id',$c)->update(['version'=>2]);
            $this->denied(fn()=>$this->preview());
        } finally {
            DB::purge('sqlite');
            config(['database.connections.sqlite.database'=>':memory:','finai.synthetic_crm_qa_file'=>null]);
            foreach (['','-journal','-wal','-shm'] as $suffix) if (is_file($file.$suffix)) unlink($file.$suffix);
            rmdir($dir);
        }
    }

    public function test_two_warehouse_signed_woocommerce_atomic_issue_return_replay_and_accounting(): void
    {
        $c=$this->c; $a=$this->a;
        $check=$this->member('reviewer',false,['orders.approve'])->id;
        $other=$this->member('picker',false,['orders.approve'])->id;
        \Illuminate\Support\Facades\Schema::create('warehouses',function($t) {
            $t->id();$t->unsignedBigInteger('company_id');$t->boolean('active')->default(true);
        });
        $this->artisan('migrate',['--path'=>'database/migrations/2026_11_14_000023_create_business_units_and_commerce_inbox.php',
            '--force'=>true])->assertExitCode(0);
        $shop=app(\App\Application\Sp01\ShopFulfilment::class);
        $conn=DB::table('commerce_connections')->insertGetId(['company_id'=>$c,'code'=>'SYN-WOO-01',
            'provider'=>'woocommerce','status'=>'draft']);
        foreach (['BOX','BAG'] as $sku) {
            DB::table('commerce_sku_mappings')->insert(['company_id'=>$c,'connection_id'=>$conn,
                'external_sku'=>'SYN-'.$sku,'internal_sku'=>$sku]);
        }
        foreach (['A','B'] as $name) {
            $unit=DB::table('business_units')->insertGetId(['company_id'=>$c,'code'=>'PE-'.$name,'name'=>'Unit '.$name]);
            $wh[$name]=DB::table('warehouses')->insertGetId(['company_id'=>$c]);
            DB::table('business_unit_warehouses')->insert(['company_id'=>$c,'business_unit_id'=>$unit,'warehouse_id'=>$wh[$name]]);
        }
        $purchase=[];
        foreach ([['A','L1','BOX',2,100],['A','L2','BAG',1,50],['B','L3','BAG',1,80]] as [$site,$lot,$sku,$quantity,$unit_cents]) {
            $source='R'.$lot;
            $shop->receive($c,$a,compact('sku','lot','source','quantity','unit_cents')+['warehouse_id'=>$wh[$site]]);
            $this->invoice('P'.$lot,'received',$quantity*$unit_cents);
            $purchase[]=['stock'=>$source,'invoice'=>'P'.$lot];
        }
        $secret=bin2hex(random_bytes(24));
        $payload=['id'=>7010,'demoOnly'=>true,'issuedAt'=>gmdate('Y-m-d\TH:i:s\Z'),'currency'=>'EUR','total'=>'5.00',
            'line_items'=>[['sku'=>'SYN-BOX','quantity'=>2,'price'=>'2.00','total'=>'4.00'],
                ['sku'=>'SYN-BAG','quantity'=>1,'price'=>'1.00','total'=>'1.00']]];
        $send=function($body,$delivery,$wrong=false,?callable $ack=null) use ($secret,$shop,$c,$a,$wh) {
            $raw=json_encode($body,JSON_THROW_ON_ERROR);
            $headers=['Content-Type'=>'application/json','X-WC-Webhook-Topic'=>'order.created',
                'X-WC-Webhook-Resource'=>'order','X-WC-Webhook-Delivery-ID'=>$delivery,
                'X-WC-Webhook-Signature'=>base64_encode(hash_hmac('sha256',$raw,$secret,true))];
            if ($ack) return $shop->stageAndAcknowledge($c,$a,'woocommerce',$raw.($wrong?' ':''),$headers,
                $secret,'SYN-WOO-01',$wh['A'],$ack);
            return $shop->stage($c,$a,'woocommerce',$raw.($wrong?' ':''),$headers,$secret,'SYN-WOO-01',$wh['A']);
        };
        $this->denied(fn()=>$send($payload,'7001',true));
        $keys=[];
        $delivery=$send($payload,'7001',false,function($key,$attempt) use (&$keys) {
            $keys[]=$key;
            return [1=>0,2=>503,3=>204][$attempt];
        });
        self::assertSame('acknowledged',$delivery['acknowledgement']);
        self::assertSame([0,503,204],$delivery['attempt_codes']);
        self::assertSame([$delivery['ack_key']],array_unique($keys));
        $id=(int)$delivery['id'];
        foreach ([400=>'rejected',429=>'deferred',502=>'exhausted'] as $code=>$state) {
            $again=$send($payload,'7001',false,fn()=>$code);
            self::assertSame($state,$again['acknowledgement']);
            self::assertSame($delivery['ack_key'],$again['ack_key']);
            self::assertCount($code===502?3:1,$again['attempt_codes']);
            self::assertTrue($again['replayed']);
        }
        $deferred=$send($payload,'7001',false,fn()=>429);
        self::assertSame('deferred',$deferred['acknowledgement']);
        $recovered=$send($payload,'7001',false,function($key,$attempt) use ($deferred) {
            self::assertSame($deferred['ack_key'],$key);
            if ($attempt===1) throw new \App\Application\Sp01\AcknowledgementTimeout();
            return $attempt===2?408:204;
        });
        self::assertSame('acknowledged',$recovered['acknowledgement']);
        self::assertSame([0,408,204],$recovered['attempt_codes']);
        self::assertTrue($recovered['replayed']);
        $this->assertDatabaseCount('commerce_order_events',1);
        self::assertTrue($send($payload,'7002')['replayed']);
        $changed=$payload;
        $changed['line_items'][1]['price']=$changed['line_items'][1]['total']='1.01';
        $changed['total']='5.01';
        $this->denied(fn()=>$send($changed,'7003'));
        $this->assertDatabaseCount('commerce_order_events',1);
        $this->denied(fn()=>$shop->run($c,$a,$id,'preview'));
        app(\App\Application\Integrations\SyntheticCommerceReview::class)->decide($c,$check,$id,'reviewed');
        $plan=$shop->run($c,$a,$id,'preview');
        self::assertSame('PE-A',$plan['unit']);
        $this->denied(fn()=>$shop->run($c,$a,$id,'reserve',$plan['digest'],['L1','L3']));
        $this->assertDatabaseCount('sp01_movements',3);
        $lots=['L1','L2'];
        $reserve=$shop->run($c,$other,$id,'reserve',$plan['digest'],$lots);
        $this->assertDatabaseHas('sp01_lots',['lot'=>'L1','reserved'=>2,'on_hand'=>2]);
        self::assertTrue($shop->run($c,$other,$id,'reserve',$plan['digest'],$lots)['replayed']);
        $this->denied(fn()=>$shop->run($c,$other,$id,'approve',$reserve['digest']));
        $this->denied(fn()=>$shop->run($c,$check,$id,'approve',$plan['digest']));
        $sold=$shop->run($c,$check,$id,'approve',$reserve['digest']);
        self::assertTrue($shop->run($c,$check,$id,'approve',$reserve['digest'])['replayed']);
        $this->assertDatabaseHas('sp01_lots',['lot'=>'L1','reserved'=>0,'on_hand'=>0]);
        $this->assertDatabaseHas('sp01_lots',['lot'=>'L3','reserved'=>0,'on_hand'=>1]);
        foreach ($sold['lines'] as $i=>$sale) {
            $this->invoice('SALE'.$i,'issued',$sale['total_cents']);
            $purchase[]=['stock'=>$sale['source'],'invoice'=>'SALE'.$i];
        }
        $posted=$this->commitBatch($purchase);
        self::assertSame(250,$posted['result_cents']);
        self::assertSame(80,$posted['assets']['inventory']);
        self::assertSame(610,$posted['open_items']['receivable']);
        $returned=$shop->run($c,$check,$id,'return',$sold['digest']);
        self::assertTrue($shop->run($c,$check,$id,'return',$sold['digest'])['replayed']);
        foreach ($returned['lines'] as $i=>$sale) {
            $this->invoice('REF'.$i,'credit',$sale['total_cents'],['source'=>'SALE'.$i]);
            $refund[]=['stock'=>$sale['return_source'],'invoice'=>'REF'.$i];
        }
        $final=$this->commitBatch($refund);
        self::assertSame(0,$final['open_items']['receivable']);
        self::assertSame(0,$final['result_cents']);
        self::assertSame(330,$final['assets']['inventory']);
        self::assertSame(0,$this->commitBatch()['new_journals']);
        $this->portable($final);
        DB::table('audit_logs')->where('event_type','sp02.shop_verified')->delete();
        $this->denied(fn()=>$this->preview());
    }
}
