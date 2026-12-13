<?php

namespace Tests\Feature;

use App\Application\Sp01\CommerceEngine;
use App\Application\Sp01\MaterialPlan;
use App\Application\Sp01\StockLedger;
use App\Models\Company;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Sp01CommerceEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--path' => 'database/sp01', '--force' => true])->run();
        config()->set('finai.synthetic_commerce_staging_enabled', true);
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['name' => $name, 'active' => true]);
    }

    private function actor(Company $company, string $login, bool $write): User
    {
        $actor = User::query()->create([
            'name' => $login, 'email' => $login.'@example.test',
            'password' => 'synthetic-only-test-password', 'active' => true,
        ]);
        $actor->forceFill(['email_verified_at' => now()])->save();
        $roleId = DB::table('roles')->insertGetId([
            'key' => 'sp01-commerce-'.$actor->id, 'name' => 'SP01 role', 'system' => true,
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


    private function denied(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected operation to be denied.');
        } catch (DomainException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    public function test_signed_webhook_binds_identity_time_and_original_bytes(): void
    {
        $company = $this->company('Synthetic Webhook');
        $cid = $company->id;
        $uid = $this->actor($company, 'sender', true)->id;
        $engine = new CommerceEngine();
        $key = bin2hex(random_bytes(32));
        $body = '{"event_key":"W1","channel":"commerce","sku":"A","quantity":2,"unit_cents":135}';
        $time = (string)now()->getTimestamp();
        $sign = fn ($actor, $stamp) => hash_hmac('sha256', $cid.'.'.$actor.'.'.$stamp.'.'.$body, $key);
        $signature = $sign($uid, $time);
        $submit = fn () => $engine->webhook($cid, $uid, $time, $signature, $body);
        $this->denied($submit);
        config()->set('finai.sp01_webhook_keys.'.$cid, $key);
        $expired = (string)((int)$time - 301);
        $this->denied(fn () => $engine->webhook($cid, $uid, $expired, $sign($uid, $expired), $body));
        $this->denied(fn () => $engine->webhook($cid, $uid, $time, $sign($uid+1, $time), $body));
        $this->denied(fn () => $engine->webhook($cid, $uid, $time, $signature, $body.' '));
        self::assertSame(0, DB::table('sp01_events')->count());
        self::assertSame($submit(), $submit());
        self::assertSame(1, DB::table('sp01_attempts')->count());
        self::assertSame(270, $engine->report($cid, $uid)['net_cents']);
        DB::table('sp01_events')->where('company_id', $cid)->update(['unit_cents' => 100000001]);
        $this->denied(fn () => $engine->report($cid, $uid));
    }

    public function test_source_linked_partial_return_replay_limits_and_isolation(): void
    {
        $company = $this->company('Synthetic A');
        $cid = $company->id;
        $uid = $this->actor($company, 'writer', true)->id;
        $reader = $this->actor($company, 'reader', false)->id;
        $engine = new CommerceEngine();
        $sale = ['channel'=>'commerce', 'event_key'=>'shop1', 'sku'=>'A', 'quantity'=>3, 'unit_cents'=>99];
        $rma = array_replace($sale, ['channel'=>'rma', 'event_key'=>'R1', 'source_key'=>'shop1', 'quantity'=>2]);
        $pending = $engine->ingest($cid, $uid, $rma);
        self::assertSame('SOURCE_PENDING', $pending['error_code']);
        self::assertSame($pending, $engine->ingest($cid, $uid, $rma));
        $this->denied(fn () => $engine->ingest($cid, $reader, $sale));
        $this->denied(fn () => $engine->report($this->company('Synthetic B')->id, $uid));
        $engine->ingest($cid, $uid, $sale);
        self::assertSame('processed', $engine->retry($cid, $uid, 'R1')['status']);
        $this->denied(fn () => $engine->retry($cid, $uid, 'R1'));
        $this->denied(fn () => $engine->ingest($cid, $uid, array_replace($sale, ['unit_cents'=>100])));
        $excess = $engine->ingest($cid, $uid, array_replace($rma, ['event_key'=>'R2']));
        self::assertSame('RETURN_LIMIT', $excess['error_code']);
        $this->denied(fn () => $engine->retry($cid, $uid, 'R2'));
        $report = $engine->report($cid, $reader);
        self::assertSame(99, $report['net_cents']);
        self::assertSame('shop1', $report['items'][0]['source_key']);
        self::assertSame([-198, 297, 0], array_column($report['items'], 'signed_cents'));
        self::assertSame(['SOURCE_PENDING','RETURN_LIMIT'], array_column($report['errors'], 'error_code'));
        config()->set('finai.synthetic_commerce_staging_enabled', false);
        $this->denied(fn () => $engine->report($cid, $uid));
    }

    public function test_pos_stock_retry_and_reversal_are_atomic(): void
    {
        $company = $this->company('Synthetic POS');
        $cid = $company->id;
        $uid = $this->actor($company, 'cashier', true)->id;
        $engine = new CommerceEngine();
        $sale = ['channel'=>'pos', 'event_key'=>'pos1', 'sku'=>'A', 'quantity'=>2, 'unit_cents'=>150, 'lot'=>'L1'];
        self::assertSame('LEDGER_REJECTED', $engine->ingest($cid, $uid, $sale)['error_code']);
        $engine->ingest($cid, $uid, array_replace($sale, ['event_key'=>'pos2']));
        foreach ([2,3] as $attempt) {
            self::assertSame($attempt, $engine->retry($cid, $uid, 'pos2')['attempts']);
        }
        $this->denied(fn () => $engine->retry($cid, $uid, 'pos2'));
        self::assertSame(0, DB::table('sp01_journal')->count());
        (new StockLedger())->receive($cid, $uid, 'receipt1', 'A', 'L1', 5, 90);
        $receipt = $engine->retry($cid, $uid, 'pos1');
        self::assertSame('processed', $receipt['status']);
        self::assertSame($receipt, $engine->ingest($cid, $uid, $sale));
        self::assertSame(3, (int)DB::table('sp01_lots')->value('on_hand'));
        $rma = ['channel'=>'rma', 'event_key'=>'R1', 'source_key'=>'pos1', 'sku'=>'A', 'quantity'=>2, 'unit_cents'=>150];
        self::assertSame('processed', $engine->ingest($cid, $uid, $rma)['status']);
        self::assertSame(5, (int)DB::table('sp01_lots')->value('on_hand'));
        self::assertSame(5, DB::table('sp01_journal')->count());
        self::assertSame(0, $engine->report($cid, $uid)['net_cents']);
    }

    public function test_multilevel_materials_preserve_snapshot_and_bound_expansion(): void
    {
        $company = $this->company('Synthetic BOM');
        $cid = $company->id;
        $uid = $this->actor($company, 'planner', true)->id;
        (new StockLedger())->receive($cid, $uid, 'receipt', 'P', 'lot1', 18, 5);
        $planner = new MaterialPlan();
        $preview = fn ($lines) => $planner->run($cid, $uid, ['units'=>2,'lines'=>$lines], 'sp01.plan');
        $leaf = ['sku'=>'P','per_unit'=>1];
        $assembly = fn ($sku, $per, $children) => ['sku'=>$sku,'per_unit'=>$per,'components'=>$children];
        $lines = [$assembly('A', 2, [$assembly('B', 4, [$leaf])]), $leaf];
        $plan = $preview($lines);
        self::assertSame($lines, $plan['lines']);
        self::assertCount(1, $plan['items']);
        self::assertSame(18, $plan['items'][0]['required']);
        self::assertSame(90, $plan['cost_cents']);
        self::assertTrue($plan['complete']);
        self::assertNotSame($plan['digest'], $preview([['sku'=>'P','per_unit'=>9]])['digest']);
        $planner->run($cid, $uid, ['units'=>2,'lines'=>$lines,'digest'=>$plan['digest'],
            'document'=>'BOM1'], 'sp01.savePlan');
        $review = $planner->run($cid, $uid, ['document'=>'BOM1'], 'sp01.reviewPlan');
        self::assertSame($plan, $review['plan']);
        self::assertFalse($review['changed']);
        $this->denied(fn () => $preview([$assembly('P', 1, [$leaf])]));
        $this->denied(fn () => $preview([$assembly('A', 1, [['sku'=>'B','per_unit'=>1]]),
            $assembly('B', 1, [['sku'=>'A','per_unit'=>1]])]));
        self::assertSame(198, $preview([$assembly('A', 1, array_fill(0, 99, $leaf))])['items'][0]['required']);
        $this->denied(fn () => $preview([$assembly('A', 1, array_fill(0, 100, $leaf))]));
        $deep = $huge = [$leaf];
        foreach (['A','B','C','D'] as $sku) {
            $deep = [$assembly($sku, 1, $deep)];
            $huge = [$assembly($sku, 10000, $huge)];
        }
        self::assertSame(2, $preview($deep)['items'][0]['required']);
        $this->denied(fn () => $preview([$assembly('E', 1, $deep)]));
        $this->denied(fn () => $preview($huge));
        $large = [$assembly('X', 3000, [$assembly('Y', 10000,
            [$assembly('Z', 10000, [['sku'=>'P','per_unit'=>10000]])])])];
        $this->denied(fn () => $preview([...$large, ...$large]));
    }

    public function test_maximum_page_value_and_one_cent_return_across_cursor(): void
    {
        $company = $this->company('Synthetic bounds');
        $cid = $company->id;
        $uid = $this->actor($company, 'bounds', true)->id;
        $engine = new CommerceEngine();
        $sale = ['channel'=>'commerce','sku'=>'P','quantity'=>10000,'unit_cents'=>100000000];
        for ($i = 1; $i <= 50; $i++) {
            $engine->ingest($cid, $uid, ['event_key'=>'MAX'.$i] + $sale);
        }
        $small = ['channel'=>'pos','sku'=>'P','quantity'=>3,'unit_cents'=>1];
        $engine->ingest($cid, $uid, ['event_key'=>'MIN'] + $small);
        $engine->ingest($cid, $uid, ['event_key'=>'REF','channel'=>'rma',
            'quantity'=>1,'source_key'=>'MIN'] + $small);
        $page = $engine->report($cid, $uid);
        self::assertSame(50000000000000, $page['net_cents']);
        self::assertCount(50, $page['items']);
        $last = $engine->report($cid, $uid, $page['next_cursor']);
        self::assertSame([3,-1], array_column($last['items'], 'signed_cents'));
        self::assertSame(2, $last['net_cents']);
        self::assertNull($last['next_cursor']);
    }
}
