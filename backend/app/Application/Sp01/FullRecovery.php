<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

/** Read-only source. The target PDO is private and is discarded after verification. */
final class FullRecovery
{
    private const TABLES = [
        'lots','movements','journal','events','attempts','plans','work_documents',
        'invoices','finance_entries','closed_periods','statements','bank_entries',
        'procurement','production_orders','serials','archives','document_notes','gl_lines',
    ];

    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new DomainException('Synthetic recovery verification failed.');
        }
    }

    public static function newKey(): string
    {
        return sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
    }

    private function authorize(int $company, int $actor): void
    {
        $this->check(app()->environment('local','testing') &&
            config('finai.synthetic_commerce_staging_enabled',false));
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
        CompanyWorkflowAccess::requirePermission($company,$actor,'ledger.read');
    }

    public function run(int $company, int $actor): array
    {
        $key = self::newKey();
        try {
            return $this->restore($company,$actor,$key,$this->export($company,$actor,$key));
        } finally {
            sodium_memzero($key);
        }
    }

    /** The caller keeps the raw 32-byte key separate from the portable package. */
    public function export(int $company, int $actor, #[\SensitiveParameter] string $key): string
    {
        $this->authorize($company,$actor);
        $this->check(strlen($key) === 32);
        $plain = DB::transaction(function () use ($company,$actor) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            app(GeneralLedger::class)->run($company,$actor,false);
            $source = hash_init('sha256');
            $tables = [];
            foreach (self::TABLES as $name) {
                $table = 'sp01_'.$name;
                $fields = $unique = $rows = [];
                foreach (Schema::getColumns($table) as $column) {
                    $fields[$column['name']] = [
                        str_contains(strtolower($column['type_name']),'int'),(bool)$column['nullable'],
                    ];
                }
                foreach (Schema::getIndexes($table) as $index) {
                    if ($index['unique'] && !$index['primary']) {
                        $unique[] = $index['columns'];
                    }
                }
                hash_update($source,$table);
                foreach (DB::table($table)->where('company_id',$company)->orderBy('id')
                    ->lockForUpdate()->cursor() as $row) {
                    $values = [];
                    foreach ($fields as $column=>[$integer]) {
                        $value = $row->$column;
                        if ($integer && $value !== null) {
                            $this->check((string)(int)$value === (string)$value);
                            $value = (int)$value;
                        }
                        $values[] = $value;
                    }
                    $rows[] = $values;
                    hash_update($source,json_encode($values,JSON_THROW_ON_ERROR));
                }
                $tables[$name] = compact('fields','unique','rows');
            }
            $digest = hash_final($source);
            return json_encode(compact('company','tables','digest'),JSON_THROW_ON_ERROR);
        });
        try {
            $nonce = random_bytes(24);
            return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plain,'FinAI:SP01:v1:'.$company,$nonce,$key));
        } finally {
            sodium_memzero($plain);
        }
    }

    public function restore(int $company, int $actor, #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] string $ciphertext): array
    {
        $this->authorize($company,$actor);
        $raw = base64_decode($ciphertext,true);
        $this->check(strlen($key) === 32 && $raw !== false && strlen($raw) > 40 &&
            base64_encode($raw) === $ciphertext);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),
            'FinAI:SP01:v1:'.$company,substr($raw,0,24),$key);
        $this->check($plain !== false);
        try {
            $data = json_decode($plain,true,32,JSON_THROW_ON_ERROR);
            $this->check($data['company'] === $company && array_keys($data['tables']) === self::TABLES);
            $db = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $db->exec('PRAGMA temp_store=MEMORY');
            $db->beginTransaction();
            $target = hash_init('sha256');
            $rows = 0;
            foreach (self::TABLES as $name) {
                $table = 'sp01_'.$name;
                $schema = $data['tables'][$name];
                $fields = $schema['fields'];
                $ddl = [];
                // Never execute SQL supplied by a package, even after authentication.
                foreach ($fields as $column=>[$integer,$nullable]) {
                    $this->check(preg_match('/^[a-z_][a-z0-9_]*$/D',$column) === 1);
                    $ddl[] = '"'.$column.'" '.($integer ? 'INTEGER' : 'TEXT').
                        ($column === 'id' ? ' PRIMARY KEY' : ($nullable ? '' : ' NOT NULL'));
                }
                $this->check(isset($fields['company_id'],$fields['id']));
                foreach ($schema['unique'] as $columns) {
                    $this->check(!array_diff($columns,array_keys($fields)));
                    $ddl[] = 'UNIQUE ("'.implode('","',$columns).'")';
                }
                $db->exec("CREATE TABLE $table (".implode(',',$ddl).') STRICT');
                $insert = $db->prepare("INSERT INTO $table VALUES (".
                    implode(',',array_fill(0,count($fields),'?')).')');
                hash_update($target,$table);
                foreach ($schema['rows'] as $values) {
                    $this->check(count($values) === count($fields));
                    $insert->execute($values);
                    $rows++;
                }
                foreach ($db->query("SELECT * FROM $table ORDER BY id",PDO::FETCH_ASSOC) as $row) {
                    hash_update($target,json_encode(array_values($row),JSON_THROW_ON_ERROR));
                    $this->check($row['company_id'] === $company);
                    if (isset($row['snapshot'])) {
                        $this->check(hash_equals($row['digest'],hash('sha256',$row['snapshot'])));
                        $payload = json_decode($row['snapshot'],true,64,JSON_THROW_ON_ERROR);
                        $this->check($payload['company'] === $company &&
                            ($payload['document'] ?? null) === ($row['document'] ?? null));
                    }
                    if ($name === 'events') {
                        $this->check(hash('sha256',$row['event_key']) === $row['key_hash'] &&
                            ($row['source_key'] === null ? null : hash('sha256',$row['source_key'])) === $row['source_hash']);
                    }
                }
            }
            $digest = hash_final($target);
            $this->check(hash_equals($data['digest'],$digest));
            $this->validate($db);
            $db->commit();
            return ['tables'=>count(self::TABLES),'rows'=>$rows,'digest'=>$digest,'verified'=>true];
        } catch (\Throwable) {
            throw new DomainException('Synthetic recovery verification failed.');
        } finally {
            sodium_memzero($plain);
        }
    }

    private function validate(PDO $db): void
    {
        $this->check($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
        $entries = $db->prepare('SELECT debit,credit,amount_cents FROM sp01_finance_entries
            WHERE document=? AND period=? ORDER BY id');
        $bank = $db->prepare('SELECT statement,reference,debit,credit,amount_cents
            FROM sp01_bank_entries WHERE statement=? AND period=? ORDER BY id');
        $count = 0;
        foreach ($db->query('SELECT * FROM sp01_statements ORDER BY id',PDO::FETCH_OBJ) as $row) {
            $payload = json_decode($row->snapshot,true,32,JSON_THROW_ON_ERROR);
            $this->check($payload['statement'] === $row->statement && $payload['period'] === $row->period
                && $payload['actor'] === $row->actor_id);
            $bank->execute([$row->statement,$row->period]);
            $lines = $bank->fetchAll(PDO::FETCH_ASSOC);
            $this->check(count($lines) === count($payload['entries']));
            foreach ($lines as $index=>$line) {
                $this->check($line == $payload['entries'][$index]);
                $count++;
            }
        }
        $this->check($count === (int)$db->query('SELECT COUNT(*) FROM sp01_bank_entries')->fetchColumn());
        $periods = [];
        foreach ($db->query('SELECT * FROM sp01_invoices ORDER BY id',PDO::FETCH_OBJ) as $invoice) {
            $data = json_decode($invoice->snapshot,true,32,JSON_THROW_ON_ERROR);
            $this->check($data['period'] === $invoice->period && $data['actor'] === $invoice->actor_id);
            $entries->execute([$invoice->document,$invoice->period]);
            $actual = $entries->fetchAll(PDO::FETCH_ASSOC);
            $this->check(count($actual) === count($data['entries']));
            foreach ($actual as $index=>$line) {
                $expected = $data['entries'][$index];
                $this->check($line['debit'] === $expected['debit'] &&
                    $line['credit'] === $expected['credit'] && $line['amount_cents'] === $expected['amount_cents']);
            }
            $periods[$invoice->period][] = $invoice->digest;
        }
        foreach ($db->query('SELECT * FROM sp01_closed_periods',PDO::FETCH_OBJ) as $closed) {
            $this->check(hash_equals($closed->digest,hash('sha256',
                json_encode($periods[$closed->period] ?? [],JSON_THROW_ON_ERROR))));
        }
        $notes = $db->prepare('SELECT * FROM sp01_document_notes WHERE archive_id=? ORDER BY version');
        foreach ($db->query('SELECT * FROM sp01_archives',PDO::FETCH_OBJ) as $archive) {
            $notes->execute([$archive->id]);
            $version = 0;
            $head = null;
            while ($item = $notes->fetch(PDO::FETCH_OBJ)) {
                $entry = ['version'=>++$version,'key'=>$item->note_key,'note'=>$item->note,
                    'actor'=>$item->actor_id,'created_at'=>$item->created_at];
                $head = hash('sha256',json_encode([$archive->company_id,$archive->id,$archive->document,
                    $head ?? $archive->digest,$entry],JSON_THROW_ON_ERROR));
                $this->check($version === $item->version && hash_equals($head,$item->digest));
            }
            $this->check($head === $archive->note_head && $version === $archive->note_version);
        }
        foreach ([
            "sp01_finance_entries e LEFT JOIN sp01_invoices i USING(document,period) WHERE i.id IS NULL",
            "sp01_document_notes n LEFT JOIN sp01_archives a ON n.archive_id=a.id WHERE a.id IS NULL",
            "sp01_work_documents w LEFT JOIN sp01_plans p USING(document) WHERE p.id IS NULL",
            "sp01_production_orders p LEFT JOIN sp01_work_documents w USING(document) WHERE w.id IS NULL",
            "sp01_archives a LEFT JOIN sp01_work_documents w USING(document) WHERE w.id IS NULL",
            "sp01_serials s LEFT JOIN sp01_production_orders p USING(document)
                LEFT JOIN sp01_lots l ON s.lot=l.lot AND l.sku=json_extract(p.snapshot,'$.sku')
                WHERE p.id IS NULL OR l.id IS NULL",
            "sp01_procurement q LEFT JOIN sp01_work_documents w USING(document)
                WHERE q.category!='partner' AND w.id IS NULL",
            "sp01_journal j LEFT JOIN sp01_movements m USING(source) WHERE m.id IS NULL OR j.amount_cents<=0",
            "sp01_attempts a LEFT JOIN sp01_events e ON a.event_id=e.id WHERE e.id IS NULL",
            "sp01_events e WHERE e.attempts != (SELECT COUNT(*) FROM sp01_attempts a WHERE a.event_id=e.id)
                OR e.attempts NOT BETWEEN 1 AND 3",
            "sp01_events e LEFT JOIN sp01_events s ON e.source_hash=s.key_hash
                WHERE e.channel='rma' AND e.status='processed' AND (s.id IS NULL OR s.status!='processed')",
            "sp01_events e LEFT JOIN sp01_movements m ON e.movement_id=m.id
                WHERE e.movement_id IS NOT NULL AND (m.id IS NULL OR m.source!='SP01:'||e.event_key)",
            "sp01_lots l WHERE l.on_hand != (SELECT COALESCE(SUM(CASE
                WHEN m.kind IN ('finish','receipt','return') THEN m.quantity
                WHEN m.kind IN ('sale','issue','supplier_return') AND m.status!='reserved' THEN -m.quantity ELSE 0 END),0)
                FROM sp01_movements m WHERE m.sku=l.sku AND m.lot=l.lot)
                OR l.reserved != (SELECT COALESCE(SUM(m.quantity),0) FROM sp01_movements m
                    WHERE m.sku=l.sku AND m.lot=l.lot AND m.status='reserved')",
            "sp01_gl_lines g LEFT JOIN sp01_journal j ON g.journal_id=j.id
                WHERE j.id IS NULL OR g.source!=j.source OR g.amount_cents!=j.amount_cents
                OR g.account!=CASE WHEN g.side='debit' THEN j.debit ELSE j.credit END",
            "sp01_gl_lines GROUP BY journal_id HAVING COUNT(*)!=2 OR SUM(CASE side
                WHEN 'debit' THEN amount_cents WHEN 'credit' THEN -amount_cents ELSE NULL END) IS NOT 0",
        ] as $invalid) {
            $this->check($db->query("SELECT 1 FROM $invalid LIMIT 1")->fetchColumn() === false);
        }
    }
}
