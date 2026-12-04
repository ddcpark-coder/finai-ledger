<?php

namespace Tests\Feature;

use App\Application\Accounting\SyntheticBankStatementImport;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticBankStatementImportTest extends TestCase
{
    public function test_replay_deduplicates_by_transaction_identity_not_amount(): void
    {
        $company = Company::create(['name' => 'Synthetic bank A', 'active' => true])->id;
        $other = Company::create(['name' => 'Synthetic bank B', 'active' => true])->id;
        $user = User::create(['name' => 'Synthetic writer', 'email' => 'bank-writer@example.test',
            'password' => 'synthetic-not-for-login', 'active' => true]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $role = DB::table('roles')->insertGetId(['key' => 'qa-bank-writer', 'name' => 'Synthetic QA writer']);
        $permission = DB::table('permissions')->where('key', 'ledger.post')->value('id') ??
            DB::table('permissions')->insertGetId(['key' => 'ledger.post', 'name' => 'Post journal']);
        DB::table('permission_role')->insert(['role_id' => $role, 'permission_id' => $permission]);
        $user->companies()->attach($company, ['role_id' => $role, 'status' => 'active']);

        $service = app(SyntheticBankStatementImport::class);
        $first = ['transactionId' => 'SYN-TXN-1', 'bookedOn' => '2026-12-04', 'amountCents' => 6000];
        $this->denied(fn () => $service->import($company, $user->id, 'SYN-BANK-1', [$first]), 'unavailable');

        config(['finai.synthetic_bank_statement_import_enabled' => true]);
        $this->artisan('migrate', ['--path' => 'tests/fixtures/bank-import-migrations/2026_12_04_000001_create_qa_bank_transactions.php',
            '--force' => true])->assertExitCode(0);
        $this->denied(fn () => $service->import($other, $user->id, 'SYN-BANK-1', [$first]), 'company');

        $this->assertSame(['inserted' => 1, 'duplicates' => 0],
            $service->import($company, $user->id, 'SYN-BANK-1', [$first]));
        $sameAmount = array_replace($first, ['transactionId' => 'SYN-TXN-2']);
        $this->assertSame(['inserted' => 1, 'duplicates' => 1],
            $service->import($company, $user->id, 'SYN-BANK-1', [$first, $sameAmount]));
        $this->assertSame(['inserted' => 0, 'duplicates' => 2],
            $service->import($company, $user->id, 'SYN-BANK-1', [$first, $sameAmount]));

        $new = array_replace($first, ['transactionId' => 'SYN-TXN-3']);
        $conflict = array_replace($first, ['amountCents' => 6001]);
        $this->denied(fn () => $service->import($company, $user->id, 'SYN-BANK-1', [$new, $conflict]), 'Conflicting');
        $this->assertSame(['SYN-TXN-1', 'SYN-TXN-2'],
            DB::table('qa_bank_transactions')->orderBy('id')->pluck('transaction_ref')->all());
    }

    private function denied(callable $action, string $message): void
    {
        try {
            $action();
            self::fail('Unsafe synthetic bank import must be denied.');
        } catch (DomainException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }
}
