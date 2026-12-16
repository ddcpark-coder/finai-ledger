<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class SupplierReturn
{
    private static function check(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid supplier return or stale financial preview.');
    }

    private static function note(array $r,string $credit,string $invoice,int $quantity): string
    {
        return json_encode(['receipt'=>$r['receipt'],'lot'=>$r['lot'],'serial'=>$r['serial'] ?? null]
            + compact('credit','invoice','quantity'),JSON_THROW_ON_ERROR);
    }

    // Bind only the immutable archive and this note, so later annotations remain possible.
    public static function evidence(int $company,int $actor,object $row,string $origin): array
    {
        self::check(str_starts_with($origin,'GR:'));
        $receipt=substr($origin,3);
        $credit=substr($row->source,3);
        $document=DB::table('sp01_procurement')->where('company_id',$company)->where('category','receipt')
            ->where('reference',$receipt)->value('document');
        $doc=app(DocumentRegister::class)->run($company,$actor,compact('document'),'sp01.document');
        $r=array_column($doc['snapshot']['order']['receipts'],null,'receipt')[$receipt] ?? null;
        $note=array_column($doc['notes'],null,'key')['RT_'.$credit] ?? null;
        $invoice=json_decode($note['note'] ?? '',true)['invoice'] ?? null;
        self::check(is_string($invoice) && $r && $r['source']===$origin && $r['sku']===$row->sku &&
            $r['lot']===$row->lot && (int)$note['actor']===(int)$row->actor_id &&
            $note['note']===self::note($r,$credit,$invoice,(int)$row->quantity));
        return compact('document','receipt','invoice')+['serial'=>$r['serial'] ?? null,
            'archive_digest'=>$doc['digest'],'note_digest'=>$note['digest']];
    }

    public function run(int $company,int $actor,array $input): array
    {
        self::check(app()->environment('local','testing') && config('finai.synthetic_commerce_staging_enabled',false));
        foreach (['orders.read','orders.write','ledger.read','ledger.post'] as $permission) {
            CompanyWorkflowAccess::requirePermission($company,$actor,$permission);
        }
        $keys=['document','receipt','sku','lot','invoice','credit'];
        self::check(!array_diff(array_keys($input),$keys,['serial','quantity','period','digest']));
        foreach ($keys as $key) {
            self::check(is_string($input[$key] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$input[$key]));
        }
        self::check(strlen($input['credit'])<=60 && !preg_match('/^(SP02CRM_|SYN-OUT-)/i',$input['credit']) &&
            is_int($input['quantity'] ?? null) && $input['quantity']>0 && $input['quantity']<=10000 &&
            ($input['period'] ?? null)===now()->format('Y-m') && is_string($input['digest'] ?? null));
        return DB::transaction(function () use ($company,$actor,$input) {
            ['document'=>$document,'receipt'=>$receipt,'sku'=>$sku,'lot'=>$lot,'invoice'=>$invoice,
                'credit'=>$credit,'quantity'=>$quantity,'period'=>$period]=$input;
            DB::table('companies')->lockForUpdate()->find($company);
            self::check(!FinanceBook::closed($company,$period));
            FinanceBook::requireWritableMonth($company,$period);
            $posted=DB::table('sp02_postings')->where('company_id',$company);
            self::check((clone $posted)->where('stock_source','GR:'.$receipt)->where('invoice',$invoice)->exists());
            $preview=app(UnifiedFinancialPreview::class);
            $before=$preview->report($company,$actor,$period,[]);
            self::check(hash_equals($before['digest'],$input['digest']) && count($before['sources'])===$posted->count());
            $order=app(Procurement::class)->run($company,$actor,compact('document'),'sp01.procurement');
            $r=array_column($order['receipts'],null,'receipt')[$receipt] ?? null;
            self::check($r && $r['sku']===$sku && $r['lot']===$lot && $r['source']==='GR:'.$receipt &&
                ($r['serial'] ?? null)===($input['serial'] ?? null) && $quantity<=$r['quantity']);
            $lots=DB::table('sp01_lots')->where('company_id',$company)->where(compact('sku','lot'));
            $stock=$lots->lockForUpdate()->first();
            self::check($stock && $stock->on_hand-$stock->reserved>=$quantity && (int)$stock->unit_cost===$r['unit_cents']);
            $docs=DB::table('sp01_invoices')->where('company_id',$company);
            self::check(!(clone $docs)->where('document',$credit)->exists());
            $bill=json_decode($docs->where('document',$invoice)->value('snapshot') ?? '',true);
            self::check(($bill['kind'] ?? '')==='received' && $bill['document']===$invoice &&
                $bill['net_cents']===$r['quantity']*$r['unit_cents'] && isset($bill['vat_bps']));
            $net=$quantity*$r['unit_cents'];
            $rate=$bill['vat_bps'];
            // The preview has verified every existing invoice snapshot under the company lock.
            $remaining=[$bill['net_cents'],$bill['tax_cents']];
            foreach (DB::table('sp01_invoices')->where('company_id',$company)->orderBy('id')->get() as $row) {
                $previous=json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                if ($previous['kind']==='credit' && $previous['source']===$invoice) {
                    $remaining[0]-=$previous['net_cents'];
                    $remaining[1]-=$previous['tax_cents'];
                }
            }
            $tax=FinanceBook::allocatedCreditTax($bill,$remaining,$net);
            $items=app(BankBook::class)->run($company,$actor,compact('period'),'sp01.openItems')['items'];
            $open=array_column($items,'open_cents','document')[$invoice] ?? null;
            self::check(is_int($open));
            app(LedgerArchive::class)->run($company,$actor,'sp01.archive',compact('document'));
            $register=app(DocumentRegister::class);
            $doc=$register->run($company,$actor,compact('document'),'sp01.document');
            self::check($doc['snapshot']['order']===$order && !in_array('RT_'.$credit,array_column($doc['notes'],'key'),true));
            $data=['period'=>$period,'kind'=>'credit','document'=>$credit,'source'=>$invoice,'net_cents'=>$net,'vat_bps'=>$rate,
                'tax_cents'=>$tax,'allocated_tax'=>true];
            if ($net+$tax>$open) $data['refund']=true;
            app(FinanceBook::class)->run($company,$actor,$data,'sp01.invoice');
            $source='SR:'.$credit;
            $identity=['company_id'=>$company,'actor_id'=>$actor,'source'=>$source];
            $lots->decrement('on_hand',$quantity);
            DB::table('sp01_movements')->insert($identity+compact('sku','lot','quantity')+[
                'cost_cents'=>$net,'total_cents'=>$net,'kind'=>'supplier_return','status'=>'posted','created_at'=>now()]);
            DB::table('sp01_journal')->insert($identity+['debit'=>'payable','credit'=>'inventory',
                'amount_cents'=>$net,'posted_at'=>now()]);
            $register->run($company,$actor,['document'=>$document,'key'=>'RT_'.$credit,'version'=>$doc['version'],
                'note'=>self::note($r,$credit,$invoice,$quantity)],'sp01.annotate');
            $links=[['stock'=>$source,'invoice'=>$credit]];
            $after=$preview->report($company,$actor,$period,$links);
            return app(UnifiedJournal::class)->run($company,$actor,$period,$links,$after['digest']);
        });
    }
}
