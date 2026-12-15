<?php
declare(strict_types=1);

namespace App\Domain\Accounting;

use DomainException;

/** Synthetic reconciliation only. Explicit document links, no inferred matches or writes.
 * Stock receipts and sales are replaced by invoice recognition; inventory cost is retained.
 * Returns, advances and partial/multiple links are deliberately rejected until supported.
 */
final class CommercePostingBridge
{
    public static function reconcile(array $stock, array $invoices, array $links, array $bank = []): array
    {
        foreach ([$stock,$invoices,$links,$bank] as $set) {
            if (!array_is_list($set) || count($set)>10000) {
                throw new DomainException('Invalid reconciliation input.');
            }
        }
        $index = static function(array $rows): array {
            $result = [];
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$id) || isset($result[$id])) {
                    throw new DomainException('Invalid or duplicate document.');
                }
                $result[$id] = $row;
            }
            return $result;
        };
        $s = $index($stock);
        $f = $index($invoices);
        $used = $matched = $entries = [];
        $emit = static function(string $source,string $debit,string $credit,int $amount) use (&$entries): void {
            if ($amount<1) {
                throw new DomainException('Invalid amount.');
            }
            $entries[] = ['source'=>$source,'debit'=>$debit,'credit'=>$credit,'amount_cents'=>$amount];
        };
        $amount = static function(array $row,string $key): int {
            $n = $row[$key] ?? null;
            if (!is_int($n) || $n<0 || $n>1000000000) {
                throw new DomainException('Invalid document amount.');
            }
            return $n;
        };
        foreach ($links as $link) {
            $sid = $link['stock'] ?? null;
            $fid = $link['invoice'] ?? null;
            if (!is_string($sid) || !is_string($fid) || !isset($s[$sid],$f[$fid]) ||
                isset($matched[$sid]) || isset($used[$fid])) {
                throw new DomainException('Missing or duplicate document link.');
            }
            $movement = $s[$sid];
            $invoice = $f[$fid];
            $kind = $movement['kind'] ?? null;
            if (!in_array($kind,['receipt','sale'],true) ||
                ($invoice['kind'] ?? null) !== ($kind==='receipt'?'received':'issued') ||
                $amount($movement,'net_cents') !== $amount($invoice,'net_cents')) {
                throw new DomainException('Document link mismatch.');
            }
            $matched[$sid]=$fid;
            $used[$fid]=$sid;
        }
        foreach ($s as $id=>$row) {
            $kind = $row['kind'] ?? null;
            if (in_array($kind,['receipt','sale'],true)) {
                if (!isset($matched[$id])) {
                    throw new DomainException('Unlinked stock recognition.');
                }
                if ($kind==='sale') {
                    $emit('stock:'.$id,'cost_of_sales','inventory',$amount($row,'cost_cents'));
                } elseif ($amount($row,'cost_cents') !== $amount($row,'net_cents')) {
                    throw new DomainException('Receipt valuation mismatch.');
                }
            } elseif ($kind==='issue') {
                $emit('stock:'.$id,'wip','inventory',$amount($row,'cost_cents'));
            } elseif ($kind==='finish') {
                $emit('stock:'.$id,'inventory','wip',$amount($row,'cost_cents'));
            } else {
                throw new DomainException('Unsupported movement.');
            }
        }
        $outstanding = [];
        foreach ($f as $id=>$row) {
            $kind=$row['kind'] ?? null;
            $net=$amount($row,'net_cents');
            $tax=$amount($row,'tax_cents');
            if ($net<1 || !in_array($kind,['issued','received'],true)) {
                throw new DomainException('Unsupported invoice.');
            }
            if ($kind==='issued') {
                $emit('invoice:'.$id,'receivable','revenue',$net);
                if ($tax) $emit('invoice:'.$id,'receivable','output_tax',$tax);
            } else {
                $emit('invoice:'.$id,isset($used[$id])?'inventory':'expense','payable',$net);
                if ($tax) $emit('invoice:'.$id,'input_tax','payable',$tax);
            }
            $outstanding[$id]=$net+$tax;
        }
        foreach ($index($bank) as $id=>$row) {
            $reference=$row['invoice'] ?? null;
            if (!is_string($reference) || !isset($f[$reference])) {
                throw new DomainException('Unknown payment reference.');
            }
            $value=$amount($row,'amount_cents');
            if ($value<1 || $value>$outstanding[$reference]) {
                throw new DomainException('Payment exceeds outstanding amount.');
            }
            $outstanding[$reference]-=$value;
            $incoming=$f[$reference]['kind']==='issued';
            $emit('payment:'.$id,$incoming?'bank':'payable',$incoming?'receivable':'bank',$value);
        }
        $summary = UnifiedPostingControl::summarize($entries);
        return $summary + ['outstanding'=>$outstanding,'links'=>$matched,'scope'=>'synthetic_reconciliation','entries'=>$entries];
    }
}
