<?php
declare(strict_types=1);
use App\Models\{Company,User};
use App\Application\Sp01\{FinanceBook,ShopFulfilment,BankBook};
use App\Application\Integrations\SyntheticCommerceReview;
use Illuminate\Support\Facades\Schema;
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
foreach (['orders.approve','orders.write','orders.read','ledger.post','ledger.read','ledger.close_period'] as $key) {
    $id=DB::table('permissions')->insertGetId(['key'=>$key,'name'=>$key]);
    DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
}
foreach (['one','two'] as $who) {
    $u=User::create(['name'=>$who,'email'=>$who.'@example.test','password'=>$phrase,'active'=>true]);
    $u->markEmailAsVerified();
    $actors[$who]=$u->id;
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
Schema::create('warehouses',function ($t) {
    $t->id();$t->unsignedBigInteger('company_id');$t->boolean('active')->default(true);
});
(require __DIR__.'/../backend/database/migrations/2026_11_14_000023_create_business_units_and_commerce_inbox.php')->up();
$unit=DB::table('business_units')->insertGetId(['company_id'=>$c,'code'=>'PE-02','name'=>'Synthetic unit']);
$warehouse=DB::table('warehouses')->insertGetId(['company_id'=>$c]);
DB::table('business_unit_warehouses')->insert(['company_id'=>$c,'business_unit_id'=>$unit,'warehouse_id'=>$warehouse]);
$conn=DB::table('commerce_connections')->insertGetId(['company_id'=>$c,'provider'=>'shopify','code'=>'SYN-SHOP-01','status'=>'draft']);
DB::table('commerce_sku_mappings')->insert(['company_id'=>$c,'connection_id'=>$conn,'external_sku'=>'SYN-BOX','internal_sku'=>'BOX']);
$shop=app(ShopFulfilment::class);
$shop->receive($c,$a,['warehouse_id'=>$warehouse,'source'=>'GR1','sku'=>'BOX','lot'=>'L1','quantity'=>$q,'unit_cents'=>$cost]);
$format=fn(int $n)=>sprintf('%d.%02d',intdiv($n,100),$n%100);
$raw=json_encode(['id'=>7001,'demoOnly'=>true,'issuedAt'=>gmdate('Y-m-d\TH:i:s\Z'),'currency'=>'EUR',
    'total_price'=>$format($price*$q),'line_items'=>[['sku'=>'SYN-BOX','quantity'=>$q,'price'=>$format($price)]]],JSON_THROW_ON_ERROR);
$secret=bin2hex(random_bytes(24));
$headers=['Content-Type'=>'application/json','X-Shopify-Topic'=>'orders/create',
    'X-Shopify-Hmac-SHA256'=>base64_encode(hash_hmac('sha256',$raw,$secret,true)),
    'X-Shopify-Shop-Domain'=>'synthetic-shop.myshopify.com','X-Shopify-Webhook-Id'=>'11111111-2222-4333-8444-555555555555'];
$receipt=$shop->stage($c,$a,'shopify',$raw,$headers,$secret,'SYN-SHOP-01',$warehouse);
$order=(int)$receipt['id'];
app(SyntheticCommerceReview::class)->decide($c,$actors['one'],$order,'reviewed');
foreach (['P'=>'received','S'=>'issued'] as $document=>$kind) {
    app(FinanceBook::class)->run($c,$a,compact('period','kind','document')+['net_cents'=>$document==='P'?$cost*$q:$price*$q,'vat_bps'=>$rate],'sp01.invoice');
}
app(BankBook::class)->run($c,$a,compact('period')+['statement'=>'M','lines'=>[
    ['reference'=>'P','direction'=>'out','amount_cents'=>12200],['reference'=>'S','direction'=>'in','amount_cents'=>18300]]],'sp01.statement');
// Separate tenant for the return scenario, leaving the paid-sale fixture unchanged.
$returnCompany=Company::create(['name'=>'SP02 Return QA','active'=>true])->id;
foreach ($actors as $actor) {
    User::findOrFail($actor)->companies()->attach($returnCompany,['role_id'=>$role,'status'=>'active','joined_at'=>now()]);
}
$readerRole=DB::table('roles')->insertGetId(['key'=>'sp02-ci-reader','name'=>'CI reader','system'=>true]);
foreach (['orders.read','ledger.read'] as $key) {
    DB::table('permission_role')->insert(['role_id'=>$readerRole,'permission_id'=>DB::table('permissions')->where('key',$key)->value('id')]);
}
$reader=User::create(['name'=>'reader','email'=>'reader@example.test','password'=>$phrase,'active'=>true]);
$reader->markEmailAsVerified();
$reader->companies()->attach($returnCompany,['role_id'=>$readerRole,'status'=>'active','joined_at'=>now()]);
$returnYear=DB::table('fiscal_years')->insertGetId(['company_id'=>$returnCompany,'year'=>now()->year,'starts_on'=>now()->format('Y-01-01'),'ends_on'=>now()->format('Y-12-31')]);
DB::table('accounting_periods')->insert(['fiscal_year_id'=>$returnYear,'period_no'=>now()->month,'starts_on'=>$period.'-01','ends_on'=>now()->format('Y-m-t')]);
foreach (['bank','receivable','payable','inventory','cost_of_sales','revenue','input_tax','output_tax'] as $name) {
    DB::table('accounts')->insert(['company_id'=>$returnCompany,'code'=>'SP02:'.$name,'name'=>$name,'type'=>'sp02_'.$name,
        'requires_open_item'=>in_array($name,['receivable','payable'],true)]);
}
$proc=app(\App\Application\Sp01\Procurement::class);
$plan=app(\App\Application\Sp01\MaterialPlan::class);
$doc=['document'=>'RETPO'];
$bom=['units'=>2,'lines'=>[['sku'=>'RETBOX','per_unit'=>1]]];
$digest=$plan->run($returnCompany,$a,$bom,'sp01.plan')['digest'];
$plan->run($returnCompany,$a,$bom+$doc+compact('digest'),'sp01.savePlan');
$proc->run($returnCompany,$a,['partner'=>'RETV','kind'=>'supplier'],'sp01.partner');
app(\App\Application\Sp01\WorkDocument::class)->run($returnCompany,$a,$doc,'sp01.purchase');
$proc->run($returnCompany,$a,$doc+['partner'=>'RETV'],'sp01.purchaseOrder');
$proc->run($returnCompany,$a,$doc+['receipt'=>'RETR','sku'=>'RETBOX','lot'=>'RETL','quantity'=>2,'unit_cents'=>500],'sp01.goodsReceipt');
app(FinanceBook::class)->run($returnCompany,$a,compact('period')+['kind'=>'received','document'=>'RETP','net_cents'=>1000,'vat_bps'=>2200],'sp01.invoice');
// Pay only half: first return offsets the unpaid amount, the second creates a refund receivable.
app(BankBook::class)->run($returnCompany,$a,compact('period')+['statement'=>'RETPAY','lines'=>[
    ['reference'=>'RETP','direction'=>'out','amount_cents'=>610]]],'sp01.statement');
$links=[['stock'=>'GR:RETR','invoice'=>'RETP']];
$preview=app(\App\Application\Sp01\UnifiedFinancialPreview::class)->report($returnCompany,$a,$period,$links);
app(\App\Application\Sp01\UnifiedJournal::class)->run($returnCompany,$a,$period,$links,$preview['digest']);
echo json_encode(compact('c','period','order','returnCompany'),JSON_THROW_ON_ERROR);
