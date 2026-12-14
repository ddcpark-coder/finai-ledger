<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use App\Domain\Identity\Permission;
use DomainException;
use Illuminate\Support\Facades\DB;

final class GeneralLedger
{
    /** QA ledger. Never accepts account names or amounts from the caller. */
    public function run(int $company,int $actor,bool $post): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled',false)) {
            throw new DomainException('Posting disabled.');
        }
        CompanyWorkflowAccess::requirePermission($company,$actor,Permission::LedgerRead->value);
        if ($post) {
            CompanyWorkflowAccess::requirePermission($company,$actor,Permission::LedgerPost->value);
        }
        return DB::transaction(function () use ($company,$actor,$post) {
            $ledger = app(LedgerArchive::class)->run($company,$actor,'sp01.ledger',[]);
            $existing = DB::table('sp01_gl_lines')->where('company_id',$company)
                ->lockForUpdate()->get()->groupBy('journal_id');
            $journal = DB::table('sp01_journal')->where('company_id',$company)
                ->orderBy('id')->lockForUpdate()->get();
            $accounts = $sources = $insert = [];
            $pending = $posted = 0;
            $time = now()->format('Y-m-d H:i:s');
            foreach ($journal as $entry) {
                $rows = $existing->pull($entry->id);
                if ($rows === null) {
                    if ($existing->isNotEmpty()) {
                        throw new DomainException('Gap in posted journal.');
                    }
                    if ($post && FinanceBook::closed($company,substr($entry->posted_at,0,7))) {
                        throw new DomainException('Closed posting period.');
                    }
                    if (!$post) {
                        $pending++;
                        continue;
                    }
                } elseif ($rows->count() !== 2 || $rows->pluck('actor_id')->unique()->count() !== 1) {
                    throw new DomainException('Incomplete posting.');
                }
                foreach (['debit','credit'] as $side) {
                    $stored = $rows?->firstWhere('side',$side);
                    $account = $entry->$side;
                    $amount = (int)$entry->amount_cents;
                    $line = ['company_id'=>$company,'actor_id'=>(int)($stored->actor_id ?? $actor),
                        'journal_id'=>(int)$entry->id,'source'=>$entry->source,'account'=>$account,
                        'side'=>$side,'amount_cents'=>$amount,'created_at'=>$stored->created_at ?? $time];
                    $line['digest'] = hash('sha256',json_encode($line,JSON_THROW_ON_ERROR));
                    if ($rows === null) {
                        $insert[] = $line;
                    } else {
                        foreach ($line as $key=>$value) {
                            if (!$stored || (string)$stored->$key !== (string)$value) {
                                throw new DomainException('Posted line differs from journal.');
                            }
                        }
                    }
                    $accounts[$account] ??= ['account'=>$account,'debit_cents'=>0,'credit_cents'=>0];
                    $accounts[$account][$side.'_cents'] += $amount;
                }
                $sources[] = ['journal_id'=>(int)$entry->id,'source'=>$entry->source,
                    'debit'=>$entry->debit,'credit'=>$entry->credit,'amount_cents'=>(int)$entry->amount_cents];
                $posted++;
            }
            ksort($accounts);
            $accounts = array_values($accounts);
            $debit = array_sum(array_column($accounts,'debit_cents'));
            $credit = array_sum(array_column($accounts,'credit_cents'));
            if ($existing->isNotEmpty() || $debit !== $credit ||
                (!$pending && $accounts !== $ledger['accounts'])) {
                throw new DomainException('Ledger mismatch.');
            }
            foreach (array_chunk($insert,90) as $chunk) {
                DB::table('sp01_gl_lines')->insert($chunk);
            }
            return compact('accounts','sources','posted','pending') +
                ['debit_cents'=>$debit,'credit_cents'=>$credit,'new_pairs'=>intdiv(count($insert),2)];
        });
    }
}
