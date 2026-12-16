<?php
declare(strict_types=1);
namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use App\Domain\Accounting\{CommerceFinancialReport,CommercePostingBridge};
use DomainException;
use Illuminate\Support\Facades\{DB,Schema};

/** The read and write paths reconstruct exactly the same capped source plan. */
final class UnifiedFinancialPreview
{
    private function check(bool $valid): void
    {
        if (!$valid) throw new DomainException('Source evidence or cutoff mismatch.');
    }

    public function report(int $company,int $actor,string $period,array $links): array
    {
        return $this->prepare($company,$actor,$period,$links)['report'];
    }

    public function prepare(int $company,int $actor,string $period,array $links): array
    {
        $this->check(app()->environment('local','testing') &&
            config('finai.synthetic_commerce_staging_enabled',false) &&
            preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$period) &&
            array_is_list($links) && count($links)<=10000);
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        CompanyWorkflowAccess::requirePermission($company,$actor,'ledger.read');
        return DB::transaction(function () use ($company,$actor,$period,$links) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            app(StockLedger::class)->reconcile($company,$actor);
            $open=app(BankBook::class)->run($company,$actor,compact('period'),'sp01.openItems');
            $statements=app(FinancialStatements::class)->report($company,$actor,$period);
            $finance=app(FinanceBook::class)->run($company,$actor,compact('period'),'sp01.finance');
            $read=function ($table) use ($company) {
                $rows=DB::table($table)->where('company_id',$company)->orderBy('id')->lockForUpdate()->limit(10001)->get();
                $this->check($rows->count()<=10000);
                return $rows;
            };
            $stock=$invoices=$bank=$mapped=$events=$byStock=$seen=$dates=$evidence=$shops=[];
            foreach ($read('sp01_journal') as $line) {
                $month=substr($line->posted_at,0,7);
                $this->check(($dates[$line->source] ?? $month)===$month);
                $dates[$line->source]=$month;
            }
            foreach ($read('sp01_movements') as $row) {
                // A reservation does not become an accounting event until approval.
                if ($row->status==='reserved') continue;
                $month=$dates[$row->source] ?? null;
                $this->check(is_string($month) && substr($row->created_at,0,7)<=$month);
                if ($month>$period) continue;
                $id='m'.$row->id;
                $mapped[$row->source]=$id;
                $keyLot=$row->sku.'|'.$row->lot;
                if ($row->kind==='receipt') $origins[$keyLot]=$row->source;
                $item=['id'=>$id,'period'=>$month,'kind'=>$row->kind,'net_cents'=>(int)$row->total_cents,
                    'cost_cents'=>(int)$row->cost_cents,'original'=>$mapped[$row->original] ?? null];
                $stock[]=$item;
                $evidence[$id]=['stock'=>$row->source,'sku'=>$row->sku,'lot'=>$row->lot,
                    'quantity'=>(int)$row->quantity,'movement'=>$item];
                if ($row->kind==='supplier_return') {
                    $origin=$origins[$keyLot] ?? '';
                    $proof=SupplierReturn::evidence($company,$actor,$row,$origin);
                    $stock[count($stock)-1]['original']=$mapped[$origin] ?? null;
                    $stock[count($stock)-1]['credit']=substr($row->source,3);
                    $stock[count($stock)-1]['invoice']=$proof['invoice'];
                    $evidence[$id]['supplier_return']=$proof;
                }
                if (preg_match('/^(RMA:)?SHOP:([1-9][0-9]*):([1-9][0-9]*)$/D',$row->source,$match)) {
                    $oid=(int)$match[2];
                    $order=$shops[$oid] ??= app(ShopFulfilment::class)->run($company,$actor,$oid,'preview');
                    $line=$order['lines'][(int)$match[3]-1] ?? null;
                    $this->check($line && ($line[$match[1]?'return_source':'source'] ?? '')===$row->source &&
                        $row->lot===$line['lot'] && $row->sku===$line['sku'] &&
                        (int)$row->total_cents===$line['total_cents'] && (int)$row->quantity===$line['quantity']);
                    $evidence[$id]['shop']=array_intersect_key($order,array_flip(
                        ['provider','external_order_id','warehouse','unit','fingerprint','id']));
                }
                if (!in_array($row->kind,['receipt','external','supplier_return'],true)) $events['stock:'.$id]=$evidence[$id]+['period'=>$month];
            }
            foreach ($read('sp01_invoices') as $row) {
                if ($row->period>$period) continue;
                $d=json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                $invoices[]=['id'=>$row->document]+$d;
                $events['invoice:'.$row->document]=['period'=>$row->period,'document'=>$row->document,
                    'reference'=>$d['source'] ?? $row->document,'digest'=>$row->digest];
                if (isset($d['refund_cents'])) {
                    $events['refundDue:'.$row->document]=['period'=>$row->period,'reference'=>$d['source'],
                        'credit_note'=>$row->document,'digest'=>$row->digest];
                }
            }
            $crm=[];
            foreach ($invoices as $invoice) {
                if (!str_starts_with(strtoupper($invoice['id']),'SP02CRM_')) continue;
                $id=$invoice['id'];
                $data=app(CrmInvoiceBridge::class)->evidence($company,$actor,(int)substr($id,8),$invoice['period']);
                foreach ($data['input'] as $field=>$value) $this->check($invoice[$field]===$value);
                $ref=$data['proof']['stock'];
                $this->check(!isset($crm[$ref]) && !isset($invoice['source']) && !isset($invoice['advance']));
                $crm[$ref]=$id;
                $events['invoice:'.$id]['crm']=$data['proof'];
            }
            if (Schema::hasTable('sp02_postings')) {
                foreach ($read('sp02_postings') as $row) {
                    if ($row->period<=$period && $row->stock_source!==null) {
                        $byStock[$row->stock_source]=$row->invoice;
                    }
                }
            }
            foreach ($links as $link) {
                $key=$link['stock'] ?? null;
                $invoice=$link['invoice'] ?? null;
                $this->check(is_string($key) && is_string($invoice) && isset($mapped[$key]) &&
                    !isset($seen[$key]) && ($byStock[$key] ?? $invoice)===$invoice);
                $seen[$key]=true;
                $byStock[$key]=$invoice;
            }
            foreach ($mapped as $ref=>$id) {
                if (!str_starts_with(strtoupper($ref),'SP01:SP02CRM_')) continue;
                $this->check(isset($crm[$ref]) && ($byStock[$ref] ?? $crm[$ref])===$crm[$ref]);
                $byStock[$ref]=$crm[$ref];
            }
            foreach ($crm as $ref=>$id) $this->check(($byStock[$ref] ?? null)===$id);
            $pairs=[];
            foreach ($byStock as $key=>$invoice) {
                $this->check(isset($mapped[$key],$events['invoice:'.$invoice]));
                $id=$mapped[$key];
                $pairs[]=['stock'=>$id,'invoice'=>$invoice];
                $events['invoice:'.$invoice]['link']=$evidence[$id];
            }
            foreach ($read('sp01_statements') as $row) {
                if ($row->period>$period) continue;
                $batch=json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                foreach ($batch['entries'] as $index=>$entry) {
                    $id=hash('sha256',$row->statement.':'.$index);
                    $bank[]=['id'=>$id,'invoice'=>$entry['reference'],'amount_cents'=>$entry['amount_cents'],
                        'period'=>$row->period,'direction'=>$batch['lines'][$index]['direction']];
                    $events['payment:'.$id]=['period'=>$row->period,'reference'=>$entry['reference'],
                        'statement'=>$row->statement,'line'=>$index+1,'digest'=>$row->digest];
                }
            }
            $plan=CommercePostingBridge::reconcile($stock,$invoices,$pairs,$bank);
            foreach ($plan['refunds'] as $id=>$account) $events['refundDue:'.$id]['refund_account']=$account;
            $report=CommerceFinancialReport::fromReconciliation($plan,$invoices);
            $check=array_column($statements['accounts'],'balance_cents','account');
            foreach (['bank','receivable','payable','input_tax','output_tax','revenue','customer_advances'] as $name) {
                $this->check($check[$name]===($plan['balances'][$name] ?? 0));
            }
            $this->check(count($open['items'])===count($plan['outstanding']));
            foreach ($open['items'] as $item) {
                $this->check(($plan['outstanding'][$item['document']] ?? null)===$item['open_cents']);
            }
            $this->check($open['receivable_cents']===$report['open_items']['receivable'] &&
                $open['payable_cents']===$report['open_items']['payable']);
            $monthly=$sources=[];
            foreach ($plan['entries'] as $entry) {
                $key=$entry['source'];
                $events[$key]['entries'][]=$entry;
                if ($events[$key]['period']===$period) {
                    foreach (['debit'=>1,'credit'=>-1] as $side=>$sign) {
                        $account=$entry[$side];
                        $monthly[$account]=($monthly[$account] ?? 0)+$sign*$entry['amount_cents'];
                    }
                }
            }
            foreach ($events as $key=>&$event) {
                $event['reverse']=$plan['reversals'][$key] ?? null;
                $sources[]=['event'=>$key]+$event;
            }
            unset($event);
            $digest=hash('sha256',json_encode([$company,$period,$events],JSON_THROW_ON_ERROR));
            $report+=['period'=>$period,'demo_only'=>true,'persistent'=>false,'digest'=>$digest,'sources'=>$sources,
                'tax_register'=>$finance['tax_register'],'closed'=>$finance['closed'],
                'month_result_cents'=>-($monthly['revenue'] ?? 0)-($monthly['cost_of_sales'] ?? 0)-($monthly['expense'] ?? 0),
                'margin_cents'=>$report['revenue_cents']-$report['cost_of_sales_cents'],
                'net_cash_cents'=>$check['bank'],'debit_cents'=>$plan['debit_cents'],'credit_cents'=>$plan['credit_cents']];
            return compact('events','report','open');
        });
    }
}
