<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Synthetic EUR journal. Rates are explicit inputs, never statutory defaults. */
final class FinanceBook
{
    // Internal QA codes only. No statutory account mapping is implied.
    private const CHART = [
        'bank'=>['QA01','Denarna sredstva'],'receivable'=>['QA02','Terjatve'],
        'input_tax'=>['QA03','Vstopni davek'],'payable'=>['QA04','Obveznosti'],
        'output_tax'=>['QA05','Izstopni davek'],'customer_advances'=>['QA06','Prejeti avansi'],
        'expense'=>['QA07','Stroški'],'revenue'=>['QA08','Prihodki'],
    ];

    public static function closed(int $company,string $period): bool
    {
        return DB::table('sp01_closed_periods')->where('company_id',$company)->where('period',$period)->exists();
    }

    public static function requireWritableMonth(int $company,string $period): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('accounting_periods')) return;
        $end=(new \DateTimeImmutable($period.'-01'))->format('Y-m-t');
        $blocked=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
            ->where('y.company_id',$company)->where('p.starts_on','<=',$end)->where('p.ends_on','>=',$period.'-01')
            ->where(fn($q)=>$q->where('p.status','!=','open')->orWhere('y.status','!=','open'))
            ->lockForUpdate()->first();
        if ($blocked) throw new DomainException('Closed accounting calendar.');
    }

    private function code(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$value)) {
            throw new DomainException('Invalid finance reference.');
        }
        return $value;
    }

    // Allocate the original document's rounded tax across physical partial returns.
    // Existing independently rounded credits remain immutable; never exceed their remainder.
    public static function allocatedCreditTax(array $base,array $remaining,int $net): int
    {
        [$leftNet,$leftTax]=$remaining;
        if ($net<1 || $net>$leftNet || $leftNet>$base['net_cents'] ||
            $leftTax<0 || $leftTax>$base['tax_cents'] || $base['net_cents']<1) {
            throw new DomainException('Invalid credit allocation.');
        }
        if ($net===$leftNet) return $leftTax;
        $creditedNet=$base['net_cents']-$leftNet+$net;
        $target=intdiv($creditedNet*$base['tax_cents']+intdiv($base['net_cents'],2),$base['net_cents']);
        return max(0,min($leftTax,$target-($base['tax_cents']-$leftTax)));
    }

    private function normalize(array $input): array
    {
        $period = $input['period'] ?? null;
        $document = $this->code($input['document'] ?? null);
        $kind = $input['kind'] ?? null;
        $source = isset($input['source']) ? $this->code($input['source']) : null;
        $advance = isset($input['advance']) ? $this->code($input['advance']) : null;
        $net_cents = $input['net_cents'] ?? null;
        $tax_cents = $input['tax_cents'] ?? null;
        $rate = $input['vat_bps'] ?? null;
        $allocated=array_key_exists('allocated_tax',$input);
        if ($allocated && ($kind!=='credit' || $input['allocated_tax']!==true ||
            $rate===null || !is_int($tax_cents))) {
            throw new DomainException('Invalid allocated credit tax.');
        }
        if ($rate !== null) {
            if (!is_int($rate) || $rate < 0 || $rate > 10000 ||
                !is_int($net_cents) || $net_cents < 1 || $net_cents > 1000000000) {
                throw new DomainException('Invalid VAT basis.');
            }
            // Positive magnitudes, rounded once per document before reversing credits.
            $computed = intdiv($net_cents * $rate + 5000,10000);
            if (!$allocated) {
                if (array_key_exists('tax_cents',$input) && $computed !== $tax_cents) {
                    throw new DomainException('VAT amount differs from rate.');
                }
                $tax_cents = $computed;
            }
        }
        if (!in_array($kind,['issued','received','advance','credit'],true) ||
            !is_int($net_cents) || $net_cents < 1 || $net_cents > 1000000000 ||
            !is_int($tax_cents) || $tax_cents < 0 || $tax_cents > 1000000000 ||
            (($kind === 'credit') !== ($source !== null)) || ($advance !== null && $kind !== 'issued')) {
            throw new DomainException('Invalid invoice.');
        }
        if (array_key_exists('refund',$input) && ($kind!=='credit' || $input['refund']!==true)) {
            throw new DomainException('Refund authorization is valid only on credits.');
        }
        // Keep pre-rate snapshots byte-compatible during reconstruction.
        return compact('document','period','kind','net_cents','tax_cents','source','advance')
            + ($rate === null ? [] : ['vat_bps'=>$rate])
            + (isset($input['refund']) ? ['refund'=>true] : [])
            + ($allocated ? ['allocated_tax'=>true] : []);
    }

    private function build(array $data,array $prior,array &$remaining,array &$used, ?int $refund=null): array
    {
        $net = $data['net_cents'];
        $tax = $data['tax_cents'];
        $gross = $net + $tax;
        $kind = $data['kind'];
        $source = $data['source'];
        $advance = $data['advance'];
        $credit = $kind === 'credit';
        $due = $kind === 'advance' ? 0 : $gross;
        if ($credit) {
            if (!isset($remaining[$source]) || $prior[$source]['period'] > $data['period'] ||
                $net > $remaining[$source][0] || $tax > $remaining[$source][1]) {
                throw new DomainException('Credit exceeds original invoice.');
            }
            if (isset($data['allocated_tax'])) {
                $base=$prior[$source];
                if ($base['kind']!=='received' || ($base['vat_bps'] ?? null)!==$data['vat_bps'] ||
                    $tax!==self::allocatedCreditTax($base,$remaining[$source],$net)) {
                    throw new DomainException('Allocated tax does not reconcile to original invoice.');
                }
            }
            if (isset($data['refund'])) {
                $base=$prior[$source];
                $manual=!isset($base['vat_bps']);
                $expectedTax=$net===$remaining[$source][0] ? $remaining[$source][1] :
                    intdiv($net*$base['tax_cents']+intdiv($base['net_cents'],2),$base['net_cents']);
                if (!is_int($refund) || $refund<1 || $refund>$gross ||
                    ($manual ? (isset($data['vat_bps']) || $tax!==$expectedTax) :
                        (($data['vat_bps'] ?? null)!==$base['vat_bps'] ||
                         ($net===$remaining[$source][0] && $tax!==$remaining[$source][1])))) {
                    throw new DomainException('Refund requires a matching rate and amount.');
                }
            }
            $remaining[$source][0] -= $net;
            $remaining[$source][1] -= $tax;
            $kind = $prior[$source]['kind'];
            $due = -$gross;
        } elseif ($kind !== 'advance') {
            $remaining[$data['document']] = [$net,$tax];
        }
        $entries = [];
        $post = function (string $debit,string $credit,int $amount_cents) use (&$entries) {
            if ($amount_cents > 0) {
                $entries[] = compact('debit','credit','amount_cents');
            }
        };
        if ($kind === 'received') {
            $post('expense','payable',$net);
            $post('input_tax','payable',$tax);
        } elseif ($kind === 'advance') {
            $post('bank','customer_advances',$net);
            $post('bank','output_tax',$tax);
        } else {
            $post('receivable','revenue',$net);
            $post('receivable','output_tax',$tax);
        }
        if ($credit) {
            foreach ($entries as &$line) {
                [$line['debit'],$line['credit']] = [$line['credit'],$line['debit']];
            }
            unset($line);
            // Shift only the settled excess to the opposite subledger. Cash moves on a statement.
            if (isset($data['refund'])) {
                $post('receivable','payable',$refund);
                $data['refund_cents']=$refund;
            }
        }
        if ($advance !== null) {
            $a = $prior[$advance] ?? null;
            if (!$a || $a['kind'] !== 'advance' || isset($used[$advance]) ||
                $a['period'] > $data['period'] || $a['net_cents'] > $net || $a['tax_cents'] > $tax) {
                throw new DomainException('Invalid advance allocation.');
            }
            $post('customer_advances','receivable',$a['net_cents']);
            $post('output_tax','receivable',$a['tax_cents']);
            $due -= $a['gross_cents'];
            $used[$advance] = true;
        }
        return $data + ['gross_cents'=>$gross,'due_cents'=>$due,'entries'=>$entries];
    }

    private function taxRegister(array $items,array $accounts): array
    {
        $register = [];
        foreach ($items as $item) {
            $input = $output = 0;
            foreach ($item['entries'] as $entry) {
                $amount = $entry['amount_cents'];
                if ($entry['debit'] === 'input_tax') {
                    $input += $amount;
                }
                if ($entry['credit'] === 'input_tax') {
                    $input -= $amount;
                }
                if ($entry['credit'] === 'output_tax') {
                    $output += $amount;
                }
                if ($entry['debit'] === 'output_tax') {
                    $output -= $amount;
                }
            }
            $sign = $item['kind'] === 'credit' ? -1 : 1;
            $register[] = [
                'document'=>$item['document'],'kind'=>$item['kind'],'source'=>$item['source'],
                'advance'=>$item['advance'],'vat_bps'=>$item['vat_bps'] ?? null,
                'net_cents'=>$sign*$item['net_cents'],'tax_cents'=>$sign*$item['tax_cents'],
                'output_tax_cents'=>$output,'input_tax_cents'=>$input,
            ];
        }
        $inputTotal = array_sum(array_column($register,'input_tax_cents'));
        $outputTotal = array_sum(array_column($register,'output_tax_cents'));
        $chart = [];
        foreach (self::CHART as $account=>[$code,$label]) {
            $debit = $accounts[$account]['debit_cents'] ?? 0;
            $credit = $accounts[$account]['credit_cents'] ?? 0;
            $chart[$account] = compact('account','code','label') + [
                'debit_cents'=>$debit,'credit_cents'=>$credit,'balance_cents'=>$debit-$credit,
            ];
        }
        if ($inputTotal !== $chart['input_tax']['balance_cents'] ||
            $outputTotal !== -$chart['output_tax']['balance_cents']) {
            throw new DomainException('Tax register mismatch.');
        }
        return ['chart'=>array_values($chart),'tax_register'=>$register,
            'output_tax_cents'=>$outputTotal,'input_tax_cents'=>$inputTotal,
            'tax_due_cents'=>$outputTotal-$inputTotal];
    }

    public function run(int $company,int $actor,array $input,string $action): array
    {
        $period = $input['period'] ?? null;
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled',false) ||
            !in_array($action,['sp01.invoice','sp01.finance','sp01.closePeriod'],true) ||
            !is_string($period) || !preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D',$period)) {
            throw new DomainException('Finance disabled or invalid period.');
        }
        $permissions = ['orders.read','ledger.read'];
        if ($action === 'sp01.invoice') {
            array_push($permissions,'orders.write','ledger.post');
        } elseif ($action === 'sp01.closePeriod') {
            $permissions[] = 'ledger.close_period';
        }
        foreach ($permissions as $permission) {
            CompanyWorkflowAccess::requirePermission($company,$actor,$permission);
        }
        return DB::transaction(function () use ($company,$actor,$input,$action,$period) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            $read = fn ($table) => DB::table($table)->where('company_id',$company)->orderBy('id')->lockForUpdate();
            $rows = $read('sp01_invoices')->limit(10001)->get();
            if ($rows->count() > 10000) {
                throw new DomainException('QA invoice bound exceeded.');
            }
            $lines = $read('sp01_finance_entries')->get()->groupBy('document');
            $prior = $remaining = $used = $digests = $items = $accounts = $names = [];
            foreach ($rows as $row) {
                $document = $row->document;
                $data = json_decode($row->snapshot,true);
                if (!is_array($data) || !hash_equals($row->digest,hash('sha256',$row->snapshot)) ||
                    ($data['company'] ?? null) !== $company || ($data['actor'] ?? null) !== (int)$row->actor_id ||
                    ($data['document'] ?? null) !== $document || ($data['period'] ?? null) !== $row->period) {
                    throw new DomainException('Invoice integrity failure.');
                }
                $expected = $this->build($this->normalize($data),$prior,$remaining,$used,$data['refund_cents'] ?? null);
                $stored = $lines->pull($document);
                if ($data !== $expected + ['company'=>$company,'actor'=>(int)$row->actor_id] ||
                    !$stored || $stored->count() !== count($expected['entries'])) {
                    throw new DomainException('Invoice posting mismatch.');
                }
                $prior[$document] = $data;
                $names[strtolower($document)] = true;
                $digests[$row->period][] = $row->digest;
                foreach ($expected['entries'] as $index=>$entry) {
                    $line = $stored[$index];
                    $amount = $entry['amount_cents'];
                    if ($line->period !== $row->period || $line->debit !== $entry['debit'] ||
                        $line->credit !== $entry['credit'] || (int)$line->amount_cents !== $amount) {
                        throw new DomainException('Damaged finance journal.');
                    }
                    if ($row->period === $period) {
                        foreach (['debit','credit'] as $side) {
                            $account = $entry[$side];
                            $accounts[$account] ??= ['account'=>$account,'debit_cents'=>0,'credit_cents'=>0];
                            $accounts[$account][$side.'_cents'] += $amount;
                        }
                    }
                }
                if ($row->period === $period) {
                    $items[] = $data;
                }
            }
            if ($lines->isNotEmpty()) {
                throw new DomainException('Unlinked posting.');
            }
            $digest = fn ($month) => hash('sha256',json_encode($digests[$month] ?? [],JSON_THROW_ON_ERROR));
            $closed = false;
            foreach ($read('sp01_closed_periods')->get() as $lock) {
                if (!hash_equals($lock->digest,$digest($lock->period))) {
                    throw new DomainException('Closed period changed.');
                }
                $closed = $closed || $lock->period === $period;
            }
            if ($action === 'sp01.invoice') {
                $request = $this->normalize($input);
                $document = $request['document'];
                if (str_starts_with(strtoupper($document),'SP02CRM_')) {
                    $proof=app(CrmInvoiceBridge::class)->evidence($company,$actor,(int)substr($document,8),$period);
                    if ($proof['proof']['issued_by']===$actor || $request!==$this->normalize($proof['input'])) {
                        throw new DomainException('Only the approved CRM source can supply amounts.');
                    }
                }
                if (isset($prior[$document]) && $this->normalize($prior[$document]) === $request) {
                    return $prior[$document];
                }
                if ($closed || isset($names[strtolower($document)]) || count($prior) >= 10000) {
                    throw new DomainException('Closed month or document conflict.');
                }
                self::requireWritableMonth($company,$period);
                $refund=null;
                if ($request['kind']==='credit') {
                    $source=$request['source'];
                    if (!isset($remaining[$source]) || $prior[$source]['period']>$period) {
                        throw new DomainException('Invalid credit source.');
                    }
                    foreach ($prior as $previous) {
                        if ($previous['source']===$source && $previous['period']>$period) {
                            throw new DomainException('A later correction exists.');
                        }
                    }
                    if (DB::table('sp01_bank_entries')->where('company_id',$company)
                        ->where('reference',$source)->where('period','>',$period)->exists()) {
                        throw new DomainException('A later settlement exists.');
                    }
                    $bank=app(BankBook::class)->run($company,$actor,compact('period'),'sp01.openItems');
                    $open=array_column($bank['items'],'open_cents','document')[$source] ?? null;
                    if (!is_int($open)) throw new DomainException('Missing open item.');
                    $excess=$request['net_cents']+$request['tax_cents']-$open;
                    if (($excess>0)!==isset($request['refund'])) {
                        throw new DomainException('Confirm only a credit exceeding the outstanding amount.');
                    }
                    if ($excess>0) $refund=$excess;
                }
                $invoice = $this->build($request,$prior,$remaining,$used,$refund) + compact('company','actor');
                $snapshot = json_encode($invoice,JSON_THROW_ON_ERROR);
                $identity = ['company_id'=>$company,'period'=>$period,'document'=>$document];
                DB::table('sp01_invoices')->insert($identity + ['actor_id'=>$actor,'snapshot'=>$snapshot,
                    'digest'=>hash('sha256',$snapshot),'created_at'=>now()]);
                foreach ($invoice['entries'] as $entry) {
                    DB::table('sp01_finance_entries')->insert($identity + $entry);
                }
                return $invoice;
            }
            $debit = array_sum(array_column($accounts,'debit_cents'));
            $credit = array_sum(array_column($accounts,'credit_cents'));
            if ($debit !== $credit) {
                throw new DomainException('Unbalanced finance journal.');
            }
            if (!$closed && $action === 'sp01.closePeriod') {
                DB::table('sp01_closed_periods')->insert(['company_id'=>$company,'actor_id'=>$actor,
                    'period'=>$period,'digest'=>$digest($period),'created_at'=>now()]);
                $closed = true;
            }
            $revenue = ($accounts['revenue']['credit_cents'] ?? 0) - ($accounts['revenue']['debit_cents'] ?? 0);
            $expense = ($accounts['expense']['debit_cents'] ?? 0) - ($accounts['expense']['credit_cents'] ?? 0);
            foreach ($accounts as $account=>$line) {
                [$code,$label] = self::CHART[$account];
                $accounts[$account] += compact('code','label');
            }
            return compact('period','closed','items') + $this->taxRegister($items,$accounts)
                + ['accounts'=>array_values($accounts),
                'debit_cents'=>$debit,'credit_cents'=>$credit,'revenue_cents'=>$revenue,
                'expense_cents'=>$expense,'result_cents'=>$revenue-$expense];
        });
    }
}
