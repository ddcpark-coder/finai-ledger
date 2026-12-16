<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Synthetic EUR statements. All lines must match; a rejected batch posts nothing. */
final class BankBook
{
    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new DomainException('Invalid bank match, amount, evidence or period.');
        }
    }

    private function code(mixed $value): string
    {
        $this->check(is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$value));
        return $value;
    }

    private function normalize(mixed $input): array
    {
        $this->check(is_array($input) && array_is_list($input) && $input && count($input)<=100);
        $lines = [];
        foreach ($input as $line) {
            $this->check(is_array($line) && count($line) === 3);
            $reference = $this->code($line['reference'] ?? null);
            $direction = $line['direction'] ?? null;
            $amount_cents = $line['amount_cents'] ?? null;
            $this->check(in_array($direction,['in','out'],true) && is_int($amount_cents)
                && $amount_cents > 0 && $amount_cents <= 2000000000);
            $lines[] = compact('reference','direction','amount_cents');
        }
        return $lines;
    }

    public function run(int $company,int $actor,array $input,string $action): array
    {
        $this->check(in_array($action,['sp01.statement','sp01.openItems'],true)
            && app()->environment('local','testing') && config('finai.synthetic_commerce_staging_enabled',false));
        $period = $input['period'] ?? null;
        $write = $action === 'sp01.statement';
        if ($write) {
            CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
            CompanyWorkflowAccess::requirePermission($company,$actor,'ledger.post');
        }
        return DB::transaction(function () use ($company,$actor,$period,$write,$input) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            // Includes read permissions, invoice and closed-period integrity checks.
            $finance = app(FinanceBook::class)->run($company,$actor,compact('period'),'sp01.finance');
            $read = fn ($table) => DB::table($table)->where('company_id',$company)->orderBy('id')->lockForUpdate();
            $refundCutoff = $items = $remaining = $months = $directions = $entries = [];
            // All periods constrain backdated payments; displayed amounts stop at the cutoff.
            foreach ($read('sp01_invoices')->get() as $row) {
                $invoice = json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                $document = $row->document;
                $kind = $invoice['kind'];
                $due_cents = $invoice['due_cents'];
                if ($kind === 'advance') {
                    continue;
                }
                if ($kind === 'credit') {
                    $ref = $invoice['source'];
                    $refund=$invoice['refund_cents'] ?? 0;
                    $due_cents += $refund;
                    $remaining[$ref] += $due_cents;
                    $this->check($remaining[$ref] >= 0);
                    if ($row->period <= $period) {
                        $items[$ref]['due_cents'] += $due_cents;
                    }
                    if ($refund>0) {
                        $refundCutoff[$ref] ??= $row->period;
                        $months[$document]=$row->period;
                        $remaining[$document]=$refund;
                        $directions[$document]=$directions[$ref]==='in'?'out':'in';
                        if ($row->period<=$period) {
                            $items[$document]=['document'=>$document,'kind'=>$directions[$document]==='in'?'issued':'received',
                                'refund_of'=>$ref,'due_cents'=>$refund,'paid_cents'=>0];
                        }
                    }
                    continue;
                }
                $months[$document] = $row->period;
                $remaining[$document] = $due_cents;
                if ($row->period <= $period) {
                    $items[$document] = compact('document','kind','due_cents') + ['paid_cents'=>0];
                }
                $directions[$document] = $kind === 'issued' ? 'in' : 'out';
            }

            $apply = function ($statement,$month,$lines) use ($period,$months,$directions,$refundCutoff,
                &$remaining,&$items,&$entries) {
                $batch = [];
                foreach ($lines as $line) {
                    $reference = $line['reference'];
                    $amount_cents = $line['amount_cents'];
                    $this->check(isset($months[$reference]) && $months[$reference] <= $month
                        && (!isset($refundCutoff[$reference]) || $month<=$refundCutoff[$reference])
                        && $line['direction'] === $directions[$reference] && $remaining[$reference] >= $amount_cents);
                    $remaining[$reference] -= $amount_cents;
                    [$debit,$credit] = $line['direction'] === 'in' ? ['bank','receivable'] : ['payable','bank'];
                    $entry = compact('statement','reference','debit','credit','amount_cents');
                    $batch[] = $entry;
                    if ($month <= $period) {
                        $items[$reference]['paid_cents'] += $amount_cents;
                        $entries[] = $entry;
                    }
                }
                return $batch;
            };

            $request = $write ? $this->code($input['statement'] ?? null) : null;
            $lines = $write ? $this->normalize($input['lines'] ?? null) : [];
            $stored = $read('sp01_bank_entries')->get()->groupBy('statement');
            $replay = false;
            foreach ($read('sp01_statements')->get() as $row) {
                $this->check(hash_equals($row->digest,hash('sha256',$row->snapshot)));
                $data = json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                $id = $row->statement;
                $this->check($data['company'] === $company && $data['actor'] === (int)$row->actor_id
                    && $data['statement'] === $id && $data['period'] === $row->period);
                $batch = $apply($id,$row->period,$this->normalize($data['lines']));
                $actual = $stored->pull($id);
                $this->check($batch === $data['entries'] && $actual && $actual->count() === count($batch));
                foreach ($batch as $index=>$expected) {
                    $line = $actual[$index];
                    $this->check($line->period === $row->period && $line->reference === $expected['reference']
                        && $line->debit === $expected['debit'] && $line->credit === $expected['credit']
                        && (int)$line->amount_cents === $expected['amount_cents']);
                }
                if ($write && strcasecmp($request,$id) === 0) {
                    $this->check($request === $id && $period === $row->period && $lines === $data['lines']);
                    $replay = true;
                }
            }
            $this->check($stored->isEmpty());
            // An excess is valid only when prior evidence fully settles the adjusted original.
            foreach ($refundCutoff as $ref=>$cutoff) $this->check($remaining[$ref]===0);
            if ($write && !$replay) {
                FinanceBook::requireWritableMonth($company,$period);
                $this->check(!$finance['closed']);
                $statement = $request;
                $batch = $apply($statement,$period,$lines);
                $snapshot = json_encode(compact('company','actor','statement','period','lines') +
                    ['entries'=>$batch],JSON_THROW_ON_ERROR);
                DB::table('sp01_statements')->insert(compact('statement','period','snapshot') +
                    ['company_id'=>$company,'actor_id'=>$actor,'digest'=>hash('sha256',$snapshot),'created_at'=>now()]);
                DB::table('sp01_bank_entries')->insert(array_map(fn ($entry) =>
                    $entry + ['period'=>$period,'company_id'=>$company],$batch));
            }

            $receivable_cents = $payable_cents = 0;
            foreach ($items as $key=>$item) {
                $open = $item['due_cents'] - $item['paid_cents'];
                $items[$key]['open_cents'] = $open;
                $this->check($open>=0);
                if ($item['kind'] === 'issued') {
                    $receivable_cents += $open;
                } else {
                    $payable_cents += $open;
                }
            }
            return compact('period','receivable_cents','payable_cents','entries') + ['items'=>array_values($items)];
        });
    }
}
