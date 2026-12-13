<?php

namespace Tests\Feature;

use App\Application\Sp01\StockLedger;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Sp01StockLedgerTest extends TestCase
{
    private function actor(Company $company, string $login, bool $write): User
    {
        $actor = User::query()->create([
            'name' => $login, 'email' => $login.'@example.test',
            'password' => 'synthetic-only-test-password', 'active' => true,
        ]);
        $actor->forceFill(['email_verified_at' => now()])->save();
        $roleId = DB::table('roles')->insertGetId([
            'key' => 'sp01-'.$actor->id, 'name' => 'SP01 role', 'system' => true,
        ]);
        if ($write) {
            $permission = DB::table('permissions')
                ->where('key', 'orders.write')->value('id');
            if (! $permission) {
                $permission = DB::table('permissions')->insertGetId([
                    'key' => 'orders.write', 'name' => 'Orders write',
                ]);
            }
            DB::table('permission_role')->insert([
                'role_id' => $roleId, 'permission_id' => $permission,
            ]);
        }
        // Read permission is distinct from write, enabling true reviewer-only
        // actors to inspect the PII-free inbox without changing any order.
        $readPermission = DB::table('permissions')->where('key', 'orders.read')->value('id');
        if (! $readPermission) {
            $readPermission = DB::table('permissions')->insertGetId([
                'key' => 'orders.read', 'name' => 'Synthetic commerce review read',
            ]);
        }
        DB::table('permission_role')->insert([
            'role_id' => $roleId, 'permission_id' => $readPermission,
        ]);
        $actor->companies()->attach($company->id, [
            'role_id' => $roleId, 'status' => 'active', 'joined_at' => now(),
        ]);
        return $actor;
    }


    private function denied(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected operation to be denied.');
        } catch (\DomainException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_lot_reservations_approval_journal_and_full_return(): void
    {
        $this->artisan('migrate', [
            '--path' => 'database/sp01/2026_12_13_000001_create_sp01_stock_ledger.php',
            '--force' => true,
        ])->run();
        config()->set('finai.synthetic_commerce_staging_enabled', true);
        $company = Company::query()->create(['name' => 'Synthetic lot', 'active' => true]);
        $c = $company->id;
        $a = $this->actor($company, 'seller', true)->id;
        $b = $this->actor($company, 'reviewer', true)->id;
        $ledger = app(StockLedger::class);
        $this->denied(fn () => $ledger->receive($c + 1, $a, 'GR', 'P', 'L', 5, 120));
        $ledger->receive($c, $a, 'GR', 'P', 'L', 5, 120);
        $ledger->sell($c, $a, 'S', 'P', 'L', 4, 800, true);
        $this->denied(fn () => $ledger->sell($c, $a, 'X', 'P', 'L', 2, 400));
        $this->denied(fn () => $ledger->approve($c, $a, 'S'));
        $this->assertDatabaseCount('sp01_journal', 1);
        $this->assertDatabaseHas('sp01_lots', ['on_hand' => 5, 'reserved' => 4]);
        $ledger->approve($c, $b, 'S');
        $this->assertDatabaseHas('sp01_journal', ['actor_id' => $b, 'source' => 'S',
            'debit' => 'cost_of_sales', 'credit' => 'inventory', 'amount_cents' => 480]);
        $ledger->sell($c, $a, 'POS', 'P', 'L', 1, 200);
        $this->assertDatabaseHas('sp01_lots', ['on_hand' => 0, 'reserved' => 0]);
        $ledger->reverse($c, $a, 'S', 'RMA');
        $this->denied(fn () => $ledger->reverse($c, $a, 'S', 'RMA2'));
        $this->assertDatabaseHas('sp01_lots', ['on_hand' => 4, 'reserved' => 0]);
        $this->assertDatabaseHas('sp01_journal', ['source' => 'RMA',
            'debit' => 'revenue', 'credit' => 'receivable', 'amount_cents' => 800]);
        $this->assertDatabaseHas('sp01_journal', ['source' => 'RMA',
            'debit' => 'inventory', 'credit' => 'cost_of_sales', 'amount_cents' => 480]);
        $this->assertDatabaseCount('sp01_journal', 7);
    }

    public function test_material_issue_preserves_reservations_and_reconciles_wip(): void
    {
        $this->artisan('migrate', [
            '--path' => 'database/sp01/2026_12_13_000001_create_sp01_stock_ledger.php',
            '--force' => true,
        ])->run();
        config()->set('finai.synthetic_commerce_staging_enabled', true);
        $company = Company::query()->create(['name' => 'Synthetic materials', 'active' => true]);
        $c = $company->id;
        $a = $this->actor($company, 'operator', true)->id;
        $reader = $this->actor($company, 'observer', false)->id;
        $ledger = app(StockLedger::class);
        $ledger->receive($c, $a, 'GR', 'P', 'L', 5, 120);
        $ledger->sell($c, $a, 'S', 'P', 'L', 2, 500, true);
        $this->denied(fn () => $ledger->issue($c, $reader, 'WO', 'P', 'L', 1));
        $this->denied(fn () => $ledger->issue($c, $a, 'WO', 'P', 'L', 4));
        $stock = DB::table('sp01_lots')->where('company_id', $c);
        $stock->update(['unit_cost' => 121]);
        $this->denied(fn () => $ledger->issue($c, $a, 'WO', 'P', 'L', 2));
        $stock->update(['unit_cost' => 120]);
        $issue = $ledger->issue($c, $a, 'WO', 'P', 'L', 2);
        $this->assertSame(240, (int) $issue['total_cents']);
        $this->denied(fn () => $ledger->issue($c, $a, 'WO', 'P', 'L', 1));
        $this->denied(fn () => $ledger->reverse($c, $a, 'WO', 'RMA'));
        $this->assertDatabaseHas('sp01_lots', ['on_hand' => 3, 'reserved' => 2]);
        $this->assertDatabaseHas('sp01_journal', ['source' => 'WO',
            'debit' => 'wip', 'credit' => 'inventory', 'amount_cents' => 240]);
        $this->assertSame(['lots' => 1, 'movements' => 3, 'entries' => 2],
            $ledger->reconcile($c, $reader));
        DB::table('sp01_journal')->where('company_id', $c)->where('source', 'WO')
            ->update(['debit' => 'cost_of_sales']);
        $this->denied(fn () => $ledger->reconcile($c, $reader));
    }

    public function test_atomic_batches_and_independent_reconciliation(): void
    {
        $this->artisan('migrate', [
            '--path' => 'database/sp01/2026_12_13_000001_create_sp01_stock_ledger.php',
            '--force' => true,
        ])->run();
        config()->set('finai.synthetic_commerce_staging_enabled', true);
        $company = Company::query()->create(['name' => 'Synthetic batch', 'active' => true]);
        $c = $company->id;
        $a = $this->actor($company, 'seller', true)->id;
        $b = $this->actor($company, 'reviewer', true)->id;
        $ledger = app(StockLedger::class);
        $ledger->receive($c, $a, 'GR', 'P', 'L', 5, 120);
        $line = ['sku' => 'P', 'lot' => 'L', 'quantity' => 3, 'total_cents' => 600];
        $lines = [['source' => 'A'] + $line, ['source' => 'B'] + $line];
        $this->denied(fn () => $ledger->reserveBatch($c, $a, $lines));
        $this->assertDatabaseCount('sp01_movements', 1);
        $lines[1]['quantity'] = 2;
        $ledger->reserveBatch($c, $a, $lines);
        $this->denied(fn () => $ledger->approveBatch($c, $b, ['A', 'unknown']));
        $this->assertDatabaseHas('sp01_lots', ['on_hand' => 5, 'reserved' => 5]);
        $this->assertSame(1, $ledger->reconcile($c, $a)['entries']);
        $ledger->approveBatch($c, $b, ['A', 'B']);
        $ledger->reverse($c, $b, 'A', 'RETURN');
        $this->assertSame(['lots' => 1, 'movements' => 4, 'entries' => 7],
            $ledger->reconcile($c, $a));
        $lot = DB::table('sp01_lots')->where('company_id', $c);
        $lot->update(['on_hand' => 2]);
        $this->denied(fn () => $ledger->reconcile($c, $a));
        $lot->update(['on_hand' => 3]);
        DB::table('sp01_journal')->where('company_id', $c)->where('source', 'GR')
            ->update(['amount_cents' => 601]);
        $this->denied(fn () => $ledger->reconcile($c, $a));
    }

    public function test_completion_conserves_cost_and_supports_sales_and_reissue(): void
    {
        $this->artisan('migrate', [
            '--path' => 'database/sp01/2026_12_13_000001_create_sp01_stock_ledger.php',
            '--force' => true,
        ])->run();
        config()->set('finai.synthetic_commerce_staging_enabled', true);
        $company = Company::query()->create(['name' => 'Synthetic finish', 'active' => true]);
        $c = $company->id;
        $a = $this->actor($company, 'producer', true)->id;
        $ledger = app(StockLedger::class);
        $ledger->receive($c,$a,'GR','P','L',2,100);
        $ledger->issue($c,$a,'WIP:WO:1','P','L',2);
        $this->denied(fn () => $ledger->finish($c,$a,'WO','FG',3,199,50,40,11));
        $result = $ledger->finish($c,$a,'WO','FG',3,200,50,40,11);
        $this->assertSame(301,$result['total_cents']);
        $this->assertSame([2,1],array_column($result['lots'],'quantity'));
        $this->assertSame([100,101],array_column($result['lots'],'unit_cents'));
        $this->denied(fn () => $ledger->finish($c,$a,'WO','FG',3,200,0,0,0));
        $this->assertDatabaseHas('sp01_journal',['source'=>'COST:WO:external',
            'debit'=>'wip','credit'=>'external','amount_cents'=>11]);
        $this->assertDatabaseHas('sp01_journal',['source'=>'FG:WO:1',
            'debit'=>'inventory','credit'=>'wip','amount_cents'=>200]);
        $ledger->sell($c,$a,'SALE','FG','FG_WO_1',2,500);
        $ledger->issue($c,$a,'WIP:SECOND:1','FG','FG_WO_2',1);
        $ledger->finish($c,$a,'SECOND','NEXT',1,101,0,0,0);
        $this->assertSame(4,$ledger->reconcile($c,$a)['lots']);
        DB::table('sp01_journal')->where('source','FG:WO:2')->update(['amount_cents'=>100]);
        $this->denied(fn () => $ledger->reconcile($c,$a));
    }
}
