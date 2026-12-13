<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\BalanceCalculator;
use App\Domain\Identity\Permission;
use Illuminate\Support\Facades\DB;

final class LedgerPostingGuard
{
    public static function requireWriter(int $companyId, int $userId): void
    {
        // Mandatory even for application-service calls outside an HTTP controller.
        $allowed = DB::table('company_user as membership')
            ->join('users as user', 'user.id', '=', 'membership.user_id')
            ->join('companies as company', 'company.id', '=', 'membership.company_id')
            ->join('roles as role', 'role.id', '=', 'membership.role_id')
            ->join('permission_role as assignment', 'assignment.role_id', '=', 'role.id')
            ->join('permissions as permission', 'permission.id', '=', 'assignment.permission_id')
            ->where('membership.company_id', $companyId)
            ->where('membership.user_id', $userId)
            ->where('membership.status', 'active')
            ->where('user.active', true)->whereNotNull('user.email_verified_at')
            ->where('company.active', true)
            ->where('permission.key', Permission::LedgerPost->value)
            ->exists();
        if (! $allowed) {
            throw new \DomainException('User cannot post journals in this company.');
        }
    }

    public static function openPeriod(int $companyId, int $yearId, int $periodId): object
    {
        $year = DB::table('fiscal_years')->where('id', $yearId)
            ->where('company_id', $companyId)->where('status', 'open')->first();
        if (! $year) {
            throw new \DomainException('Fiscal year is closed or belongs to another company.');
        }
        $period = DB::table('accounting_periods')->where('id', $periodId)
            ->where('fiscal_year_id', $yearId)
            ->lockForUpdate()->first();
        if (! $period || $period->status !== 'open'
            || $period->starts_on < $year->starts_on
            || $period->ends_on > $year->ends_on) {
            throw new \DomainException('Accounting period is closed or belongs to another fiscal year.');
        }
        return $period;
    }

    /** Read-only synthetic report calendar; never authorizes posting. */
    public static function historicalPeriod(int $companyId,int $yearId,int $periodId): object
    {
        if (!app()->environment('local','testing') ||
            DB::connection()->getDriverName()!=='sqlite' || DB::connection()->getDatabaseName()!==':memory:') {
            throw new \DomainException('Historical QA calendar is isolated only.');
        }
        $year=DB::table('fiscal_years')->where('id',$yearId)->where('company_id',$companyId)->first();
        $p=DB::table('accounting_periods')->where('id',$periodId)->where('fiscal_year_id',$yearId)->first();
        if (!$year || !$p || !in_array($year->status,['open','closed'],true) ||
            !in_array($p->status,['open','closed','locked'],true) ||
            $p->starts_on<$year->starts_on || $p->ends_on>$year->ends_on || $p->starts_on>$p->ends_on) {
            throw new \DomainException('Invalid historical accounting calendar.');
        }
        if ($p->status==='locked') {
            $audit=DB::table('audit_logs')->where('company_id',$companyId)->where('entity_type','accounting_period')
                ->where('entity_id',(string)$periodId)->where('event_type','accounting_period.locked')->limit(2)->get();
            if ($audit->count()!==1 || $p->locked_at===null || $p->locked_by===null ||
                (int)$audit->first()->actor_user_id!==(int)$p->locked_by ||
                json_decode($audit->first()->metadata,true,16,JSON_THROW_ON_ERROR)!==['period_no'=>(int)$p->period_no]) {
                throw new \DomainException('Locked period audit is missing or invalid.');
            }
        }
        return $p;
    }

    /**
     * Historical production evidence only; never use for posting or reversal.
     * Caller must independently authorize the reader and verify the full
     * source-bound production plan. Inactive accounts retain their identity.
     */
    public static function historicalProductionEntries(int $companyId,int $journalId): array
    {
        if (!app()->environment('local','testing') ||
            DB::connection()->getDriverName()!=='sqlite' || DB::connection()->getDatabaseName()!==':memory:') {
            throw new \DomainException('Historical production entries are isolated QA only.');
        }
        $j=DB::table('journals')->where('id',$journalId)->where('company_id',$companyId)->first();
        if (!$j || $j->status!=='posted' || $j->reversal_of_id!==null ||
            !(($j->description==='Synthetic production cost journal' &&
                preg_match('/^SYN-PROD-[0-9]{1,12}-[1-9][0-9]{0,2}$/D',$j->number)===1) ||
              ($j->description==='Synthetic production compensation journal' &&
                preg_match('/^SYN-PROD-COMP-[0-9]{1,12}$/D',$j->number)===1)) ||
            $j->number!==$j->document_ref) {
            throw new \DomainException('Not a historical production journal.');
        }
        $entries=DB::table('journal_entries')->where('journal_id',$journalId)->orderBy('line_no')->limit(101)->get()->all();
        if (count($entries)>100) throw new \DomainException('Too many production entries.');
        $amounts=[];
        foreach ($entries as $l) {
            $a=DB::table('accounts')->where('id',$l->account_id)->where('company_id',$companyId)->first();
            if (!$a || !in_array($a->type,['synthetic_inventory','synthetic_wip','synthetic_expense'],true) ||
                preg_match('/^[0-9]{3,8}$/D',$a->code)!==1 || $a->name!=='Synthetic account '.$a->code ||
                $l->cost_center_id!==null || $l->tax_code_id!==null || $l->counterparty_ref!==null ||
                $l->open_item_ref!==null || $l->description!==null || ($l->partner_id??null)!==null) {
                throw new \DomainException('Invalid historical production account or dimension.');
            }
            $amounts[]=['debit'=>$l->debit,'credit'=>$l->credit];
        }
        BalanceCalculator::assertBalanced($amounts);
        return $entries;
    }

    public static function journalEntries(int $companyId, int $journalId): array
    {
        $entries = DB::table('journal_entries')
            ->where('journal_id', $journalId)->orderBy('line_no')->get()->all();
        $amounts = [];
        foreach ($entries as $line) {
            $account = DB::table('accounts')->where('id', $line->account_id)
                ->where('company_id', $companyId)
                ->where('active', true)->where('postable', true)->exists();
            if (! $account) {
                throw new \DomainException('Journal account is not active and postable in this company.');
            }
            if ($line->cost_center_id && ! DB::table('cost_centers')
                ->where('id', $line->cost_center_id)
                ->where('company_id', $companyId)->where('active', true)->exists()) {
                throw new \DomainException('Foreign or inactive cost center on journal line.');
            }
            if ($line->tax_code_id && ! DB::table('tax_codes')
                ->where('id', $line->tax_code_id)
                ->where('company_id', $companyId)->where('active', true)->exists()) {
                throw new \DomainException('Foreign or inactive tax code on journal line.');
            }
            $amounts[] = ['debit' => $line->debit, 'credit' => $line->credit];
        }
        BalanceCalculator::assertBalanced($amounts);
        return $entries;
    }
}
