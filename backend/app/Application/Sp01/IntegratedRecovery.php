<?php
declare(strict_types=1);
namespace App\Application\Sp01;

use App\Application\Accounting\LedgerPostingGuard;
use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\{DB,Schema};

/**
 * Portable single-tenant QA data. No schema, login material, users, roles or application keys in the export.
 * A clean test database with matching migrations and independently provisioned identities is required.
 * No general database or HTTP import. The existing SP01 v1 format remains readable without alteration.
 */
final class IntegratedRecovery
{
    private const PREFIX='FinAI:SP02:QA:1:';
    private const LIMIT=33554432;
    private const CORE=[
        'fiscal_years','accounting_periods','accounts','journals','journal_entries','open_items',
        'sp01_lots','sp01_movements','sp01_journal','sp01_events','sp01_attempts','sp01_plans',
        'sp01_invoices','sp01_finance_entries','sp01_closed_periods','sp01_statements','sp01_bank_entries',
        'sp01_procurement','sp01_production_orders','sp01_serials','sp01_archives','sp01_document_notes',
        'sp01_gl_lines','sp01_work_documents','sp02_postings','audit_logs',
    ];
    private const OPTIONAL=[
        'warehouses','business_units','business_unit_warehouses','commerce_connections','commerce_sku_mappings',
        'commerce_order_events','synthetic_crm_opportunities','company_document_approval_policies','partners',
        'quotes','quote_lines','sales_orders','sales_order_lines','delivery_notes','delivery_note_lines',
        'invoice_sequences','issued_invoices','issued_invoice_lines',
    ];

    private function check(bool $valid): void
    {
        if (!$valid) throw new DomainException('Isolated integrated recovery refused.');
    }

    private function context(int $company,int $actor,#[\SensitiveParameter] string $key): string
    {
        $this->check(app()->environment('testing') && app()->runningInConsole() && PHP_SAPI==='cli' &&
            config('finai.synthetic_commerce_staging_enabled',false) && config('database.default')==='sqlite' &&
            DB::connection()->getDriverName()==='sqlite' && DB::connection()->getDatabaseName()===':memory:' &&
            DB::transactionLevel()===0 && strlen($key)===32 && DB::table('companies')->count()===1);
        $databases=DB::select('PRAGMA database_list');
        $this->check($databases[0]->name==='main' && $databases[0]->file==='');
        foreach ($databases as $db) $this->check(in_array($db->name,['main','temp'],true) && $db->file==='');
        LedgerPostingGuard::requireWriter($company,$actor);
        foreach (['orders.read','orders.write','ledger.read','ledger.close_period','backup.restore'] as $permission) {
            CompanyWorkflowAccess::requirePermission($company,$actor,$permission);
        }
        $tenant=DB::table('companies')->where('id',$company)->where('active',true)->first();
        $members=DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')->where('m.company_id',$company)->orderBy('u.id')
            ->get(['u.id','u.email','m.status','r.key']);
        $this->check($tenant!==null && count($members)>0);
        return self::PREFIX.hash('sha256',json_encode([$company,$tenant->name,$actor,$members],JSON_THROW_ON_ERROR));
    }

    private function names(): array
    {
        return array_merge(self::CORE,array_values(array_filter(self::OPTIONAL,fn($t)=>Schema::hasTable($t))));
    }

    /** The schema and insert identifiers come from the trusted local migration only. */
    private function schema(string $table): array
    {
        $columns=Schema::getColumnListing($table);
        // No public-link material belongs in an offline business package.
        if ($table==='quotes' && in_array('public_token_hash',$columns,true)) {
            $this->check(!DB::table('quotes')->whereNotNull('public_token_hash')->exists());
            $columns=array_values(array_diff($columns,['public_token_hash']));
        }
        $this->check($columns!==[] && !array_filter($columns,fn($n)=>!preg_match('/^[a-z_][a-z0-9_]*$/D',$n)
            || preg_match('/password|secret|token|private_key|remember_|two_factor/',$n)));
        return $columns;
    }

    private function snapshot(int $company): array
    {
        $all=[]; $count=0;
        foreach ($this->names() as $name) {
            $columns=$this->schema($name);
            $sort=in_array('id',$columns,true)?'id':'company_id';
            $rows=[];
            foreach (DB::table($name)->select($columns)->orderBy($sort)->limit(10001)->cursor() as $record) {
                $row=(array)$record;
                $this->check(array_keys($row)===$columns && count($rows)<10000 && ++$count<=50000 &&
                    (!array_key_exists('company_id',$row) || $row['company_id']===$company));
                $rows[]=array_values($row);
            }
            $all[$name]=['columns'=>$columns,'rows'=>$rows];
        }
        return $all;
    }

    private function verify(int $company,int $actor,string $period): array
    {
        $this->check(DB::selectOne('PRAGMA integrity_check')->integrity_check==='ok' &&
            DB::select('PRAGMA foreign_key_check')===[] && DB::table('sp02_postings')->exists() &&
            DB::table('journals')->count()===DB::table('sp02_postings')->count());
        $changes=DB::selectOne('SELECT total_changes() AS n')->n;
        app(PosAttemptRegister::class)->verifyAll($company,$actor);
        $proof=app(FullRecovery::class)->run($company,$actor);
        $plan=app(UnifiedFinancialPreview::class)->report($company,$actor,$period,[]);
        $posted=app(UnifiedJournal::class)->run($company,$actor,$period,[],$plan['digest'],$plan['closed']);
        $this->check($posted['new_journals']===0 && DB::selectOne('SELECT total_changes() AS n')->n===$changes);
        return ['digest'=>$posted['digest'],'sp01'=>$proof['digest'],'journals'=>$posted['journals'],
            'debit'=>$posted['debit_cents'],'credit'=>$posted['credit_cents'],'result'=>$posted['result_cents'],
            'tax'=>$posted['tax_due_cents'],'items'=>$posted['open_items'],'closed'=>$posted['closed']];
    }

    public function export(int $company,int $actor,string $period,#[\SensitiveParameter] string $key): string
    {
        $context=$this->context($company,$actor,$key);
        $plain=DB::transaction(function () use ($company,$actor,$period) {
            $proof=$this->verify($company,$actor,$period);
            $tables=$this->snapshot($company);
            return json_encode(compact('period','proof','tables'),JSON_THROW_ON_ERROR);
        });
        try {
            $this->check(strlen($plain)<=self::LIMIT);
            $nonce=random_bytes(24);
            return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain,$context,$nonce,$key));
        } finally { sodium_memzero($plain); }
    }

