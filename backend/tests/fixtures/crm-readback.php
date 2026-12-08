<?php
// Test-only subprocess: no migrations, no network, no financial writes.
if (PHP_SAPI!=='cli' || getenv('APP_ENV')!=='testing' || $argc!==7) exit(64);
[$script,$file,$company,$actor,$outsider,$deal,$invoice]=$argv;
foreach ([$company,$actor,$outsider,$invoice] as $id)
    if (!preg_match('/^[1-9][0-9]{0,8}$/D',$id)) exit(64);
if (!preg_match('/^SYN-CRM-[A-Z0-9-]{2,40}$/D',$deal)) exit(64);
$root=dirname(__DIR__,2);
require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';
if ($app->configurationIsCached()) exit(65);
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.default')!=='sqlite' ||
    config('database.connections.sqlite.database')!==':memory:') exit(65);
config([
    'database.connections.sqlite.database'=>$file,'finai.synthetic_crm_qa_file'=>$file,
    'finai.synthetic_crm_persistence_enabled'=>true,'finai.synthetic_commercial_chain_enabled'=>true,
    'finai.synthetic_issued_invoice_policy_enabled'=>true,'finai.synthetic_open_item_settlement_enabled'=>true,
]);
if (!\App\Application\CRM\CrmQaDatabase::allowed()) exit(65);
\Illuminate\Support\Facades\DB::statement('PRAGMA query_only=ON');
$cases=$app->make(\App\Application\CRM\SyntheticCrmCase::class);
try {
    $record=$cases->read((int)$company,(int)$actor,$deal);
    $history=$cases->invoiceHistory((int)$company,(int)$actor,$deal,(int)$invoice,'2026-11-30');
    try {
        $cases->invoiceHistory((int)$company,(int)$outsider,$deal,(int)$invoice,'2026-11-30');
        exit(66);
    } catch (\DomainException) {}
    echo json_encode(['recordHash'=>hash('sha256',json_encode($record,JSON_THROW_ON_ERROR)),
        'historyHash'=>hash('sha256',json_encode($history,JSON_THROW_ON_ERROR)),
        'foreignDenied'=>true,'readOnly'=>true],JSON_THROW_ON_ERROR);
} catch (\Throwable) {fwrite(STDERR,"CRM_READBACK_REJECTED\n");exit(67);}
