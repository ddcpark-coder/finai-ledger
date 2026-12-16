<?php
declare(strict_types=1);
namespace App\Domain\Accounting;
use DomainException;

/** Read-only, cumulative synthetic statements. No statutory report or closing entries. */
final class CommerceFinancialReport
{
    public static function build(array $stock,array $invoices,array $links,array $bank=[]): array
    {
        $r=CommercePostingBridge::reconcile($stock,$invoices,$links,$bank);
        return self::fromReconciliation($r,$invoices);
    }

    public static function fromReconciliation(array $r,array $invoices): array
    {
        $b=$r['balances'];
        $get=static fn(string $key): int => $b[$key] ?? 0;
        $assets=['bank'=>max(0,$get('bank')),'receivable'=>$get('receivable'),
            'inventory'=>$get('inventory'),'wip'=>$get('wip'),'input_tax'=>$get('input_tax')];
        $liabilities=['overdraft'=>max(0,-$get('bank')),'payable'=>-$get('payable'),
            'output_tax'=>-$get('output_tax'),'advances'=>-$get('customer_advances'),
            'labor_accrual'=>-$get('labor_accrual'),'overhead_accrual'=>-$get('overhead_accrual')];
        $income=-$get('revenue');
        $cost=$get('cost_of_sales');
        $expense=$get('expense');
        $result=$income-$cost-$expense;
        if (min($assets)<0 || min($liabilities)<0 || $income<0 || $cost<0 || $expense<0 ||
            array_sum($assets)!==array_sum($liabilities)+$result) {
            throw new DomainException('Invalid consolidated balances.');
        }
        $open=['receivable'=>0,'payable'=>0];
        foreach ($invoices as $invoice) {
            if (!in_array($invoice['kind'],['issued','received'],true)) continue;
            $key=$invoice['kind']==='issued'?'receivable':'payable';
            $open[$key]+=$r['outstanding'][$invoice['id']];
        }
        foreach ($r['refunds'] ?? [] as $id=>$account) $open[$account]+=$r['outstanding'][$id];
        if ($open['receivable']!==$assets['receivable'] || $open['payable']!==$liabilities['payable']) {
            throw new DomainException('Open items mismatch.');
        }
        $trial=[];
        foreach ($b as $account=>$balance) {
            $trial[]=['account'=>$account,'debit_balance_cents'=>max(0,$balance),
                'credit_balance_cents'=>max(0,-$balance)];
        }
        return ['scope'=>'synthetic_cumulative','trial_balance'=>$trial,
            'assets_cents'=>array_sum($assets),'liabilities_cents'=>array_sum($liabilities),
            'assets'=>$assets,'liabilities'=>$liabilities,'revenue_cents'=>$income,
            'cost_of_sales_cents'=>$cost,'expense_cents'=>$expense,'result_cents'=>$result,
            'input_tax_cents'=>$assets['input_tax'],'output_tax_cents'=>$liabilities['output_tax'],
            'tax_due_cents'=>$liabilities['output_tax']-$assets['input_tax'],
            'open_items'=>$open,'outstanding'=>$r['outstanding']];
    }
}
