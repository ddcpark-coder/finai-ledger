<?php
declare(strict_types=1);
use App\Models\{Company,User};
use App\Application\Sp01\{StockLedger,FinanceBook,CommerceEngine,BankBook};
use Illuminate\Support\Facades\DB;
require __DIR__.'/../backend/vendor/autoload.php';
$app=require __DIR__.'/../backend/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (getenv('GITHUB_ACTIONS')!=='true' || !$app->environment('testing') ||
    config('database.connections.mysql.host')!=='127.0.0.1' ||
    (int)config('database.connections.mysql.port')!==33306 ||
    DB::connection()->getDriverName()!=='mysql' || DB::connection()->getDatabaseName()!=='finai_sp02_ci' ||
    DB::table('users')->exists() || DB::table('companies')->exists()) exit(42);
$phrase=stream_get_contents(STDIN);
if (strlen($phrase)!==64) exit(43);
$case=json_decode(file_get_contents(__DIR__.'/fixtures/sp02-paid-sale.json'),true,8,JSON_THROW_ON_ERROR);
if ($case['syntheticOnly']!==true || $case['currency']!=='EUR') exit(45);
$q=$case['quantity'];
$cost=$case['unit_cost_cents'];
$price=$case['unit_price_cents'];
$rate=$case['vat_bps'];
$c=Company::create(['name'=>'SP02 QA','active'=>true])->id;
$role=DB::table('roles')->insertGetId(['key'=>'sp02-ci','name'=>'CI','system'=>true]);
foreach (['orders.write','orders.read','ledger.post','ledger.read','ledger.close_period'] as $key) {
    $id=DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
    DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
}
foreach (['one','two'] as $who) {
    $u=User::create(['name'=>$who,'email'=>$who.'@example.test','password'=>$phrase,'active'=>true]);
    $u->markEmailAsVerified();
    $u->companies()->attach($c,['role_id'=>$role,'status'=>'active','joined_at'=>now()]);
}
$a=$u->id;
$period=now()->format('Y-m');
$year=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>now()->year,'starts_on'=>now()->format('Y-01-01'),'ends_on'=>now()->format('Y-12-31')]);
DB::table('accounting_periods')->insert(['fiscal_year_id'=>$year,'period_no'=>now()->month,'starts_on'=>$period.'-01','ends_on'=>now()->format('Y-m-t')]);
foreach (['bank','receivable','payable','inventory','cost_of_sales','revenue','input_tax','output_tax'] as $name) {
    DB::table('accounts')->insert(['company_id'=>$c,'code'=>'SP02:'.$name,'name'=>$name,'type'=>'sp02_'.$name,
        'requires_open_item'=>in_array($name,['receivable','payable'],true)]);
}
app(StockLedger::class)->receive($c,$a,'GR1','BOX','L1',$q,$cost);
$event=app(CommerceEngine::class)->ingest($c,$a,['channel'=>'commerce','sku'=>'BOX','lot'=>'L1','quantity'=>$q,'unit_cents'=>$price,'event_key'=>'SALE']);
if ($event['status']!=='processed') exit(44);
foreach (['P'=>'received','S'=>'issued'] as $document=>$kind) {
    app(FinanceBook::class)->run($c,$a,compact('period','kind','document')+['net_cents'=>$document==='P'?$cost*$q:$price*$q,'vat_bps'=>$rate],'sp01.invoice');
}
app(BankBook::class)->run($c,$a,compact('period')+['statement'=>'M','lines'=>[
    ['reference'=>'P','direction'=>'out','amount_cents'=>12200],['reference'=>'S','direction'=>'in','amount_cents'=>18300]]],'sp01.statement');
echo json_encode(compact('c','period'),JSON_THROW_ON_ERROR);
