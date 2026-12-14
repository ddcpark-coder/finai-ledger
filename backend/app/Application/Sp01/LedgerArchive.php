<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class LedgerArchive
{
    /** FinAI QA subledger only. Never posts to a live accounting period. */
    public function run(int $company, int $actor, string $action, array $input): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled', false) ||
            !in_array($action,['sp01.ledger','sp01.archive','sp01.restoreCheck'],true)) {
            throw new DomainException('Archive disabled.');
        }
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        if ($action === 'sp01.archive') {
            CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
        }
        return DB::transaction(function () use ($company,$actor,$action,$input) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            if ($action === 'sp01.ledger') {
                return $this->balance($company,$actor);
            }
            $document = $input['document'];
            $row = DB::table('sp01_archives')->where('company_id',$company)
                ->where('document',$document)->lockForUpdate()->first();
            if ($row) {
                if ($row->document !== $document || !hash_equals($row->digest,hash('sha256',$row->snapshot))) {
                    throw new DomainException('Archive integrity failure.');
                }
                $data = json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
                if ($data['company'] !== $company || $data['document'] !== $document ||
                    $data['actor'] !== (int)$row->actor_id) {
                    throw new DomainException('Archive context mismatch.');
                }
                if ($action === 'sp01.restoreCheck') {
                    return $this->restoreCheck($data);
                }
                return ['document'=>$document,'digest'=>$row->digest];
            }
            if ($action !== 'sp01.archive') {
                throw new DomainException('Missing archive.');
            }
            $work = app(WorkDocument::class)->run($company,$actor,compact('document'),'sp01.workDocument');
            $plan = app(MaterialPlan::class)->run($company,$actor,compact('document'),'sp01.reviewPlan')['plan'];
            $order = null;
            if ($work['kind'] === 'issue') {
                $order = app(ProductionOrder::class)->run($company,$actor,compact('document'),'sp01.order');
                if ($order['status'] !== 'finished') {
                    throw new DomainException('Unfinished order.');
                }
            } else {
                $order = app(Procurement::class)->run($company,$actor,compact('document'),'sp01.procurement');
                if ($order['status'] !== 'received') {
                    throw new DomainException('Incomplete receipt.');
                }
            }
            $ledger = $this->balance($company,$actor);
            $snapshot = json_encode(compact('company','actor','document','plan','work','order','ledger'),JSON_THROW_ON_ERROR);
            if (strlen($snapshot)>8000000) {
                throw new DomainException('Archive exceeds QA bound.');
            }
            $digest = hash('sha256',$snapshot);
            DB::table('sp01_archives')->insert(['company_id'=>$company,'actor_id'=>$actor,
                'document'=>$document,'snapshot'=>$snapshot,'digest'=>$digest,'created_at'=>now()]);
            return compact('document','digest');
        });
    }

    private function balance(int $company,int $actor): array
    {
        app(StockLedger::class)->reconcile($company,$actor);
        $entries = DB::table('sp01_journal')->where('company_id',$company)->orderBy('id')
            ->limit(10001)->get(['source','debit','credit','amount_cents']);
        if ($entries->count()>10000) {
            throw new DomainException('Ledger exceeds QA bound.');
        }
        $accounts = $sources = [];
        $sum = 0;
        foreach ($entries as $entry) {
            $amount = (int)$entry->amount_cents;
            if ($amount<1 || $amount>9007199254740991-$sum || $entry->debit === $entry->credit) {
                throw new DomainException('Invalid posting.');
            }
            $sum += $amount;
            foreach (['debit','credit'] as $side) {
                $account = $entry->$side;
                $accounts[$account] ??= ['account'=>$account,'debit_cents'=>0,'credit_cents'=>0];
                $accounts[$account][$side.'_cents'] += $amount;
            }
            $sources[$entry->source]['source'] = $entry->source;
            $sources[$entry->source]['entries'][] = ['debit'=>$entry->debit,
                'credit'=>$entry->credit,'amount_cents'=>$amount];
        }
        ksort($accounts);
        return ['accounts'=>array_values($accounts),'sources'=>array_values($sources),
            'debit_cents'=>array_sum(array_column($accounts,'debit_cents')),
            'credit_cents'=>array_sum(array_column($accounts,'credit_cents'))];
    }

    /** Rehydrate documents and postings into a disposable database without live writes. */
    private function restoreCheck(array $data): array
    {
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE documents (kind TEXT PRIMARY KEY, payload TEXT NOT NULL)');
        $db->exec('CREATE TABLE postings (source TEXT, debit TEXT, credit TEXT, amount INTEGER, PRIMARY KEY(source,debit))');
        $put = $db->prepare('INSERT INTO documents VALUES (?,?)');
        foreach (['plan','work','order'] as $kind) {
            $put->execute([$kind,json_encode($data[$kind],JSON_THROW_ON_ERROR)]);
        }
        $restored = [];
        foreach ($db->query('SELECT * FROM documents') as $row) {
            $restored[$row['kind']] = json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        }
        $ledger = $data['ledger'];
        $put = $db->prepare('INSERT INTO postings VALUES (?,?,?,?)');
        foreach ($ledger['sources'] as $source) {
            foreach ($source['entries'] as $entry) {
                $put->execute([$source['source'],$entry['debit'],$entry['credit'],$entry['amount_cents']]);
            }
        }
        $totals = [];
        foreach (['debit','credit'] as $side) {
            $totals[$side] = $db->query("SELECT $side,SUM(amount) FROM postings GROUP BY $side")->fetchAll(\PDO::FETCH_KEY_PAIR);
        }
        foreach ($ledger['accounts'] as $account) {
            foreach (['debit','credit'] as $side) {
                if (($totals[$side][$account['account']] ?? 0) !== $account[$side.'_cents']) {
                    throw new DomainException('Restored account mismatch.');
                }
            }
        }
        if ($restored !== array_intersect_key($data,$restored) ||
            $restored['plan']['digest'] !== $restored['work']['plan_digest'] ||
            $restored['order']['document'] !== $data['document'] ||
            array_sum($totals['debit']) !== $ledger['debit_cents'] ||
            array_sum($totals['credit']) !== $ledger['credit_cents']) {
            throw new DomainException('Restore mismatch.');
        }
        return ['verified'=>true,'document'=>$data['document'],'documents'=>count($restored),
            'postings'=>(int)$db->query('SELECT COUNT(*) FROM postings')->fetchColumn(),
            'debit_cents'=>$ledger['debit_cents'],'credit_cents'=>$ledger['credit_cents']];
    }
}