    public function restore(int $company,int $actor,#[\SensitiveParameter] string $key,
        #[\SensitiveParameter] string $package): array
    {
        $context=$this->context($company,$actor,$key);
        $this->check(strlen($package)<=44739300);
        $raw=base64_decode($package,true);
        $this->check($raw!==false && strlen($raw)>40 && strlen($raw)<=self::LIMIT+40 && base64_encode($raw)===$package);
        $plain=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),$context,substr($raw,0,24),$key);
        $this->check($plain!==false);
        $stage='format';
        try {
            $body=json_decode($plain,true,32,JSON_THROW_ON_ERROR);
            $this->check(array_keys($body)===['period','proof','tables'] && array_keys($body['tables'])===$this->names());
            return DB::transaction(function () use ($company,$actor,$body,&$stage) {
                $stage='target';
                foreach ($this->names() as $name) $this->check(!DB::table($name)->exists());
                DB::statement('PRAGMA defer_foreign_keys=ON');
                $count=0;
                foreach ($this->names() as $name) {
                    $stage=$name;
                    $data=$body['tables'][$name];
                    $columns=$this->schema($name);
                    $this->check($data['columns']===$columns && array_is_list($data['rows']) && count($data['rows'])<=10000);
                    foreach ($data['rows'] as $values) {
                        $this->check(++$count<=50000 && array_is_list($values) && count($values)===count($columns));
                        $row=array_combine($columns,$values);
                        $this->check(!array_key_exists('company_id',$row) || $row['company_id']===$company);
                        DB::table($name)->insert($row);
                    }
                }
                $stage='snapshot';
                $this->check($this->snapshot($company)===$body['tables']);
                $stage='reconciliation';
                $proof=$this->verify($company,$actor,$body['period']);
                $this->check($proof===$body['proof']);
                return ['verified'=>true,'tables'=>count($body['tables']),'rows'=>$count]+$proof;
            });
        } catch (\Throwable) {
            throw new DomainException('Isolated integrated recovery failed at '.$stage.'.');
        } finally { sodium_memzero($plain); }
    }
}
