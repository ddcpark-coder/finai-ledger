<?php

namespace Tests\Feature;

use App\Application\Sp01\Procurement;
use App\Application\Sp01\MaterialPlan;
use App\Application\Sp01\WorkDocument;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class Sp01ProcurementTest extends TestCase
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


    public function test_purchase_partial_delivery_replay_and_isolation(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        config()->set('finai.synthetic_commerce_staging_enabled',true);
        $company = Company::query()->create(['name'=>'Synthetic buyer','active'=>true]);
        $c = $company->id;
        $a = $this->actor($company,'buyer',true)->id;
        $reader = $this->actor($company,'reader',false)->id;
        $service = app(Procurement::class);
        $vendor = ['partner'=>'ABC','kind'=>'supplier'];
        $this->denied(fn () => $service->run($c,$reader,$vendor,'sp01.partner'));
        $service->run($c,$a,$vendor,'sp01.partner');
        $this->denied(fn () => $service->partner($c+1,$a,'ABC'));
        $this->denied(fn () => $service->run($c,$a,['kind'=>'subcontractor']+$vendor,'sp01.partner'));
        $plan = ['units'=>5,'lines'=>[['sku'=>'P','per_unit'=>1]]];
        $preview = app(MaterialPlan::class)->run($c,$a,$plan,'sp01.plan');
        $doc = ['document'=>'PO1'];
        app(MaterialPlan::class)->run($c,$a,$doc+$plan+['digest'=>$preview['digest']],'sp01.savePlan');
        app(WorkDocument::class)->run($c,$a,$doc,'sp01.purchase');
        $order = $service->run($c,$a,$doc+['partner'=>'ABC'],'sp01.purchaseOrder');
        $this->assertSame('open',$order['status']);
        $gr = $doc+['sku'=>'P','lot'=>'L1','receipt'=>'R1','quantity'=>2,'unit_cents'=>120];
        $partial = $service->run($c,$a,$gr,'sp01.goodsReceipt');
        $this->assertSame('partial',$partial['status']);
        $this->assertSame($partial,$service->run($c,$a,$gr,'sp01.goodsReceipt'));
        $this->denied(fn () => $service->run($c,$a,['quantity'=>3]+$gr,'sp01.goodsReceipt'));
        $next = ['lot'=>'L2','receipt'=>'R2']+$gr;
        $this->denied(fn () => $service->run($c,$a,['quantity'=>4]+$next,'sp01.goodsReceipt'));
        $this->assertDatabaseCount('sp01_journal',1);
        $done = $service->run($c,$a,['quantity'=>3]+$next,'sp01.goodsReceipt');
        $this->assertSame('received',$done['status']);
        $this->assertSame(600,$done['total_cents']);
        $this->assertSame($done,$service->run($c,$reader,$doc,'sp01.procurement'));
        DB::table('sp01_procurement')->where('reference','R1')->update(['snapshot'=>'{}']);
        $this->denied(fn () => $service->run($c,$a,$doc,'sp01.procurement'));
    }
}
