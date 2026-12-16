<?php
declare(strict_types=1);

namespace App\Domain\Accounting;

use DomainException;

/** Explicit links only. Finance owns tax and recognition, stock owns cost and WIP. */
final class CommercePostingBridge
{
    private static function check(bool $valid): void
    {
        if (!$valid) throw new DomainException('Invalid or ambiguous recognition.');
    }

    private static function index(array $rows): array
    {
        self::check(array_is_list($rows) && count($rows)<=10000);
        $result=[];
        foreach ($rows as $row) {
            $id=$row['id'] ?? null;
            self::check(is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$id) && !isset($result[$id]));
            $result[$id]=$row;
        }
        return $result;
    }

    private static function amount(array $row,string $key,int $max=1000000000): int
    {
        $n=$row[$key] ?? null;
        self::check(is_int($n) && $n>=0 && $n<=$max);
        return $n;
    }

    public static function reconcile(array $stock,array $invoices,array $links,array $bank=[]): array
    {
        $s=self::index($stock);
        $f=self::index($invoices);
        self::check(array_is_list($links) && count($links)<=10000);
        $used=$matched=$entries=$reversals=$returned=[];
        $emit=static function(string $source,string $debit,string $credit,int $amount) use (&$entries): void {
            self::check($amount>0);
            $entries[]=['source'=>$source,'debit'=>$debit,'credit'=>$credit,'amount_cents'=>$amount];
        };
        foreach ($links as $link) {
            $sid=$link['stock'] ?? null;
            $fid=$link['invoice'] ?? null;
            self::check(is_string($sid) && is_string($fid) && isset($s[$sid],$f[$fid]) &&
                !isset($matched[$sid]) && !isset($used[$fid]));
            $kind=match ($s[$sid]['kind'] ?? '') {
                'receipt','external'=>'received', 'sale'=>'issued', 'return','supplier_return'=>'credit',
                default=>throw new DomainException('Unsupported link.'),
            };
            self::check(($f[$fid]['kind'] ?? null)===$kind &&
                self::amount($s[$sid],'net_cents')===self::amount($f[$fid],'net_cents') &&
                ($s[$sid]['period'] ?? null)===($f[$fid]['period'] ?? null));
            $matched[$sid]=$fid;
            $used[$fid]=$sid;
        }
        foreach ($s as $id=>$row) {
            $kind=$row['kind'] ?? '';
            $cost=self::amount($row,'cost_cents',9007199254740991);
            $source='stock:'.$id;
            if (in_array($kind,['receipt','sale','return','supplier_return','external'],true)) {
                self::check(isset($matched[$id]));
            }
            switch ($kind) {
                case 'receipt': case 'external':
                    self::check($cost===$row['net_cents']);
                    break;
                case 'supplier_return':
                    $origin=$row['original'] ?? '';
                    self::check($cost===$row['net_cents'] && ($s[$origin]['kind'] ?? '')==='receipt' &&
                        $matched[$id]===($row['credit'] ?? null) && isset($matched[$origin]) &&
                        $matched[$origin]===($row['invoice'] ?? null) &&
                        ($f[$matched[$id]]['source'] ?? null)===$matched[$origin] &&
                        ($f[$matched[$id]]['vat_bps'] ?? null)===($f[$matched[$origin]]['vat_bps'] ?? null));
                    break;
                case 'sale':
                    $emit($source,'cost_of_sales','inventory',$cost);
                    break;
                case 'return':
                    $origin=$row['original'] ?? null;
                    $credit=$matched[$id];
                    self::check(is_string($origin) && isset($matched[$origin]) && !isset($returned[$origin]) &&
                        $s[$origin]['kind']==='sale' && $s[$origin]['cost_cents']===$cost &&
                        $s[$origin]['net_cents']===$row['net_cents'] &&
                        ($f[$credit]['source'] ?? null)===$matched[$origin] &&
                        $f[$credit]['tax_cents']===$f[$matched[$origin]]['tax_cents'] &&
                        ($s[$origin]['period'] ?? null)===($row['period'] ?? null));
                    $returned[$origin]=true;
                    $reversals[$source]='stock:'.$origin;
                    $reversals['invoice:'.$credit]='invoice:'.$matched[$origin];
                    $emit($source,'inventory','cost_of_sales',$cost);
                    break;
                case 'issue': $emit($source,'wip','inventory',$cost); break;
                case 'labor': case 'overhead':
                    $emit($source,'wip',$kind.'_accrual',$cost);
                    break;
                case 'finish': $emit($source,'inventory','wip',$cost); break;
                default: throw new DomainException('Unsupported movement.');
            }
        }

        $outstanding=$remaining=$advances=$refunds=$cutoffs=$months=[];
        $period=static fn(array $r)=>$r['period'] ?? '0000-00';
        foreach ($f as $id=>$row) {
            $kind=$row['kind'] ?? '';
            $months[$id]=$period($row);
            $net=self::amount($row,'net_cents');
            $tax=self::amount($row,'tax_cents');
            $source='invoice:'.$id;
            $advance=$row['advance'] ?? null;
            self::check($net>0 && ($advance===null || $kind==='issued'));
            if ($kind==='advance') {
                $advances[$id]=[$net,$tax];
                $emit($source,'bank','customer_advances',$net);
                if ($tax) $emit($source,'bank','output_tax',$tax);
                continue;
            }
            if ($kind==='credit') {
                $ref=$row['source'] ?? null;
                $refund=self::amount($row+['refund_cents'=>0],'refund_cents',2000000000);
                self::check(is_string($ref) && isset($remaining[$ref]) && $months[$ref]<=$months[$id] &&
                    $remaining[$ref][0]>=$net && $remaining[$ref][1]>=$tax &&
                    $refund<=$net+$tax && ($refund>0)===(($row['refund'] ?? false)===true) &&
                    $outstanding[$ref]>=$net+$tax-$refund);
                $remaining[$ref][0]-=$net;
                $remaining[$ref][1]-=$tax;
                $outstanding[$ref]-=$net+$tax-$refund;
                if ($refund) {
                    $cutoffs[$ref] ??= $months[$id];
                    $refunds[$id]=$f[$ref]['kind']==='issued'?'payable':'receivable';
                    $outstanding[$id]=$refund;
                    $emit('refundDue:'.$id,'receivable','payable',$refund);
                }
                if ($f[$ref]['kind']==='issued') {
                    $emit($source,'revenue','receivable',$net);
                    if ($tax) $emit($source,'output_tax','receivable',$tax);
                } else {
                    // A purchase return requires a physical inventory correction.
                    self::check(!isset($used[$ref]) || (isset($used[$id]) && $s[$used[$id]]['kind']==='supplier_return'));
                    $emit($source,'payable',isset($used[$ref])?'inventory':'expense',$net);
                    if ($tax) $emit($source,'payable','input_tax',$tax);
                }
                continue;
            }
            $remaining[$id]=[$net,$tax];
            $outstanding[$id]=$net+$tax;
            if ($kind==='issued') {
                $emit($source,'receivable','revenue',$net);
                if ($tax) $emit($source,'receivable','output_tax',$tax);
                if ($advance!==null) {
                    self::check(is_string($advance) && isset($advances[$advance]));
                    [$n,$t]=$advances[$advance];
                    self::check($n<=$net && $t<=$tax);
                    unset($advances[$advance]);
                    $outstanding[$id]-=$n+$t;
                    $emit($source,'customer_advances','receivable',$n);
                    if ($t) $emit($source,'output_tax','receivable',$t);
                }
            } elseif ($kind==='received') {
                $account=isset($used[$id]) ? ($s[$used[$id]]['kind']==='external'?'wip':'inventory') : 'expense';
                $emit($source,$account,'payable',$net);
                if ($tax) $emit($source,'input_tax','payable',$tax);
            } else {
                throw new DomainException('Unsupported invoice.');
            }
        }
        foreach (self::index($bank) as $id=>$row) {
            $ref=$row['invoice'] ?? null;
            $value=self::amount($row,'amount_cents',2000000000);
            self::check(is_string($ref) && isset($outstanding[$ref]) && $value>0 && $value<=$outstanding[$ref]);
            $outstanding[$ref]-=$value;
            $in=isset($refunds[$ref])?$refunds[$ref]==='receivable':$f[$ref]['kind']==='issued';
            self::check($period($row)>=$months[$ref] && (!isset($cutoffs[$ref]) || $period($row)<=$cutoffs[$ref]) &&
                (!array_key_exists('direction',$row) || $row['direction']===($in?'in':'out')));
            $emit('payment:'.$id,$in?'bank':'payable',$in?'receivable':'bank',$value);
        }
        foreach ($cutoffs as $ref=>$month) self::check($outstanding[$ref]===0);
        return UnifiedPostingControl::summarize($entries)+compact('outstanding','entries','reversals','refunds')+
            ['links'=>$matched,'scope'=>'synthetic_reconciliation'];
    }
}
