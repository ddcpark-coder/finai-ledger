<?php

namespace App\Application\Sp01;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Invoice and bank scope only. Never count stock sales as extra invoice revenue. */
final class FinancialStatements
{
    public function report(int $company,int $actor,string $period): array
    {
        return DB::transaction(function () use ($company,$actor,$period) {
            $input = compact('period');
            $income = app(FinanceBook::class)->run($company,$actor,$input,'sp01.finance');
            $open = app(BankBook::class)->run($company,$actor,$input,'sp01.openItems');
            $balances = array_fill_keys(['bank','receivable','input_tax','payable',
                'customer_advances','output_tax','revenue','expense'],0);
            $apply = static function (array $row) use (&$balances): void {
                $amount = (int)$row['amount_cents'];
                if ($amount <= 0 || !isset($balances[$row['debit']],$balances[$row['credit']])) {
                    throw new DomainException('Invalid reporting line.');
                }
                $balances[$row['debit']] += $amount;
                $balances[$row['credit']] -= $amount;
            };
            foreach (DB::table('sp01_finance_entries')->where('company_id',$company)
                ->where('period','<=',$period)->orderBy('id')->get() as $line) {
                $apply((array)$line);
            }
            foreach ($open['entries'] as $entry) {
                $apply($entry);
            }
            $assets = max(0,$balances['bank']) + $balances['receivable'] + $balances['input_tax'];
            $liabilities = max(0,-$balances['bank']) - $balances['payable']
                - $balances['customer_advances'] - $balances['output_tax'];
            $equity = -$balances['revenue'] - $balances['expense'];
            if ($assets !== $liabilities + $equity ||
                $balances['receivable'] !== $open['receivable_cents'] ||
                -$balances['payable'] !== $open['payable_cents']) {
                throw new DomainException('Unreconciled financial statement.');
            }
            $refunds=['in'=>0,'out'=>0];
            foreach ($open['items'] as $item) {
                if (isset($item['refund_of'])) {
                    $refunds[$item['kind']==='issued'?'in':'out']+=$item['open_cents'];
                }
            }
            $accounts = [];
            foreach ($balances as $account=>$balance) {
                $accounts[] = ['account'=>$account,'balance_cents'=>$balance];
            }
            return compact('period','accounts') + [
                'refund_receivable_cents'=>$refunds['in'],'refund_payable_cents'=>$refunds['out'],
                'assets_cents'=>$assets,'liabilities_cents'=>$liabilities,'equity_cents'=>$equity,
                'prior_result_cents'=>$equity-$income['result_cents'],
                'revenue_cents'=>$income['revenue_cents'],'expense_cents'=>$income['expense_cents'],
                'result_cents'=>$income['result_cents'],'scope'=>'synthetic_invoice_bank'];
        });
    }
}
