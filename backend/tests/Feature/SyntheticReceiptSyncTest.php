<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SyntheticReceiptSyncTest extends TestCase
{
    private ?string $ackKeyFile = null;

    protected function tearDown(): void
    {
        if ($this->ackKeyFile && is_file($this->ackKeyFile)) {
            unlink($this->ackKeyFile);
        }
        parent::tearDown();
    }

    private function enableSignedWindowsAck(): string
    {
        $folder = storage_path('app/finai-next32-signing');
        if (! is_dir($folder) && ! mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw new \RuntimeException('Isolated QA signing directory not writable.');
        }
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privatePem));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);
        $this->ackKeyFile = $folder.'/qa-'.bin2hex(random_bytes(8)).'.pem';
        file_put_contents($this->ackKeyFile, $privatePem);
        chmod($this->ackKeyFile, 0600);
        config()->set('finai.synthetic_windows_ack_enabled', true);
        config()->set('finai.synthetic_windows_ack_private_key_path', $this->ackKeyFile);
        unset($privatePem);
        return $details['key'];
    }

    private function company(string $name): Company
    {
        return Company::query()->create(['name' => $name, 'active' => true]);
    }

    private function member(Company $company, string $name, bool $writer = true): User
    {
        $user = User::query()->create([
            'name' => $name,
            'email' => strtolower($name) . '@example.test',
            'password' => 'dummy-testing-only-password',
            'active' => true,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();
        $role = DB::table('roles')->insertGetId([
            'key' => 'viewer-' . $company->id . '-' . $user->id,
            'name' => 'Viewer',
            'system' => true,
        ]);
        if ($writer) {
            $permission = DB::table('permissions')->where('key', 'documents.write')->value('id');
            if (! $permission) {
                $permission = DB::table('permissions')->insertGetId([
                    'key' => 'documents.write', 'name' => 'Synthetic documents write',
                ]);
            }
            DB::table('permission_role')->insert([
                'role_id' => $role, 'permission_id' => $permission,
            ]);
        }
        $user->companies()->attach($company->id, [
            'role_id' => $role,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        return $user;
    }

    private function uri(Company $company, string $document = 'SYNTH-DOB-2026-0048'): string
    {
        return '/api/companies/' . $company->id . '/demo/sync-receipts/' . $document;
    }

    private function payload(int $companyId = 1, string $document = 'SYNTH-DOB-2026-0048',
        int $version = 0, string $id = '1069a8cb-93c6-4a6f-8a8c-5fb138f7a801'): array
    {
        return [
            'client_event_id' => $id,
            'expected_version' => $version,
            'envelope' => [
                'format' => 'finai-mobile-synthetic-vault-v1',
                'companyId' => $companyId,
                'documentId' => $document,
                'version' => 1,
                'iterations' => 250000,
                'salt' => 'AQIDBAUGBwgJCgsMDQ4PEA==',
                'iv' => 'AQIDBAUGBwgJCgsM',
                'ciphertext' => base64_encode(str_repeat('encrypted-test', 16)),
            ],
        ];
    }

    public function test_reviewed_mobile_event_requires_licensed_chain_and_links_once(): void
    {
        $this->exerciseFieldLink(false);
    }

    public function test_reviewed_mixed_units_preserve_line_identity(): void
    {
        $this->exerciseFieldLink(true);
    }

    private function exerciseFieldLink(bool $mixed): void
    {
        foreach ([
            '2026_11_01_000002_create_accounting_core_tables.php',
            '2026_11_02_000003_create_partners_tables.php',
            '2026_11_02_000004_create_incoming_invoice_tables.php',
            '2026_11_02_000006_create_issued_invoice_tables.php',
            '2026_11_03_000010_create_document_delivery_tables.php',
            '2026_11_03_000011_create_catalog_tables.php',
            '2026_11_03_000012_create_crm_tables.php',
            '2026_11_03_000013_create_quote_tables.php',
            '2026_11_03_000014_create_sales_order_tables.php',
            '2026_11_03_000015_create_procurement_tables.php',
            '2026_12_01_000027_create_company_document_approval_policies.php',
        ] as $migration) {
            $this->artisan('migrate',['--path'=>'database/migrations/'.$migration,'--force'=>true])->run();
        }
        config(['sanctum.stateful'=>['localhost']]);
        $this->withHeader('Origin','http://localhost');
        config()->set('finai.synthetic_receipt_sync_enabled',true);
        config()->set('finai.synthetic_commercial_chain_enabled',true);
        config()->set('finai.synthetic_field_licenses',['B04','B11','B05','D03']);
        if (!$mixed) $this->company('Synthetic mixed units');
        $doc=$mixed?'SYNTH-DOB-2026-0048':'SYNTH-DOB-2026-B001';
        $a=$this->company('Synthetic field B');
        $user=$this->member($a,'FieldOperator');
        $c=(int)$a->id;$u=(int)$user->id;
        $uri=$this->uri($a,$doc);$link=$uri.'/delivery';
        $settings="/api/companies/$c/demo/field-modules";
        $this->actingAs($user,'web')->withSession(['active_company_id'=>$c]);
        $this->postJson($uri,$this->payload($c,$doc))->assertOk();
        $this->getJson($link)->assertForbidden();
        $this->getJson($settings)->assertForbidden();
        $role=DB::table('company_user')->where('company_id',$c)->where('user_id',$u)->value('role_id');
        $grant=function(string $key) use ($role): void {
            $id=DB::table('permissions')->where('key',$key)->value('id')
                ?: DB::table('permissions')->insertGetId(['key'=>$key,'name'=>'Synthetic '.$key]);
            DB::table('permission_role')->insert(['role_id'=>$role,'permission_id'=>$id]);
        };
        $grant('settings.manage');
        $this->getJson($settings)->assertForbidden();
        $user->forceFill(['two_factor_confirmed_at'=>now()])->save();
        $this->postJson($settings,['enabled'=>['D03'],'version'=>0])->assertStatus(409);
        $this->postJson($settings,['enabled'=>['S11'],'version'=>0])->assertForbidden();
        $enabled=['B04','B11','B05','D03'];
        $this->postJson($settings,['enabled'=>$enabled,'version'=>0])->assertOk()->assertJsonPath('data.version',1);
        $this->postJson($settings,['enabled'=>[],'version'=>0])->assertStatus(409);
        $this->getJson($link)->assertForbidden();
        foreach (['orders.write','orders.read','orders.approve','quotes.read','quotes.write','quotes.approve'] as $key) $grant($key);
        $this->getJson($link)->assertStatus(409);
        $partner=DB::table('partners')->insertGetId(['company_id'=>$c,'name'=>'Synthetic issued invoice partner']);
        $chain=app(\App\Application\Documents\SyntheticCommercialDocumentChain::class);
        $date='2026-12-01';
        $draft=$chain->createDraft($c,$u,'quote',$partner,$mixed?'20261001':'20262001',$date,$date,$mixed?[
            ['quantity'=>2,'unitCents'=>1100,'taxPermille'=>220],
            ['quantity'=>5,'unitCents'=>333,'taxPermille'=>95,'unit'=>'m²'],
        ]:[
            ['quantity'=>1,'unitCents'=>1100,'taxPermille'=>220],
        ]);
        foreach (['quote','sales_order','delivery_note'] as $kind) {
            if ($kind!=='quote') $draft=$chain->deriveDraft($c,$u,$kind,$draft['documentId'],$date);
            if ($draft['requiresApproval']) $chain->approve($c,$u,$kind,$draft['documentId'],$draft['snapshot']);
            $chain->release($c,$u,$kind,$draft['documentId'],$draft['snapshot']);
            if ($kind==='quote') $chain->simulateCustomerAcceptance($c,$u,$draft['documentId']);
        }
        $review=$this->getJson($link)->assertOk()->assertJsonPath('data.review_only',true)
            ->assertJsonPath('data.delivery_id',$draft['documentId'])->json('data');
        $body=array_intersect_key($review,array_flip(['company_id','document_id','version','client_event_id',
            'payload_sha256','delivery_id','delivery_number','source_fingerprint','quantities','units']));
        $this->postJson($link,$body)->assertStatus(422);
        $body['confirmed']=true;
        if ($mixed) {
            $this->assertSame(['kos','m²'],$body['units']);
            $this->postJson($link,['units'=>['m²','kos']]+$body)->assertStatus(409);
        }
        foreach (['quantities'=>[5,2],'version'=>2,'payload_sha256'=>str_repeat('a',64),'delivery_id'=>999,
            'source_fingerprint'=>str_repeat('0',64)] as $key=>$value)
            $this->postJson($link,[$key=>$value]+$body)->assertStatus(409);
        $this->withSession(['active_company_id'=>99])->postJson($link,$body)->assertForbidden();
        $this->withSession(['active_company_id'=>$c])->postJson($link,$body)->assertOk()
            ->assertJsonPath('data.already_linked',false)->assertJsonPath('data.posted',false);
        $this->postJson($link,$body)->assertOk()->assertJsonPath('data.already_linked',true);
        if (!$mixed) {
            config(['finai.synthetic_issued_invoice_policy_enabled'=>true]);
            $grant('invoices.write');
            $grant('invoices.approve');
            DB::table('invoice_sequences')->insert(['company_id'=>$c,'key'=>'sales_invoice',
                'year'=>2026,'prefix'=>'SYN-OUT-','next_number'=>1,'padding'=>4]);
            $service=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class);
            $bill=$service->createFromDelivery($c,$u,$draft['documentId'],'SYN-OUT-41',$date,'2026-12-30');
            $id=$bill['invoiceId'];
            if ($bill['requiresApproval']) $service->approve($c,$id,$u,$bill['snapshot']);
            $service->issue($c,$id,$u,$bill['snapshot']);
            $journalUrl=$uri.'/invoices/'.$id.'/journal';
            $this->getJson($journalUrl)->assertStatus(409);
            $grant('invoices.read');
            $grant('ledger.post');
            $this->getJson($journalUrl)->assertForbidden();
            $checker=$this->member($a,'IndependentReviewer',false);
            $checker->forceFill(['two_factor_confirmed_at'=>now()])->save();
            $checkerRole=DB::table('company_user')->where('company_id',$c)->where('user_id',$checker->id)->value('role_id');
            foreach (['invoices.read','ledger.post'] as $permission) {
                $pid=DB::table('permissions')->where('key',$permission)->value('id')
                    ?:DB::table('permissions')->insertGetId(['key'=>$permission,'name'=>'QA '.$permission]);
                DB::table('permission_role')->insert(['role_id'=>$checkerRole,'permission_id'=>$pid]);
            }
            $this->flushSession();
            $this->actingAs($checker,'web')->withSession(['active_company_id'=>$c]);
            $this->getJson($journalUrl)->assertStatus(409);
            $year=DB::table('fiscal_years')->insertGetId(['company_id'=>$c,'year'=>2026,'status'=>'open',
                'starts_on'=>'2026-01-01','ends_on'=>'2026-12-31']);
            $period=DB::table('accounting_periods')->insertGetId(['fiscal_year_id'=>$year,'period_no'=>12,
                'status'=>'open','starts_on'=>$date,'ends_on'=>'2026-12-31']);
            foreach (['9104','9105','9106'] as $code)
                DB::table('accounts')->insert(['company_id'=>$c,'code'=>$code,'name'=>'Synthetic account '.$code,
                    'type'=>'synthetic','active'=>true,'postable'=>true]);
            $snapshot=$this->getJson($journalUrl)->assertOk()->assertJsonPath('data.posted',false)->json('data.review.snapshot');
            $confirm=['snapshot'=>$snapshot,'confirmed'=>true];
            $this->postJson($journalUrl,['snapshot'=>$snapshot])->assertStatus(422);
            $this->postJson($journalUrl,['snapshot'=>str_repeat('0',64)]+$confirm)->assertStatus(409);
            DB::table('accounting_periods')->where('id',$period)->update(['status'=>'closed']);
            $this->postJson($journalUrl,$confirm)->assertStatus(409);
            $this->assertDatabaseCount('journals',0);
            $this->assertDatabaseCount('open_items',0);
            DB::table('accounting_periods')->where('id',$period)->update(['status'=>'open']);
            $jid=$this->postJson($journalUrl,$confirm)->assertOk()->assertJsonPath('data.posted',true)->json('data.journal');
            $this->postJson($journalUrl,$confirm)->assertStatus(409);
            $this->assertDatabaseCount('journals',1);
            $this->assertDatabaseHas('journals',['id'=>$jid,'company_id'=>$c,'status'=>'posted','posted_by'=>$checker->id]);
            $this->assertDatabaseHas('issued_invoices',['id'=>$id,'journal_id'=>$jid]);
            $this->assertDatabaseCount('open_items',1);
            $this->assertDatabaseHas('open_items',['company_id'=>$c,'open_amount'=>13.42,'status'=>'open']);
            $this->assertDatabaseHas('journal_entries',['journal_id'=>$jid,'line_no'=>1,'debit'=>13.42]);
            $this->assertDatabaseHas('journal_entries',['journal_id'=>$jid,'line_no'=>2,'credit'=>11]);
            $this->assertDatabaseHas('journal_entries',['journal_id'=>$jid,'line_no'=>3,'credit'=>2.42]);
            $this->assertDatabaseHas('audit_logs',['event_type'=>'synthetic_receipt.invoice_posted','actor_user_id'=>$checker->id]);
            $this->flushSession();
            $this->actingAs($user,'web')->withSession(['active_company_id'=>$c]);
        }
        $this->postJson($uri,$this->payload($c,$doc,1,'1069a8cb-93c6-4a6f-8a8c-5fb138f7a802'))->assertOk();
        $this->postJson($link,$body)->assertStatus(409);
        $this->postJson($settings,['enabled'=>[],'version'=>1])->assertOk();
        $this->getJson($link)->assertForbidden();
        $this->assertSame(1,DB::table('audit_logs')->where('event_type','synthetic_receipt.delivery_linked')->count());
        $this->assertDatabaseCount('delivery_notes',1);
    }

    public function test_fail_closed_when_disabled_and_when_not_authenticated(): void
    {
        $a = $this->company('A');
        $this->postJson($this->uri($a), $this->payload($a->id))->assertUnauthorized();
        $user = $this->member($a, 'Alice');
        $this->actingAs($user);
        $this->postJson($this->uri($a), $this->payload($a->id))->assertNotFound();
        $this->getJson($this->uri($a))->assertNotFound();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
    }

    public function test_accepts_one_encrypted_synthetic_event_and_exact_replay_is_idempotent(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $this->actingAs($this->member($a, 'Alice'));
        $uri = $this->uri($a);
        $input = $this->payload($a->id);

        $this->getJson($uri)->assertOk()
            ->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.real_sync_enabled', false);
        $this->postJson($uri, $input)->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.client_event_id', $input['client_event_id'])
            ->assertJsonPath('data.expected_version', 0)
            ->assertJsonPath('data.payload_sha256', hash('sha256', json_encode(
                $input['envelope'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            )))
            ->assertJsonPath('data.already_received', false)
            ->assertJsonPath('data.business_document_created', false);
        $this->postJson($uri, $input)->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.client_event_id', $input['client_event_id'])
            ->assertJsonPath('data.expected_version', 0)
            ->assertJsonPath('data.already_received', true);
        $wrongBase = $input;
        $wrongBase['expected_version'] = 1;
        $this->postJson($uri, $wrongBase)->assertStatus(409);
        $this->getJson($uri)->assertOk()->assertJsonPath('data.version', 1);

        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $row = DB::table('synthetic_receipt_sync_events')->first();
        $this->assertStringNotContainsString($input['envelope']['ciphertext'],
            $row->encrypted_envelope);
        $this->assertSame($input['envelope'],
            json_decode(Crypt::decryptString($row->encrypted_envelope), true));
    }

    public function test_conflict_is_rejected_and_never_overwrites_a_previous_envelope(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $this->actingAs($this->member($a, 'Alice'));
        $uri = $this->uri($a);
        $first = $this->payload($a->id);
        $this->postJson($uri, $first)->assertOk();
        $altered = $first;
        $altered['envelope']['ciphertext'] = base64_encode(str_repeat('different', 32));
        $this->postJson($uri, $altered)->assertStatus(409);
        $altered['client_event_id'] = '1069a8cb-93c6-4a6f-8a8c-5fb138f7a802';
        $this->postJson($uri, $altered)->assertStatus(409);
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $altered['expected_version'] = 1;
        $this->postJson($uri, $altered)->assertOk()
            ->assertJsonPath('data.version', 2);
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 2);
    }

    public function test_company_and_user_isolation_and_invalid_payload(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $b = $this->company('B');
        $alice = $this->member($a, 'Alice');
        $bob = $this->member($b, 'Bob');

        $this->actingAs($alice);
        $this->postJson($this->uri($a), $this->payload($a->id))->assertOk();
        $this->getJson($this->uri($b, 'SYNTH-DOB-2026-B001'))->assertForbidden();
        $this->postJson($this->uri($b, 'SYNTH-DOB-2026-B001'),
            $this->payload($b->id, 'SYNTH-DOB-2026-B001'))->assertForbidden();
        $this->postJson($this->uri($a), $this->payload($b->id))->assertUnprocessable();

        $this->actingAs($bob);
        $this->getJson($this->uri($a))->assertForbidden();
        $this->getJson($this->uri($b, 'SYNTH-DOB-2026-B001'))->assertOk()
            ->assertJsonPath('data.version', 0);
        $this->postJson($this->uri($b, 'SYNTH-DOB-2026-B001'),
            $this->payload($b->id, 'SYNTH-DOB-2026-B001'))->assertOk();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 2);
    }

    public function test_second_device_can_read_only_latest_client_encrypted_envelope_without_plaintext(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $b = $this->company('B');
        $alice = $this->member($a, 'Alice');
        $bob = $this->member($a, 'Bob');
        $other = $this->member($b, 'Charlie');
        $url = $this->uri($a) . '/latest';

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($alice);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.envelope', null)
            ->assertJsonMissingPath('data.encrypted_envelope');

        $first = $this->payload($a->id);
        $this->postJson($this->uri($a), $first)->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.envelope', $first['envelope'])
            ->assertJsonMissingPath('data.encrypted_envelope');

        $second = $first;
        $second['client_event_id'] = '1069a8cb-93c6-4a6f-8a8c-5fb138f7a803';
        $second['expected_version'] = 1;
        $second['envelope']['ciphertext'] = base64_encode(str_repeat('new-version', 32));
        $this->postJson($this->uri($a), $second)->assertOk();
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.envelope', $second['envelope']);

        $this->actingAs($bob);
        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.envelope', null);

        $this->actingAs($other);
        $this->getJson($url)->assertForbidden();

        $this->actingAs($alice);
        $this->getJson($this->uri($b, 'SYNTH-DOB-2026-B001') . '/latest')
            ->assertForbidden();
        $this->getJson($this->uri($a, 'REAL-DOC-1') . '/latest')
            ->assertNotFound();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 2);
    }

    public function test_unknown_document_bad_envelope_and_suspended_member_are_rejected(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $alice = $this->member($a, 'Alice');
        $this->actingAs($alice);
        $uri = $this->uri($a);
        $this->getJson($this->uri($a, 'REAL-DOC-0001'))->assertNotFound();
        foreach ([
            ['client_event_id' => 'not-a-uuid'],
            ['envelope' => ['ciphertext' => 'bad']],
            ['envelope' => [...$this->payload($a->id)['envelope'], 'extra' => 'secret']],
            ['expected_version' => -1],
        ] as $bad) {
            $this->postJson($uri, [...$this->payload($a->id), ...$bad])
                ->assertUnprocessable();
        }
        DB::table('company_user')->where('company_id', $a->id)
            ->where('user_id', $alice->id)->update(['status' => 'suspended']);
        $this->postJson($uri, $this->payload($a->id))->assertForbidden();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
    }

    public function test_verified_member_without_documents_write_can_only_read_own_synthetic_sync(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $company = $this->company('A');
        $reader = $this->member($company, 'Reader', writer: false);
        $writer = $this->member($company, 'Writer');
        $url = $this->uri($company);

        $this->actingAs($reader);
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 0);
        $this->getJson($url.'/latest')->assertOk()
            ->assertJsonPath('data.envelope', null);
        $this->postJson($url, $this->payload($company->id))->assertForbidden();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
        $this->assertDatabaseCount('audit_logs', 0);

        $this->actingAs($writer);
        $this->postJson($url, $this->payload($company->id))->assertOk()
            ->assertJsonPath('data.demo_only', true);
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);

        // A different member of the same company cannot fetch the writer's
        // private client-encrypted event by guessing the company or document.
        $this->actingAs($reader);
        $this->getJson($url.'/latest')->assertOk()
            ->assertJsonPath('data.envelope', null);
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 0);
    }

    public function test_documents_write_revocation_is_checked_on_each_upload_and_failed_write_is_not_audited(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $company = $this->company('A');
        $writer = $this->member($company, 'Writer');
        $this->actingAs($writer);
        $url = $this->uri($company);
        $this->postJson($url, $this->payload($company->id))->assertOk();
        $this->assertDatabaseCount('audit_logs', 1);

        $role = DB::table('company_user')->where('user_id', $writer->id)
            ->where('company_id', $company->id)->value('role_id');
        DB::table('permission_role')->where('role_id', $role)->delete();
        $this->postJson($url, $this->payload($company->id, version: 1,
            id: '1069a8cb-93c6-4a6f-8a8c-5fb138f7a802'))->assertForbidden();
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 1);
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_unverified_and_suspended_member_are_denied_for_synthetic_sync(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $company = $this->company('A');
        $writer = $this->member($company, 'Writer');
        $this->actingAs($writer);
        $url = $this->uri($company);

        $writer->forceFill(['email_verified_at' => null])->save();
        $this->postJson($url, $this->payload($company->id))->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $writer->forceFill(['email_verified_at' => now()])->save();

        DB::table('company_user')->where('user_id', $writer->id)
            ->where('company_id', $company->id)->update(['status' => 'suspended']);
        $this->postJson($url, $this->payload($company->id))->assertForbidden();
        $this->getJson($url)->assertForbidden();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_prod_environment_always_disables_synthetic_upload_even_with_feature_flag(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $company = $this->company('A');
        $writer = $this->member($company, 'Writer');
        $this->actingAs($writer);
        app()->instance('env', 'production');
        $url = $this->uri($company);
        $this->postJson($url, $this->payload($company->id))->assertNotFound();
        $this->getJson($url)->assertNotFound();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
    }


    public function test_windows_client_encrypted_synthetic_outbox_contract_reuses_authenticated_receipt_sync(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $publicKey = $this->enableSignedWindowsAck();
        $a = $this->company('A');
        $b = $this->company('B');
        $alice = $this->member($a, 'Alice');
        $bob = $this->member($b, 'Bob');
        $url = $this->uri($a);
        $payload = $this->payload($a->id);
        $payload['envelope']['format'] = 'finai-windows-synthetic-outbox-v1';
        // Opaque AES-GCM ciphertext, not a claim the server can decrypt it.
        $payload['envelope']['ciphertext'] = base64_encode(
            random_bytes(90)); // schema-only fixture; Windows crypto tested separately

        $this->postJson($url, $payload)->assertUnauthorized();
        $this->actingAs($alice);
        $response = $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.business_document_created', false)
            ->assertJsonPath('data.real_sync_enabled', false)
            ->assertJsonPath('data.signed_windows_ack.clientEventId',
                $payload['client_event_id'])
            ->assertJsonPath('data.signed_windows_ack.companyId', $a->id)
            ->assertJsonPath('data.signed_windows_ack.expectedVersion', 0)
            ->assertJsonPath('data.signed_windows_ack.version', 1)
            ->assertJsonPath('data.signed_windows_ack.realSyncEnabled', false);
        $signed = $response->json('data.signed_windows_ack');
        $this->assertSame(hash('sha256', base64_decode(
            $payload['envelope']['ciphertext'])), $signed['ciphertextSha256']);
        $this->assertSame(1, openssl_verify(
            \App\Application\Documents\SyntheticWindowsAckSigner::canonical($signed),
            base64_decode($signed['signature']), $publicKey, OPENSSL_ALGO_SHA256
        ));
        $this->assertSame(
            hash('sha256', base64_decode(preg_replace(
                '/-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----|\s+/',
                '', $publicKey
            ))),
            $signed['keyFingerprint']
        );

        $same = $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('data.already_received', true);
        $this->assertSame($signed, $same->json('data.signed_windows_ack'));
        $wrongVersionReplay = $payload;
        $wrongVersionReplay['expected_version'] = 1;
        $this->postJson($url, $wrongVersionReplay)->assertStatus(409);

        $changed = $payload;
        $changed['envelope']['ciphertext'] = base64_encode(random_bytes(90));
        $this->postJson($url, $changed)->assertStatus(409);
        $changed['client_event_id'] = '1069a8cb-93c6-4a6f-8a8c-5fb138f7a802';
        $this->postJson($url, $changed)->assertStatus(409);
        $changed['expected_version'] = 1;
        $this->postJson($url, $changed)->assertOk()
            ->assertJsonPath('data.version', 2);

        $this->getJson($url.'/latest')->assertOk()
            ->assertJsonPath('data.envelope.format', 'finai-windows-synthetic-outbox-v1');
        $this->actingAs($bob);
        $this->getJson($url)->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();

        $this->actingAs($alice);
        $invalid = $payload;
        $invalid['envelope']['format'] = 'finai-windows-synthetic-outbox-v0';
        $this->postJson($url, $invalid)->assertUnprocessable();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 2);
        $this->assertDatabaseCount('audit_logs', 2);
    }

    public function test_windows_ack_requires_local_signing_key_but_mobile_is_unaffected(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $company = $this->company('A');
        $actor = $this->member($company, 'Alice');
        $this->actingAs($actor);
        $uri = $this->uri($company);
        $payload = $this->payload($company->id);
        $payload['envelope']['format'] = 'finai-windows-synthetic-outbox-v1';

        $this->postJson($uri, $payload)->assertNotFound();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
        config()->set('finai.synthetic_windows_ack_enabled', true);
        $this->postJson($uri, $payload)->assertNotFound(); // no private key
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);

        $public = $this->enableSignedWindowsAck();
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $public);
        app()->instance('env', 'production');
        $this->postJson($uri, $payload)->assertNotFound();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
        app()->instance('env', 'testing');
        $this->postJson($uri, $payload)->assertOk();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);

        $mobile = $this->payload($company->id, version: 1,
            id: '1069a8cb-93c6-4a6f-8a8c-5fb138f7a802');
        config()->set('finai.synthetic_windows_ack_enabled', false);
        $this->postJson($uri, $mobile)->assertOk()
            ->assertJsonMissingPath('data.signed_windows_ack');
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 2);
        $this->assertDatabaseCount('audit_logs', 2);
    }
    public function test_strict_envelope_values_and_event_shape_fail_before_persistence(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $actor = $this->member($a, 'Strict');
        $this->actingAs($actor);
        $url = $this->uri($a);
        $payload = $this->payload($a->id);
        foreach ([
            ['companyId' => (string)$a->id],
            ['version' => '1'],
            ['iterations' => '250000'],
            // Same encoded length but decodes to 18 instead of 16 bytes.
            ['salt' => 'AQIDBAUGBwgJCgsMDQ4PEAAA'],
            // Invalid canonical padding bits decode to same bytes as original.
            ['salt' => 'AQIDBAUGBwgJCgsMDQ4PEB=='],
            ['iv' => 'AQIDBAUGBwgJAAAA='],
            ['ciphertext' => str_repeat('A', 62).'B='],
        ] as $bad) {
            $input = $payload;
            $input['envelope'] = array_replace($payload['envelope'], $bad);
            $this->postJson($url, $input)->assertUnprocessable();
        }
        $this->postJson($url, [...$payload, 'expected_version' => '0'])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'client_event_id' => strtoupper($payload['client_event_id'])])
            ->assertUnprocessable();
        $this->postJson($url, [...$payload, 'extra' => 'ignored?'])->assertUnprocessable();
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
        $this->assertDatabaseCount('audit_logs', 0);
        $this->postJson($url, $payload)->assertOk();
    }

    public function test_corrupt_storage_is_not_acknowledged_replayed_or_restored(): void
    {
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $this->actingAs($this->member($a, 'Restore'));
        $url = $this->uri($a);
        $payload = $this->payload($a->id);
        $this->postJson($url, $payload)->assertOk();
        $table = DB::table('synthetic_receipt_sync_events');
        $original = $table->first();
        $second = $this->payload($a->id, version: 1,
            id: '1069a8cb-93c6-4a6f-8a8c-5fb138f7a802');
        // Authenticated Laravel ciphertext rejected if it cannot be decrypted.
        $table->where('id', $original->id)->update(['encrypted_envelope' => 'corrupt']);
        $this->getJson($url)->assertStatus(409);
        $this->getJson($url.'/latest')->assertStatus(409);
        $this->postJson($url, $payload)->assertStatus(409);
        $this->postJson($url, $second)->assertStatus(409);

        // A valid encrypted object with a different digest cannot be restored.
        $different = $payload['envelope'];
        $different['ciphertext'] = base64_encode(str_repeat('different', 32));
        $table->where('id', $original->id)->update([
            'encrypted_envelope' => Crypt::encryptString(json_encode($different, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        ]);
        $this->getJson($url.'/latest')->assertStatus(409);
        $this->postJson($url, $payload)->assertStatus(409);

        // Even a valid MAC and recomputed digest cannot satisfy another tenant.
        $different['companyId'] = 2;
        $raw = json_encode($different, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $table->where('id', $original->id)->update([
            'encrypted_envelope' => Crypt::encryptString($raw),
            'payload_sha256' => hash('sha256', $raw),
        ]);
        $this->getJson($url.'/latest')->assertStatus(409);
        $this->postJson($url, $second)->assertStatus(409);
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);
        $this->assertDatabaseCount('audit_logs', 1);

        $table->where('id', $original->id)->update([
            'encrypted_envelope' => $original->encrypted_envelope,
            'payload_sha256' => $original->payload_sha256,
        ]);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.already_received', true);
        $this->postJson($url, $second)->assertOk()->assertJsonPath('data.version', 2);
    }

    public function test_failed_audit_insert_rolls_back_receipt_in_sqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('SQLite-specific transaction failure injection.');
        }
        config()->set('finai.synthetic_receipt_sync_enabled', true);
        $a = $this->company('A');
        $this->actingAs($this->member($a, 'Audit'));
        $url = $this->uri($a);
        $payload = $this->payload($a->id);
        DB::unprepared("CREATE TRIGGER cycle7_sync_audit_failure BEFORE INSERT ON audit_logs
            WHEN NEW.event_type = 'synthetic_receipt.encrypted_envelope_received'
            BEGIN SELECT RAISE(ABORT, 'synthetic audit failure'); END");
        try {
            $this->postJson($url, $payload)->assertStatus(500);
            $this->assertDatabaseCount('synthetic_receipt_sync_events', 0);
            $this->assertDatabaseCount('audit_logs', 0);
        } finally {
            DB::unprepared('DROP TRIGGER cycle7_sync_audit_failure');
        }
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.version', 1);
        $this->assertDatabaseCount('synthetic_receipt_sync_events', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }
}
