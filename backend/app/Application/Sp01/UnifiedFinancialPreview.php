<?php
declare(strict_types=1);
namespace App\Application\Sp01;
use App\Application\Integrations\CompanyWorkflowAccess;
use App\Domain\Accounting\CommerceFinancialReport;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Read-only cumulative reconciliation, explicit links supplied for this preview only. */
final class UnifiedFinancialPreview
{
    public function report(int $company,int $actor,string $period,array $links): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled',false) ||
            !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$period)) {
            throw new DomainException('Preview disabled.');
        }
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        CompanyWorkflowAccess::requirePermission($company,$actor,'ledger.read');
        return DB::transaction(function () use ($company,$actor,$period,$links) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            app(StockLedger::class)->reconcile($company,$actor);
            $open=app(BankBook::class)->run($company,$actor,compact('period'),'sp01.openItems');
            $stock=$invoices=$bank=$mapped=[];
            $read=fn($table)=>DB::table($table)->where('company_id',$company)->orderBy('id')->lockForUpdate()->limit(10001)->get();
            $movements=$read('sp01_movements');
            $documents=$read('sp01_invoices');
            if ($movements->count()>10000 || $documents->count()>10000 || count($open['entries'])>10000) {
                throw new DomainException('Preview limit exceeded.');
            }
            // Until dated stock posting is supported, reject any future movement
            // or journal rather than silently reporting an incorrect cutoff.
            foreach ($read('sp01_journal') as $line) {
                if (substr((string)$line->posted_at,0,7)>$period) {
                    throw new DomainException('Stock cutoff unsupported.');
                }
            }
            foreach ($movements as $row) {
                if (substr((string)$row->created_at,0,7)>$period || $row->status!=='posted' ||
                    !in_array($row->kind,['receipt','sale','issue','finish'],true)) {
                    throw new DomainException('Unsupported stock state.');
                }
                $id='m'.(string)$row->id;
                $mapped[$row->source]=$id;
                $stock[]=['id'=>$id,'kind'=>$row->kind,'net_cents'=>(int)$row->total_cents,
                    'cost_cents'=>(int)$row->cost_cents];
            }
            foreach ($documents as $row) {
                if ($row->period>$period) continue;
                $d=json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                $invoices[]=['id'=>$row->document,'kind'=>$d['kind'],
                    'net_cents'=>$d['net_cents'],'tax_cents'=>$d['tax_cents']];
                if (($d['advance'] ?? null)!==null) {
                    throw new DomainException('Advance allocation unsupported.');
                }
            }
            foreach ($links as &$link) {
                if (!isset($mapped[$link['stock'] ?? ''])) {
                    throw new DomainException('Unknown stock source.');
                }
                $link['stock']=$mapped[$link['stock']];
            }
            unset($link);
            foreach ($open['entries'] as $i=>$entry) {
                $bank[]=['id'=>'b'.$i,'invoice'=>$entry['reference'],'amount_cents'=>$entry['amount_cents']];
            }
            $report=CommerceFinancialReport::build($stock,$invoices,$links,$bank);
            if ($report['open_items']['receivable']!==$open['receivable_cents'] ||
                $report['open_items']['payable']!==$open['payable_cents']) {
                throw new DomainException('Preview open items mismatch.');
            }
            return $report+['period'=>$period,'demo_only'=>true,'persistent'=>false];
        });
    }
}
