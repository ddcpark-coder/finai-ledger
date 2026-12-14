<?php

namespace Tests\Feature;

use App\Application\Integrations\StageSyntheticProviderOrder;
use App\Application\Integrations\SyntheticCommerceReview;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class Next14cSyntheticProviderOrdersTest extends TestCase
{
    private const SECRET = 'SYNTHETIC-ONLY-PROVIDER-ORDER-HMAC-NOT-REAL-2026';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->boolean('active')->default(true);
        });
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_14_000023_create_business_units_and_commerce_inbox.php',
            '--force' => true,
        ])->run();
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
            'key' => 'next14c-'.$actor->id, 'name' => 'NEXT14C role', 'system' => true,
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

    private function fixtures(Company $company, string $provider): int
    {
        $warehouse = DB::table('warehouses')->insertGetId([
            'company_id' => $company->id, 'active' => true,
        ]);
        $connection = DB::table('commerce_connections')->insertGetId([
            'company_id' => $company->id,
            'code' => $this->code($provider),
            'provider' => $provider, 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('commerce_sku_mappings')->insert([
            'company_id' => $company->id, 'connection_id' => $connection,
            'external_sku' => 'SYN-TAB-10070', 'internal_sku' => 'SYN-TAB-10070',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $warehouse;
    }

    private function code(string $provider): string
    {
        return $provider === 'shopify' ? 'SYN-SHOP-01' : 'SYN-WOO-01';
    }

    private function payload(string $provider): array
    {
        $data = [
            'id' => 7001, 'demoOnly' => true,
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'currency' => 'EUR',
        ];
        if ($provider === 'shopify') {
            return [
                ...$data, 'total_price' => '250.00',
                'line_items' => [
                    ['sku' => 'SYN-TAB-10070', 'quantity' => 2, 'price' => '125.00'],
                ],
            ];
        }
        return [
            ...$data, 'total' => '250.00',
            'line_items' => [
                ['sku' => 'SYN-TAB-10070', 'quantity' => 2,
                 'price' => '125.00', 'total' => '250.00'],
            ],
        ];
    }

    private function signed(string $provider, array $payload): array
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = base64_encode(hash_hmac('sha256', $raw, self::SECRET, true));
        if ($provider === 'shopify') {
            return [$raw, [
                'Content-Type' => 'application/json',
                'X-Shopify-Topic' => 'orders/create',
                'X-Shopify-Hmac-SHA256' => $signature,
                'X-Shopify-Shop-Domain' => 'synthetic-shop.myshopify.com',
                'X-Shopify-Webhook-Id' => '11111111-2222-4333-8444-555555555555',
            ]];
        }
        return [$raw, [
            'Content-Type' => 'application/json',
            'X-WC-Webhook-Topic' => 'order.created',
            'X-WC-Webhook-Resource' => 'order',
            'X-WC-Webhook-Signature' => $signature,
            'X-WC-Webhook-Delivery-ID' => '7001',
        ]];
    }

    private function send(int $company, int $actor, string $provider,
        string $raw, array $headers, int $warehouse): array
    {
        return app(StageSyntheticProviderOrder::class)->execute(
            $company, $actor, $provider, $raw, $headers,
            self::SECRET, $this->code($provider), $warehouse);
    }

    private function rejects(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Synthetic adapter must reject unsafe orders.');
        } catch (\DomainException $error) {
            $this->assertNotSame('', $error->getMessage());
        }
    }

    public function test_phase2_commerce_evidence_is_scoped_read_only_and_source_linked(): void
    {
        $company = $this->company('Synthetic A');
        $foreign = $this->company('Synthetic B');
        $writer = $this->actor($company, 'writer', true);
        $reader = $this->actor($company, 'reader', false);
        $outsider = $this->actor($foreign, 'outsider', true);
        $review = app(SyntheticCommerceReview::class);
        $ids = [];
        foreach (['shopify', 'woocommerce'] as $provider) {
            $warehouse = $this->fixtures($company, $provider);
            [$raw, $headers] = $this->signed($provider, $this->payload($provider));
            $ids[$provider] = $this->send($company->id, $writer->id,
                $provider, $raw, $headers, $warehouse)['id'];
            $this->send($company->id, $writer->id, $provider, $raw, $headers, $warehouse);
        }
        $review->decide($company->id, $writer->id, $ids['shopify'], 'hold');
        $page = $review->evidence($company->id, $reader->id, limit: 1);
        $this->assertSame('current_page_only', $page['scope']);
        $this->assertSame('staged_order_amount_not_revenue', $page['measure']);
        $this->assertFalse($page['posting']);
        $this->assertSame(['count' => 1, 'amount_cents' => 25000,
            'source_ids' => [$ids['shopify']]], $page['groups']['shopify']['hold']);
        $this->assertSame(0, $page['groups']['woocommerce']['review']['count']);
        $next = $review->evidence($company->id, $reader->id, $page['next_cursor'], 1);
        $this->assertSame([$ids['woocommerce']], $next['groups']['woocommerce']['review']['source_ids']);
        $this->assertNull($next['next_cursor']);
        $this->assertSame(25000, $next['groups']['woocommerce']['review']['amount_cents']);
        $this->rejects(fn () => $review->evidence($company->id, $outsider->id));
        $this->assertDatabaseCount('commerce_order_events', 2);
        $this->assertDatabaseCount('audit_logs', 3);
        DB::table('commerce_order_events')->where('id', $ids['shopify'])
            ->update(['fingerprint' => str_repeat('0', 64)]);
        $this->rejects(fn () => $review->evidence($company->id, $reader->id));
        config()->set('finai.synthetic_commerce_staging_enabled', false);
        $this->rejects(fn () => $review->evidence($company->id, $reader->id));
    }

    public function test_both_provider_shaped_orders_stage_only_synthetic_review_and_dedupe(): void
    {
        $company = $this->company('Synthetic A');
        $actor = $this->actor($company, 'writer', true);
        foreach (['shopify', 'woocommerce'] as $provider) {
            $warehouse = $this->fixtures($company, $provider);
            [$raw, $headers] = $this->signed($provider, $this->payload($provider));
            $first = $this->send($company->id, $actor->id,
                $provider, $raw, $headers, $warehouse);
            $second = $this->send($company->id, $actor->id,
                $provider, $raw, $headers, $warehouse);
            $this->assertFalse($first['replayed']);
            $this->assertTrue($second['replayed']);
            $this->assertSame('review', $first['status']);
            $this->assertSame($first['id'], $second['id']);
        }
        $this->assertDatabaseCount('commerce_order_events', 2);
        $this->assertDatabaseCount('audit_logs', 2);
        foreach (DB::table('commerce_order_events')->get() as $entry) {
            $stored = json_decode($entry->normalized_json, true, 32, JSON_THROW_ON_ERROR);
            $this->assertTrue($stored['demo_only']);
            $this->assertFalse($stored['posting']);
            $this->assertSame('review', $stored['status']);
            $this->assertSame(25000, $stored['total_cents']);
            $this->assertSame('SYN-TAB-10070', $stored['lines'][0]['internal_sku']);
            $this->assertArrayNotHasKey('customer', $stored);
            $this->assertArrayNotHasKey('billing', $stored);
        }
    }

    public function test_changed_signed_body_wrong_total_and_personal_data_fail_closed(): void
    {
        $company = $this->company('Synthetic A');
        $actor = $this->actor($company, 'writer', true);
        $warehouse = $this->fixtures($company, 'woocommerce');
        [$raw, $headers] = $this->signed('woocommerce', $this->payload('woocommerce'));
        $this->rejects(fn () => $this->send($company->id, $actor->id,
            'woocommerce', $raw.' ', $headers, $warehouse));
        foreach ([
            ['customer' => ['email' => 'person@example.test']],
            ['billing' => ['address_1' => 'fiction']],
            ['total' => '249.99'], ['total' => 250.00], ['currency' => 'USD'],
            ['demoOnly' => false], ['id' => 1234],
            ['issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time()-1200)],
            ['line_items' => [['sku' => 'SYN-TAB-10070', 'quantity' => 2,
                'price' => '125.00', 'total' => '249.99']]],
        ] as $bad) {
            [$signedRaw, $signedHeaders] = $this->signed('woocommerce',
                [...$this->payload('woocommerce'), ...$bad]);
            $this->rejects(fn () => $this->send(
                $company->id, $actor->id, 'woocommerce',
                $signedRaw, $signedHeaders, $warehouse));
        }
        $this->assertDatabaseCount('commerce_order_events', 0);
    }

    public function test_tenant_permission_and_warehouse_are_checked_before_any_audit(): void
    {
        $company = $this->company('Synthetic A');
        $foreign = $this->company('Synthetic B');
        $writer = $this->actor($company, 'writer', true);
        $reader = $this->actor($company, 'reader', false);
        $otherWriter = $this->actor($foreign, 'otherwriter', true);
        $warehouse = $this->fixtures($company, 'shopify');
        [$raw, $headers] = $this->signed('shopify', $this->payload('shopify'));
        $this->rejects(fn () => $this->send(
            $company->id, $reader->id, 'shopify', $raw, $headers, $warehouse));
        $this->rejects(fn () => $this->send(
            $company->id, $otherWriter->id, 'shopify', $raw, $headers, $warehouse));
        $this->rejects(fn () => $this->send(
            $foreign->id, $otherWriter->id, 'shopify', $raw, $headers, $warehouse));
        $this->assertDatabaseCount('commerce_order_events', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_same_synthetic_order_under_new_delivery_id_is_idempotent_but_changed_lines_fail(): void
    {
        $company = $this->company('Synthetic A');
        $actor = $this->actor($company, 'writer', true);
        foreach (['shopify', 'woocommerce'] as $provider) {
            $warehouse = $this->fixtures($company, $provider);
            [$raw, $originalHeaders] = $this->signed($provider, $this->payload($provider));
            $original = $this->send(
                $company->id, $actor->id, $provider, $raw, $originalHeaders, $warehouse);
            $otherHeader = $provider === 'shopify'
                ? ['X-Shopify-Webhook-Id' => '22222222-2222-4333-8444-555555555555']
                : ['X-WC-Webhook-Delivery-ID' => '7002'];
            $newDeliveryHeaders = [...$originalHeaders, ...$otherHeader];

            // Same provider order, same normalized data, different signed delivery:
            // no duplicate order/event row and no duplicate audit.
            $redelivered = $this->send(
                $company->id, $actor->id, $provider, $raw, $newDeliveryHeaders, $warehouse);
            $this->assertTrue($redelivered['replayed']);
            $this->assertSame($original['id'], $redelivered['id']);

            $changed = $this->payload($provider);
            $changed['line_items'][0]['price'] = '125.50';
            if ($provider === 'shopify') {
                $changed['total_price'] = '251.00';
            } else {
                $changed['line_items'][0]['total'] = '251.00';
                $changed['total'] = '251.00';
            }
            [$alteredRaw, $alteredHeaders] = $this->signed($provider, $changed);
            $alteredHeaders = [...$alteredHeaders, ...$otherHeader];
            $this->rejects(fn () => $this->send($company->id, $actor->id,
                $provider, $alteredRaw, $alteredHeaders, $warehouse));
        }
        $this->assertDatabaseCount('commerce_order_events', 2);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_disabled_adapter_rejects_valid_signed_synthetic_order(): void
    {
        $company = $this->company('Synthetic A');
        $actor = $this->actor($company, 'writer', true);
        $warehouse = $this->fixtures($company, 'shopify');
        [$raw, $headers] = $this->signed('shopify', $this->payload('shopify'));
        config()->set('finai.synthetic_commerce_staging_enabled', false);
        $this->rejects(fn () => $this->send(
            $company->id, $actor->id, 'shopify', $raw, $headers, $warehouse));
        $this->assertDatabaseCount('commerce_order_events', 0);
    }

    public function test_synthetic_commerce_reviewer_can_read_but_only_writer_can_decide_and_audit_once(): void
    {
        $company = $this->company('Synthetic A');
        $other = $this->company('Synthetic B');
        $writer = $this->actor($company, 'writer', true);
        $reader = $this->actor($company, 'reader', false);
        $outsider = $this->actor($other, 'outsider', true);
        $review = app(SyntheticCommerceReview::class);

        $created = [];
        foreach (['shopify', 'woocommerce'] as $provider) {
            $warehouse = $this->fixtures($company, $provider);
            [$raw, $headers] = $this->signed($provider, $this->payload($provider));
            $created[$provider] = $this->send(
                $company->id, $writer->id, $provider, $raw, $headers, $warehouse);
        }
        $this->assertDatabaseCount('commerce_order_events', 2);
        $this->assertDatabaseCount('audit_logs', 2);

        $page = $review->list($company->id, $reader->id, limit: 1);
        $this->assertCount(1, $page['items']);
        $this->assertNotNull($page['next_cursor']);
        $this->assertTrue($page['items'][0]['demo_only']);
        $this->assertFalse($page['items'][0]['posting']);
        $this->assertArrayNotHasKey('normalized_json', $page['items'][0]);
        $this->assertArrayNotHasKey('customer', $page['items'][0]);
        $next = $review->list($company->id, $reader->id,
            afterId: $page['next_cursor'], limit: 1);
        $this->assertCount(1, $next['items']);
        $this->assertNull($next['next_cursor']);

        $this->rejects(fn () => $review->decide(
            $company->id, $reader->id, $created['shopify']['id'], 'reviewed'));
        $this->rejects(fn () => $review->list(
            $company->id, $outsider->id));
        $this->rejects(fn () => $review->decide(
            $other->id, $outsider->id, $created['shopify']['id'], 'reviewed'));

        $done = $review->decide(
            $company->id, $writer->id, $created['shopify']['id'], 'reviewed');
        $this->assertSame('reviewed', $done['status']);
        $this->assertFalse($done['posting']);
        $this->assertFalse($done['inventory_reserved']);
        $this->assertFalse($done['invoice_created']);
        $this->assertFalse($done['replayed']);
        $this->assertTrue($review->decide(
            $company->id, $writer->id, $created['shopify']['id'], 'reviewed')['replayed']);
        $this->rejects(fn () => $review->decide(
            $company->id, $writer->id, $created['shopify']['id'], 'hold'));
        $this->assertSame('hold', $review->decide(
            $company->id, $writer->id, $created['woocommerce']['id'], 'hold')['status']);

        $this->assertDatabaseCount('commerce_order_events', 2);
        $this->assertDatabaseCount('audit_logs', 4); // staging + one decision each
        $statuses = $review->list($company->id, $reader->id)['items'];
        $this->assertSame(['reviewed', 'hold'],
            array_column($statuses, 'status'));
        // A signed duplicate must preserve its actual held/reviewed disposition.
        [$raw, $headers] = $this->signed('shopify', $this->payload('shopify'));
        $warehouse = DB::table('warehouses')->where('company_id', $company->id)
            ->orderBy('id')->value('id');
        $this->assertSame('reviewed', $this->send(
            $company->id, $writer->id, 'shopify', $raw, $headers, $warehouse)['status']);
        $this->assertDatabaseCount('audit_logs', 4);
    }

    public function test_synthetic_commerce_review_rejects_tampering_and_audit_failure_rolls_back(): void
    {
        $company = $this->company('Synthetic A');
        $writer = $this->actor($company, 'writer', true);
        $warehouse = $this->fixtures($company, 'shopify');
        [$raw, $headers] = $this->signed('shopify', $this->payload('shopify'));
        $created = $this->send(
            $company->id, $writer->id, 'shopify', $raw, $headers, $warehouse);
        $review = app(SyntheticCommerceReview::class);
        $this->rejects(fn () => $review->decide(
            $company->id, $writer->id, $created['id'], 'approved'));
        $this->rejects(fn () => $review->list($company->id, $writer->id, limit: 200));
        $this->assertDatabaseCount('audit_logs', 1);

        // Deliberately fail the audit insert inside a single SQLite test
        // transaction: the review status must remain unchanged.
        Schema::drop('audit_logs');
        try {
            $review->decide($company->id, $writer->id, $created['id'], 'hold');
            $this->fail('Missing audit table must reject synthetic review.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('commerce_order_events', [
                'id' => $created['id'], 'company_id' => $company->id,
                'status' => 'review',
            ]);
        }
        DB::table('commerce_order_events')->where('id', $created['id'])
            ->update(['fingerprint' => str_repeat('0', 64)]);
        $this->rejects(fn () => $review->list($company->id, $writer->id));
        $this->rejects(fn () => $review->decide(
            $company->id, $writer->id, $created['id'], 'reviewed'));
    }

    public function test_synthetic_commerce_review_flag_blocks_read_and_write_even_with_membership(): void
    {
        $company = $this->company('Synthetic A');
        $writer = $this->actor($company, 'writer', true);
        $review = app(SyntheticCommerceReview::class);
        config()->set('finai.synthetic_commerce_staging_enabled', false);
        $this->rejects(fn () => $review->list($company->id, $writer->id));
        $this->rejects(fn () => $review->decide(
            $company->id, $writer->id, 1, 'hold'));
        $this->assertDatabaseCount('commerce_order_events', 0);
    }


    public function test_local_synthetic_review_http_ui_requires_session_read_and_write_role(): void
    {
        $company = $this->company('Synthetic A');
        $foreign = $this->company('Synthetic B');
        $writer = $this->actor($company, 'writer', true);
        $reader = $this->actor($company, 'reader', false);
        $outsider = $this->actor($foreign, 'outsider', true);
        $warehouse = $this->fixtures($company, 'shopify');
        [$raw, $headers] = $this->signed('shopify', $this->payload('shopify'));
        $staged = $this->send(
            $company->id, $writer->id, 'shopify', $raw, $headers, $warehouse);
        $url = '/api/companies/'.$company->id.'/demo/commerce-review';

        $this->getJson($url)->assertUnauthorized();
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'reviewed',
        ])->assertUnauthorized();

        $this->actingAs($reader);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.items.0.status', 'review')
            ->assertJsonPath('data.items.0.demo_only', true)
            ->assertJsonPath('data.items.0.posting', false)
            ->assertJsonMissingPath('data.items.0.normalized_json');
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'reviewed',
        ])->assertForbidden();
        $this->assertDatabaseCount('audit_logs', 1);

        $this->actingAs($outsider);
        $this->getJson($url)->assertForbidden();
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'hold',
        ])->assertForbidden();

        $this->actingAs($writer);
        $this->getJson($url.'?after_id=-1')->assertUnprocessable();
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'posted',
        ])->assertUnprocessable();
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'reviewed',
        ])->assertOk()
            ->assertJsonPath('data.status', 'reviewed')
            ->assertJsonPath('data.posting', false)
            ->assertJsonPath('data.invoice_created', false);
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'reviewed',
        ])->assertOk()->assertJsonPath('data.replayed', true);
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'hold',
        ])->assertStatus(409);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.items.0.status', 'reviewed');
        $this->assertDatabaseCount('commerce_order_events', 1);
        $this->assertDatabaseCount('audit_logs', 2);

        config()->set('finai.synthetic_commerce_staging_enabled', false);
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'reviewed',
        ])->assertNotFound();
        config()->set('finai.synthetic_commerce_staging_enabled', true);
        app()->instance('env', 'production');
        $this->getJson($url)->assertNotFound();
        $this->postJson($url.'/'.$staged['id'].'/decision', [
            'decision' => 'reviewed',
        ])->assertNotFound();
    }



    public function test_sp01_session_to_lot_sale_report_and_return(): void
    {
        $this->artisan('migrate', ['--path' => 'database/sp01', '--force' => true])->run();
        $company = $this->company('SP01 Demo');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->actor($this->company('Other'), 'outside', true));
        $this->getJson($url)->assertForbidden();
        $this->actingAs($this->actor($company, 'reader', false));
        $this->postJson($url.'/events', [])->assertForbidden();
        $writer = $this->actor($company, 'writer', true);
        $this->actingAs($writer);
        $line = ['sku'=>'BOX', 'lot'=>'L1', 'quantity'=>2, 'unit_cents'=>500];
        $this->postJson($url.'/receive', ['source'=>'GR1', 'unit_cents'=>200] + $line)->assertOk();
        $sale = ['channel'=>'pos', 'event_key'=>'POS1'] + $line;
        foreach ([true, '2', 1.5, 0, -1, 10001, null] as $bad) {
            $this->postJson($url.'/events', ['quantity'=>$bad] + $sale)->assertStatus(422);
        }
        $this->postJson($url.'/events', ['amount'=>1] + $sale)->assertStatus(422);
        $this->assertDatabaseCount('sp01_events', 0);
        $this->postJson($url.'/events', $sale)->assertOk()->assertJsonPath('data.status','processed');
        $this->postJson($url.'/events', $sale)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.net_cents',1000)
            ->assertJsonPath('data.items.0.event_key','POS1');
        $this->postJson($url.'/events', [
            'channel'=>'rma', 'event_key'=>'RET1', 'source_key'=>'POS1',
        ] + array_diff_key($line, ['lot'=>true]))->assertOk()->assertJsonPath('data.status','processed');
        $this->getJson($url)->assertOk()->assertJsonPath('data.net_cents',0);
        $this->getJson($url.'/reconcile')->assertOk()->assertJsonPath('data.entries', 5);
        $this->postJson($url.'/reserve', ['lines'=>[
            ['source'=>'B1','sku'=>'BOX','lot'=>'L1','quantity'=>1,'total_cents'=>500],
            ['source'=>'B2','sku'=>'BOX','lot'=>'L1','quantity'=>1,'total_cents'=>300],
        ]])->assertOk();
        $this->postJson($url.'/approve', ['sources'=>['B1','B2']])->assertStatus(409);
        $this->actingAs($this->actor($company, 'second', true));
        $this->postJson($url.'/approve', ['sources'=>['B1','B2']])->assertOk();
        $this->getJson($url.'/reconcile')->assertOk()->assertJsonPath('data.entries', 9);
        $this->actingAs($writer);
        $payload = ['event_key'=>'W1','channel'=>'commerce','sku'=>'BOX','quantity'=>1,'unit_cents'=>1];
        $key = random_bytes(32);
        config()->set('finai.sp01_webhook_keys.'.$company->id, $key);
        $time = (string) time();
        $signature = hash_hmac('sha256', implode('.', [$company->id,$writer->id,$time,json_encode($payload)]), $key);
        $headers = ['X-Sp01-Time'=>$time,'X-Sp01-Signature'=>$signature];
        $this->postJson($url.'/webhook', $payload, $headers)->assertOk();
        $this->postJson($url.'/webhook', ['quantity'=>2] + $payload, $headers)->assertStatus(409);
        $this->getJson($url)->assertJsonPath('data.net_cents',1);
        config()->set('finai.synthetic_commerce_staging_enabled', false);
        $this->getJson($url)->assertNotFound();
    }

    public function test_material_plan_fifo_shortage_snapshot_and_drift(): void
    {
        $this->artisan('migrate', ['--path'=>'database/sp01','--force'=>true])->run();
        $company = $this->company('Synthetic MRP');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $writer = $this->actor($company,'mrpwriter',true);
        $this->actingAs($writer);
        foreach ([['GR1','Z',4,101],['GR2','A',5,124]] as [$source,$lot,$quantity,$price]) {
            $this->postJson($url.'/receive',compact('source','lot','quantity')+
                ['sku'=>'P','unit_cents'=>$price])->assertOk();
        }
        $this->postJson($url.'/reserve',['lines'=>[
            ['source'=>'RES','lot'=>'Z','sku'=>'P','quantity'=>2,'total_cents'=>400],
        ]])->assertOk();
        $bom = ['units'=>2,'lines'=>[['sku'=>'P','per_unit'=>2],['sku'=>'P','per_unit'=>1],
            ['sku'=>'X','per_unit'=>3]]];
        $this->postJson($url.'/plan',['units'=>0]+$bom)->assertStatus(422);
        $this->postJson($url.'/plan',['units'=>'2']+$bom)->assertStatus(409);
        $this->actingAs($this->actor($company,'mrpread',false));
        $result = $this->postJson($url.'/plan',$bom)->assertOk()
            ->assertJsonPath('data.complete',false)->assertJsonPath('data.cost_cents',698)
            ->assertJsonPath('data.items.0.lots.0.source','GR1')
            ->assertJsonPath('data.items.0.lots.0.quantity',2)
            ->assertJsonPath('data.items.0.lots.1.quantity',4)
            ->assertJsonPath('data.items.1.shortage',6);
        $save = $bom + ['document'=>'WO1','digest'=>$result->json('data.digest')];
        $this->postJson($url.'/savePlan',$save)->assertForbidden();
        $this->actingAs($writer);
        $this->postJson($url.'/savePlan',$save)->assertOk();
        $this->postJson($url.'/savePlan',$save)->assertOk();
        $this->assertDatabaseCount('sp01_plans',1);
        $this->assertDatabaseCount('sp01_journal',2);
        $this->postJson($url.'/receive',['source'=>'GR3','lot'=>'X1','quantity'=>6,
            'sku'=>'X','unit_cents'=>30])->assertOk();
        $this->postJson($url.'/savePlan',['document'=>'WO2']+$save)->assertStatus(409);
        $this->postJson($url.'/reviewPlan',['document'=>'WO1'])->assertOk()
            ->assertJsonPath('data.changed',true)->assertJsonPath('data.plan.cost_cents',698)
            ->assertJsonPath('data.current.complete',true)->assertJsonPath('data.current.cost_cents',878);
        $this->actingAs($this->actor($this->company('Other plan'),'foreignplan',true));
        $this->postJson($url.'/reviewPlan',['document'=>'WO1'])->assertForbidden();
        $this->actingAs($writer);
        DB::table('sp01_plans')->where('company_id',$company->id)->update(['snapshot'=>'{}']);
        $this->postJson($url.'/reviewPlan',['document'=>'WO1'])->assertStatus(409);
    }

    public function test_bom_to_purchase_and_idempotent_wip_with_cent_remainder(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        $company = $this->company('Synthetic production');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $writer = $this->actor($company,'factory',true);
        $this->actingAs($writer);
        $bom = ['units'=>3,'lines'=>[['sku'=>'KIT','per_unit'=>2,
            'components'=>[['sku'=>'P','per_unit'=>2]]]]];
        $save = function ($document) use ($url,$bom) {
            $digest = $this->postJson($url.'/plan',$bom)->assertOk()->json('data.digest');
            $this->postJson($url.'/savePlan',$bom+compact('document','digest'))->assertOk();
            return compact('document');
        };
        $short = $save('WO1');
        $this->postJson($url.'/issue',$short)->assertStatus(409);
        $this->postJson($url.'/purchase',$short)->assertOk()->assertJsonPath('data.lines.0.quantity',12);
        $this->postJson($url.'/purchase',$short)->assertOk();
        $this->assertDatabaseCount('sp01_work_documents',1);
        $this->assertDatabaseCount('sp01_journal',0);
        foreach ([['R1','A',5,100],['R2','B',7,101]] as [$source,$lot,$quantity,$unit_cents]) {
            $this->postJson($url.'/receive',compact('source','lot','quantity','unit_cents')+['sku'=>'P'])->assertOk();
        }
        $work = $save('WO2');
        $this->postJson($url.'/purchase',$work)->assertStatus(409);
        $this->postJson($url.'/issue',$work+['labor_cents'=>-1])->assertStatus(422);
        $body = $work+['labor_cents'=>100,'overhead_cents'=>26];
        $this->actingAs($this->actor($company,'observer',false));
        $this->postJson($url.'/issue',$body)->assertForbidden();
        $this->actingAs($writer);
        $this->postJson($url.'/issue',$body)->assertOk()
            ->assertJsonPath('data.material_cents',1207)->assertJsonPath('data.total_cents',1333)
            ->assertJsonPath('data.base_unit_cents',444)->assertJsonPath('data.extra_cent_units',1);
        $this->postJson($url.'/issue',$body)->assertOk();
        $this->postJson($url.'/issue',$work)->assertStatus(409);
        $this->postJson($url.'/workDocument',$work)->assertOk()->assertJsonPath('data.lines.1.source','R2');
        $this->assertDatabaseCount('sp01_work_documents',2);
        $this->assertDatabaseCount('sp01_journal',4);
        $this->assertSame(0,(int)DB::table('sp01_lots')->sum('on_hand'));
        $this->assertSame(1207,(int)DB::table('sp01_journal')->where('debit','wip')->sum('amount_cents'));
    }

    public function test_production_hold_independent_release_serial_trace_and_subsequent_plan(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        $company = $this->company('Synthetic factory');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $writer = $this->actor($company,'operator',true);
        $qc = $this->actor($company,'inspector',true);
        $this->actingAs($writer);
        $this->postJson($url.'/receive',['source'=>'GR','lot'=>'P1','sku'=>'P',
            'quantity'=>6,'unit_cents'=>100])->assertOk();
        $bom = ['units'=>3,'lines'=>[['sku'=>'P','per_unit'=>2]]];
        $digest = $this->postJson($url.'/plan',$bom)->assertOk()->json('data.digest');
        $work = ['document'=>'WO5'];
        $this->postJson($url.'/savePlan',$work+$bom+compact('digest'))->assertOk();
        $this->postJson($url.'/issue',$work+['labor_cents'=>51,'overhead_cents'=>9])->assertOk();
        $start = $work+['sku'=>'BOX','partner'=>'PARTNER1','external_cents'=>100];
        $this->postJson($url.'/startOrder',$start)->assertStatus(409);
        $this->postJson($url.'/partner',['partner'=>'PARTNER1','kind'=>'subcontractor'])->assertOk();
        $this->postJson($url.'/startOrder',['external_cents'=>-1]+$start)->assertStatus(422);
        $this->postJson($url.'/startOrder',$start)->assertOk()
            ->assertJsonPath('data.total_cents',760)->assertJsonPath('data.status','started');
        $check = $work+['decision'=>'pass','reference'=>'QC2'];
        $this->postJson($url.'/inspectOrder',$check)->assertStatus(409);
        $this->actingAs($qc);
        $this->postJson($url.'/inspectOrder',$work+['decision'=>'hold','reference'=>'QC1'])
            ->assertOk()->assertJsonPath('data.status','hold');
        $finish = $work+['serials'=>['S1','S2','S3']];
        $this->postJson($url.'/finishOrder',$finish)->assertStatus(409);
        $this->postJson($url.'/inspectOrder',$check)->assertOk()->assertJsonPath('data.status','pass');
        $this->actingAs($writer);
        $this->postJson($url.'/finishOrder',$work+['serials'=>['S1','s1','S3']])->assertStatus(409);
        $this->assertDatabaseCount('sp01_serials',0);
        $this->postJson($url.'/finishOrder',$finish)->assertOk()->assertJsonPath('data.status','finished');
        $this->postJson($url.'/finishOrder',$finish)->assertOk();
        $this->assertDatabaseCount('sp01_serials',3);
        $this->getJson($url.'/reconcile')->assertOk();
        $this->assertSame(760,(int)DB::table('sp01_journal')->where('debit','wip')->sum('amount_cents'));
        $this->assertSame(760,(int)DB::table('sp01_journal')->where('credit','wip')->sum('amount_cents'));
        $this->actingAs($this->actor($company,'viewer',false));
        $this->postJson($url.'/finishOrder',$finish)->assertForbidden();
        $costs = [];
        foreach ($finish['serials'] as $serial) {
            $costs[] = $this->postJson($url.'/traceSerial',compact('serial'))->assertOk()
                ->assertJsonPath('data.materials.0.source','GR')
                ->assertJsonPath('data.partner','PARTNER1')->json('data.unit_cents');
        }
        sort($costs);
        $this->assertSame([253,253,254],$costs);
        $this->postJson($url.'/plan',['units'=>3,'lines'=>[['sku'=>'BOX','per_unit'=>1]]])
            ->assertOk()->assertJsonPath('data.complete',true)->assertJsonPath('data.cost_cents',760);
        $this->postJson($url.'/archive',$work)->assertForbidden();
        $this->actingAs($writer);
        $this->postJson($url.'/archive',$work)->assertOk();
        $this->postJson($url.'/archive',$work)->assertOk();
        $this->assertDatabaseCount('sp01_archives',1);
        $this->postJson($url.'/restoreCheck',$work)->assertOk()->assertJsonPath('data.verified',true)
            ->assertJsonPath('data.documents',3)->assertJsonPath('data.debit_cents',2120);
        $lot = $this->postJson($url.'/traceSerial',['serial'=>'s1'])->assertOk()->json('data.lot');
        $sale = ['channel'=>'pos','event_key'=>'POS5','sku'=>'BOX','lot'=>$lot,
            'serial'=>'s1','quantity'=>1,'unit_cents'=>400];
        $this->postJson($url.'/events',['event_key'=>'NOID']+array_diff_key($sale,['serial'=>true]))
            ->assertOk()->assertJsonPath('data.error_code','SERIAL_REQUIRED');
        $this->postJson($url.'/events',$sale)->assertOk()->assertJsonPath('data.margin_cents',147);
        $this->postJson($url.'/events',$sale)->assertOk()->assertJsonPath('data.cost_cents',253);
        $this->postJson($url.'/events',['event_key'=>'TWICE']+$sale)->assertOk()
            ->assertJsonPath('data.error_code','SERIAL_SOLD');
        $this->postJson($url.'/traceSerial',['serial'=>'S1'])->assertOk()
            ->assertJsonPath('data.availability','sold')->assertJsonPath('data.margin_cents',147);
        $rma = ['channel'=>'rma','event_key'=>'RET5','source_key'=>'POS5']+
            array_diff_key($sale,['lot'=>true]);
        $this->postJson($url.'/events',['serial'=>'S2','event_key'=>'BADRET']+$rma)
            ->assertOk()->assertJsonPath('data.error_code','SERIAL_MISMATCH');
        $this->postJson($url.'/events',$rma)->assertOk()->assertJsonPath('data.margin_cents',-147);
        $this->postJson($url.'/traceSerial',['serial'=>'s1'])->assertOk()
            ->assertJsonPath('data.availability','available')->assertJsonPath('data.margin_cents',0);
        $this->getJson($url.'/ledger')->assertOk()->assertJsonPath('data.debit_cents',3426)
            ->assertJsonPath('data.credit_cents',3426);
        $this->postJson($url.'/restoreCheck',$work)->assertOk()->assertJsonPath('data.credit_cents',2120);
        DB::table('sp01_archives')->where('company_id',$company->id)->update(['snapshot'=>'{}']);
        $this->postJson($url.'/restoreCheck',$work)->assertStatus(409);
        $this->actingAs($this->actor($this->company('Foreign factory'),'outsidefactory',true));
        $this->postJson($url.'/traceSerial',['serial'=>'S1'])->assertForbidden();
    }

    public function test_document_versions_gl_permissions_replay_and_recovery(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        $company = $this->company('Synthetic GL');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $writer = $this->actor($company,'accounting',true);
        $this->actingAs($writer);
        $this->postJson($url.'/postLedger')->assertForbidden();
        $role = DB::table('company_user')->where('user_id',$writer->id)->value('role_id');
        foreach (['ledger.read','ledger.post'] as $name) {
            $id = DB::table('permissions')->where('key',$name)->value('id') ?:
                DB::table('permissions')->insertGetId(['key'=>$name,'name'=>$name]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
        }
        $work = ['document'=>'BUY01'];
        $bom = ['units'=>2,'lines'=>[['sku'=>'MAT','per_unit'=>3]]];
        $digest = $this->postJson($url.'/plan',$bom)->assertOk()->json('data.digest');
        $this->postJson($url.'/savePlan',$work+$bom+compact('digest'))->assertOk();
        $this->postJson($url.'/purchase',$work)->assertOk();
        $this->postJson($url.'/partner',['partner'=>'SUP','kind'=>'supplier'])->assertOk();
        $this->postJson($url.'/purchaseOrder',$work+['partner'=>'SUP'])->assertOk();
        $this->postJson($url.'/goodsReceipt',$work+['receipt'=>'A','sku'=>'MAT','lot'=>'L1',
            'quantity'=>6,'unit_cents'=>137])->assertOk();
        $this->getJson($url.'/trialBalance')->assertOk()->assertJsonPath('data.pending',1);
        $this->postJson($url.'/postLedger')->assertOk()->assertJsonPath('data.new_pairs',1)
            ->assertJsonPath('data.debit_cents',822)->assertJsonPath('data.credit_cents',822);
        $this->postJson($url.'/postLedger')->assertOk()->assertJsonPath('data.new_pairs',0);
        $this->assertDatabaseCount('sp01_gl_lines',2);
        $this->postJson($url.'/archive',$work)->assertOk();
        $this->postJson($url.'/documents',['q'=>'buy'])->assertOk()->assertJsonPath('data.items.0.document','BUY01');
        $note = $work + ['version'=>0,'key'=>'QA1','note'=>'Preverjen prevzem'];
        $this->postJson($url.'/annotate',$note)->assertOk()->assertJsonPath('data.version',1);
        $this->postJson($url.'/annotate',$note)->assertOk()->assertJsonPath('data.version',1);
        $this->postJson($url.'/annotate',['key'=>'QA2']+$note)->assertStatus(409);
        $this->postJson($url.'/document',$work)->assertOk()->assertJsonPath('data.notes.0.note','Preverjen prevzem');
        $hash = $this->postJson($url.'/recovery')->assertOk()->assertJsonPath('data.tables',18)
            ->assertJsonPath('data.verified',true)->json('data.digest');
        $this->postJson($url.'/recovery')->assertOk()->assertJsonPath('data.digest',$hash);
        DB::table('sp01_gl_lines')->where('side','credit')->update(['amount_cents'=>821]);
        $this->getJson($url.'/trialBalance')->assertStatus(409);
        DB::table('sp01_gl_lines')->where('side','credit')->update(['amount_cents'=>822]);
        DB::table('sp01_document_notes')->update(['note'=>'Sprememba']);
        $this->postJson($url.'/document',$work)->assertStatus(409);
        $this->postJson($url.'/recovery')->assertStatus(409);
    }

    public function test_finance_cycle_month_lock_and_portable_recovery(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        $company = $this->company('Synthetic period');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $writer = $this->actor($company,'controller',true);
        $this->actingAs($writer);
        $month = ['period'=>now()->format('Y-m')];
        $this->postJson($url.'/finance',$month)->assertForbidden();
        $role = DB::table('company_user')->where('user_id',$writer->id)->value('role_id');
        foreach (['ledger.read','ledger.post','ledger.close_period'] as $name) {
            $id = DB::table('permissions')->where('key',$name)->value('id') ?:
                DB::table('permissions')->insertGetId(['key'=>$name,'name'=>$name]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
        }
        $this->postJson($url.'/finance',['period'=>'2026-13'])->assertStatus(422);
        $advance = $month+['kind'=>'advance','document'=>'ADV','net_cents'=>300,'tax_cents'=>0];
        $this->postJson($url.'/invoice',['net_cents'=>'300']+$advance)->assertStatus(422);
        $this->postJson($url.'/invoice',$advance)->assertOk();
        $sale = $month+['kind'=>'issued','document'=>'SALE','net_cents'=>1000,'tax_cents'=>220,'advance'=>'ADV'];
        $this->postJson($url.'/invoice',$sale)->assertOk()->assertJsonPath('data.due_cents',920);
        $this->postJson($url.'/invoice',$sale)->assertOk();
        $this->postJson($url.'/invoice',['document'=>'REUSE']+$sale)->assertStatus(409);
        $this->postJson($url.'/invoice',$month+['kind'=>'received','document'=>'BUY',
            'net_cents'=>400,'tax_cents'=>88])->assertOk();
        $credit = $month+['kind'=>'credit','document'=>'CN','source'=>'SALE','net_cents'=>100,'tax_cents'=>22];
        $this->postJson($url.'/invoice',$credit)->assertOk();
        $this->postJson($url.'/invoice',['document'=>'OVER','net_cents'=>1000]+$credit)->assertStatus(409);
        $report = $this->postJson($url.'/finance',$month)->assertOk()
            ->assertJsonPath('data.revenue_cents',900)->assertJsonPath('data.expense_cents',400)
            ->assertJsonPath('data.result_cents',500)->assertJsonCount(4,'data.items');
        $this->assertSame($report->json('data.debit_cents'),$report->json('data.credit_cents'));
        $receipt = ['source'=>'GR','sku'=>'P','lot'=>'P1','quantity'=>1,'unit_cents'=>101];
        $this->postJson($url.'/receive',$receipt)->assertOk();
        $this->postJson($url.'/closePeriod',$month)->assertStatus(409);
        $this->postJson($url.'/postLedger')->assertOk();
        $this->postJson($url.'/closePeriod',$month)->assertOk()->assertJsonPath('data.closed',true);
        $this->postJson($url.'/invoice',['document'=>'LOCKED']+$advance)->assertStatus(409);
        $this->postJson($url.'/receive',['source'=>'G2','lot'=>'P2']+$receipt)->assertStatus(409);
        $this->assertDatabaseCount('sp01_journal',1);
        $backup = app(\App\Application\Sp01\FullRecovery::class);
        $key = $backup::newKey();
        $blob = $backup->export($company->id,$writer->id,$key);
        $this->assertNotSame($blob,$backup->export($company->id,$writer->id,$key));
        $raw = base64_decode($blob,true);
        $raw[30] = chr(ord($raw[30]) ^ 1);
        $this->rejects(fn () => $backup->restore($company->id,$writer->id,$key,base64_encode($raw)));
        $this->rejects(fn () => $backup->restore($company->id,$writer->id,$backup::newKey(),$blob));
        $copy = (new \App\Application\Sp01\FullRecovery())->restore($company->id,$writer->id,$key,$blob);
        $this->assertTrue($copy['verified']);
        $this->assertSame(18,$copy['tables']);
        $this->postJson($url.'/recovery')->assertOk()->assertJsonPath('data.digest',$copy['digest']);
        sodium_memzero($key);
    }

    public function test_vat_statement_partial_payments_month_rollover_and_balance(): void
    {
        $this->artisan('migrate',['--path'=>'database/sp01','--force'=>true])->run();
        $company = $this->company('Synthetic settlement');
        $url = '/api/companies/'.$company->id.'/demo/sp01';
        $writer = $this->actor($company,'settlement',true);
        $this->actingAs($writer);
        $role = DB::table('company_user')->where('user_id',$writer->id)->value('role_id');
        foreach (['ledger.read','ledger.post','ledger.close_period'] as $name) {
            $id = DB::table('permissions')->where('key',$name)->value('id') ?:
                DB::table('permissions')->insertGetId(['key'=>$name,'name'=>$name]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
        }
        $m = ['period'=>'2026-03'];
        $next = ['period'=>'2026-04'];
        $sale = $m+['kind'=>'issued','document'=>'S','net_cents'=>1000,'vat_bps'=>2200];
        $this->postJson($url.'/invoice',['tax_cents'=>219]+$sale)->assertStatus(409);
        $this->postJson($url.'/invoice',$sale)->assertOk()->assertJsonPath('data.tax_cents',220);
        $this->postJson($url.'/invoice',['kind'=>'received','document'=>'B','net_cents'=>400]+$sale)
            ->assertOk()->assertJsonPath('data.tax_cents',88);
        $credit = ['kind'=>'credit','document'=>'C','source'=>'S','net_cents'=>100]+$sale;
        $this->postJson($url.'/invoice',$credit)->assertOk();
        $this->postJson($url.'/finance',$m)->assertOk()->assertJsonPath('data.tax_due_cents',110)
            ->assertJsonCount(3,'data.tax_register');
        $line = ['reference'=>'S','direction'=>'in','amount_cents'=>500];
        $bank = $m+['statement'=>'M1','lines'=>[$line,
            ['reference'=>'B','direction'=>'out','amount_cents'=>200]]];
        $this->postJson($url.'/statement',['lines'=>[$line,['reference'=>'UNKNOWN']+$line]]+$bank)
            ->assertStatus(409);
        $this->assertDatabaseCount('sp01_bank_entries',0);
        $this->postJson($url.'/statement',$bank)->assertOk()->assertJsonPath('data.receivable_cents',598)
            ->assertJsonPath('data.payable_cents',288);
        $this->postJson($url.'/statement',$bank)->assertOk();
        $this->assertDatabaseCount('sp01_bank_entries',2);
        $this->postJson($url.'/statement',['statement'=>'OVER','lines'=>[['amount_cents'=>599]+$line]]+$bank)
            ->assertStatus(409);
        $this->postJson($url.'/invoice',['document'=>'OVER','net_cents'=>500]+$credit)->assertStatus(409);
        $this->postJson($url.'/statements',$m)->assertOk()->assertJsonPath('data.assets_cents',986)
            ->assertJsonPath('data.liabilities_cents',486)->assertJsonPath('data.equity_cents',500)
            ->assertJsonPath('data.result_cents',500);
        $this->postJson($url.'/closePeriod',$m)->assertOk();
        $this->postJson($url.'/statement',['statement'=>'LOCK']+$bank)->assertStatus(409);
        $this->postJson($url.'/statement',$next+['statement'=>'APR','lines'=>[['amount_cents'=>598]+$line]])
            ->assertOk()->assertJsonPath('data.receivable_cents',0);
        $this->postJson($url.'/openItems',$m)->assertOk()->assertJsonPath('data.receivable_cents',598);
        $this->postJson($url.'/statements',$next)->assertOk()->assertJsonPath('data.prior_result_cents',500)
            ->assertJsonPath('data.result_cents',0);
        $this->postJson($url.'/invoice',$next+['document'=>'HALF','net_cents'=>25]+$sale)
            ->assertOk()->assertJsonPath('data.tax_cents',6);
        $this->postJson($url.'/recovery')->assertOk()->assertJsonPath('data.tables',18);
        $this->actingAs($this->actor($this->company('Another company'),'outsidebank',true));
        $this->postJson($url.'/openItems',$m)->assertForbidden();
    }
}
