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
        'procurement','production_orders','serials','archives','document_notes','gl_lines',
    ];

    private function check(bool $valid): void
    {
        if (!$valid) {
            throw new DomainException('Synthetic recovery verification failed.');
        }
    }

    public function run(int $company, int $actor): array
    {
        $this->check(app()->environment('local','testing') &&
            config('finai.synthetic_commerce_staging_enabled',false));
        CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');

        return DB::transaction(function () use ($company,$actor) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            app(GeneralLedger::class)->run($company,$actor,false);
            $db = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $db->beginTransaction();
            $source = hash_init('sha256');
            $target = hash_init('sha256');
            $rows = 0;
            foreach (self::TABLES as $name) {
                $table = 'sp01_'.$name;
                $fields = [];
                $ddl = [];
                foreach (Schema::getColumns($table) as $column) {
                    $key = $column['name'];
                    $this->check(preg_match('/^[a-z_][a-z0-9_]*$/D',$key) === 1);
                    $integer = str_contains(strtolower($column['type_name']),'int');
                    $fields[$key] = $integer;
                    $ddl[] = '"'.$key.'" '.($integer ? 'INTEGER' : 'TEXT').
                        ($key === 'id' ? ' PRIMARY KEY' : ($column['nullable'] ? '' : ' NOT NULL'));
                }
                $this->check(isset($fields['company_id'],$fields['id']));
                foreach (Schema::getIndexes($table) as $index) {
                    if ($index['unique'] && !$index['primary']) {
                        $this->check(!array_diff($index['columns'],array_keys($fields)));
                        $ddl[] = 'UNIQUE ("'.implode('","',$index['columns']).'")';
                    }
                }
                $db->exec("CREATE TABLE $table (".implode(',',$ddl).') STRICT');
                $insert = $db->prepare("INSERT INTO $table VALUES (".
                    implode(',',array_fill(0,count($fields),'?')).')');
                hash_update($source,$table);
                hash_update($target,$table);
                foreach (DB::table($table)->where('company_id',$company)->orderBy('id')
                    ->lockForUpdate()->cursor() as $row) {
                    $values = [];
                    foreach ($fields as $key=>$integer) {
                        $value = $row->$key;
                        if ($integer && $value !== null) {
                            $this->check((string)(int)$value === (string)$value);
                            $value = (int)$value;
                        }
                        $values[] = $value;
                    }
                    $insert->execute($values);
                    hash_update($source,json_encode($values,JSON_THROW_ON_ERROR));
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
            $digest = hash_final($source);
            $this->check(hash_equals($digest,hash_final($target)));
            $this->validate($db);
            $db->commit();
            return ['tables'=>count(self::TABLES),'rows'=>$rows,'digest'=>$digest,'verified'=>true];
        });
    }

    private function validate(PDO $db): void
    {
        $this->check($db->query('PRAGMA integrity_check')->fetchColumn() === 'ok');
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
                WHEN m.kind IN ('sale','issue') AND m.status!='reserved' THEN -m.quantity ELSE 0 END),0)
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
