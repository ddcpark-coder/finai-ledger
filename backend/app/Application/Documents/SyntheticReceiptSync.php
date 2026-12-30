<?php

namespace App\Application\Documents;

use App\Application\Integrations\CompanyWorkflowAccess;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class SyntheticReceiptSync
{
    private const DOCUMENTS = [
        1 => 'SYNTH-DOB-2026-0048',
        2 => 'SYNTH-DOB-2026-B001',
        3 => 'SYNTH-DOB-2026-C001',
    ];

    private function authorize(int $userId, int $companyId, string $documentId,
        bool $write = false): void
    {
        abort_unless(app()->environment(['local', 'testing'])
            && config('finai.synthetic_receipt_sync_enabled', false), 404);
        abort_unless(isset(self::DOCUMENTS[$companyId])
            && self::DOCUMENTS[$companyId] === $documentId, 404);
        $user = User::findOrFail($userId);
        abort_unless(Gate::forUser($user)->allows('company.access', $companyId), 403);
        if ($write) {
            // Membership alone permits viewing the user's own demo envelope;
            // uploading requires separate, ACTIVE tenant-scoped documents.write.
            try {
                CompanyWorkflowAccess::requirePermission(
                    $companyId, $userId, 'documents.write');
            } catch (\DomainException) {
                abort(403, 'Document write permission required.');
            }
        }
    }

    /**
     * The server can validate only the opaque client envelope's shape, not its
     * AES-GCM authentication tag (the password remains exclusively local).
     * Keep the original JSON field order for existing client digest contracts.
     */
    private static function validateEnvelope(array $envelope, int $companyId,
        string $documentId, int $status = 422): void
    {
        $keys = array_keys($envelope);
        sort($keys);
        abort_unless($keys === ['ciphertext', 'companyId', 'documentId', 'format',
            'iterations', 'iv', 'salt', 'version']
            && in_array($envelope['format'], [
                'finai-mobile-synthetic-vault-v1',
                'finai-windows-synthetic-outbox-v1',
            ], true)
            && $envelope['companyId'] === $companyId
            && $envelope['documentId'] === $documentId
            && $envelope['version'] === 1
            && $envelope['iterations'] === 250000,
            $status, 'Invalid synthetic sync envelope.');

        foreach (['salt' => [16,16,24], 'iv' => [12,12,16],
            'ciphertext' => [32,165000,220000]] as $field => [$min,$max,$encodedMax]) {
            $value = $envelope[$field];
            abort_unless(is_string($value) && strlen($value) <= $encodedMax, $status,
                'Invalid synthetic sync envelope.');
            $raw = base64_decode($value, true);
            abort_unless($raw !== false && strlen($raw) >= $min
                && strlen($raw) <= $max && base64_encode($raw) === $value,
                $status, 'Invalid synthetic sync envelope.');
        }
    }

    /**
     * Recover only authenticated Laravel ciphertext matching its immutable
     * document, tenant, user, revision and digest. A corrupt row never
     * acknowledges a retry and is never returned to a PWA or used for linking.
     */
    private static function restoreEnvelope(object $row, int $userId,
        int $companyId, string $documentId): array
    {
        abort_unless((int)$row->company_id === $companyId
            && (int)$row->user_id === $userId
            && $row->document_id === $documentId
            && is_string($row->client_event_id)
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $row->client_event_id)
            && (int)$row->version >= 1 && (int)$row->version <= 2147483647
            && is_string($row->encrypted_envelope)
            && strlen($row->encrypted_envelope) <= 600000
            && is_string($row->payload_sha256)
            && preg_match('/\A[0-9a-f]{64}\z/D', $row->payload_sha256),
            409, 'Stored synthetic receipt integrity check failed.');
        try {
            $raw = Crypt::decryptString($row->encrypted_envelope);
            $envelope = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException | \JsonException) {
            abort(409, 'Stored synthetic receipt integrity check failed.');
        }
        abort_unless(strlen($raw) <= 260000 && is_array($envelope)
            && hash_equals($row->payload_sha256, hash('sha256', $raw)),
            409, 'Stored synthetic receipt integrity check failed.');
        self::validateEnvelope($envelope, $companyId, $documentId, 409);
        return $envelope;
    }

    // Only the unit-compatible fixed QA references may be linked. Never infer identity
    // from quantities alone. A storage ACK cannot invoke this action.
    private const SAMPLES = [
        1 => ['SYN-Q-20261001', [2,5]],
        2 => ['SYN-Q-20262001', [1]],
        3 => ['SYN-Q-20263001', [2]],
    ];

    public function reviewedDelivery(int $actor, int $company, string $document, ?array $input): array
    {
        return DB::transaction(function () use ($actor,$company,$document,$input) {
            $this->authorize($actor,$company,$document,write:true);
            abort_unless(config('finai.synthetic_commercial_chain_enabled',false),404);
            abort_unless(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first(),403);
            app(\App\Application\Modules\SyntheticFieldModules::class)->requireDelivery($company);
            try {
                foreach (['orders.read','orders.write','documents.write'] as $permission)
                    CompanyWorkflowAccess::requirePermission($company,$actor,$permission);
            } catch (\DomainException) { abort(403); }
            abort_unless(isset(self::SAMPLES[$company]),409);
            [$reference,$quantities] = self::SAMPLES[$company];
            $ids = DB::table('delivery_notes as d')
                ->join('sales_orders as s','s.id','=','d.sales_order_id')
                ->join('quotes as q','q.id','=','s.quote_id')
                ->where('d.company_id',$company)->where('s.company_id',$company)->where('q.company_id',$company)
                ->where('q.number',$reference)->where('d.status','synthetic_released')->limit(2)->pluck('d.id');
            abort_unless(count($ids)===1,409);
            $delivery=(int)$ids[0];
            try {
                $note=app(SyntheticCommercialDocumentChain::class)->screenEvidence($company,$actor,$delivery)['document'];
            } catch (\DomainException) { abort(409); }
            $units=$company===1?['kos','m²']:array_fill(0,count($quantities),'kos');
            abort_unless($note['quantities']===$quantities &&
                ($note['units']??array_fill(0,count($quantities),'kos'))===$units,409);
            $row=DB::table('synthetic_receipt_sync_events')->where('company_id',$company)
                ->where('user_id',$actor)->where('document_id',$document)->orderByDesc('version')->lockForUpdate()->first();
            abort_unless($row,409);
            $sealed=self::restoreEnvelope($row,$actor,$company,$document);
            abort_unless($sealed['format']==='finai-mobile-synthetic-vault-v1',409);
            $binding=['company_id'=>$company,'document_id'=>$document,'client_event_id'=>$row->client_event_id,
                'version'=>(int)$row->version,'payload_sha256'=>$row->payload_sha256,'delivery_id'=>$delivery,
                'delivery_number'=>$note['number'],'source_fingerprint'=>$note['sourceFingerprint'],'quantities'=>$quantities];
            if ($company===1) $binding['units']=$units;
            $flags=['demo_only'=>true,'real_sync_enabled'=>false,'posted'=>false,'qualified'=>false];
            if ($input===null) return $binding+$flags+['review_only'=>true];
            abort_unless(($input['confirmed']??null)===true && count($input)===count($binding)+1,422);
            foreach ($binding as $field=>$value) abort_unless(($input[$field]??null)===$value,409);
            $event='synthetic_receipt.delivery_linked';
            $links=DB::table('audit_logs')->where('company_id',$company)->where('event_type',$event)
                ->where('entity_type','delivery_note')->where(function ($q) use ($delivery,$document) {
                    $q->where('entity_id',(string)$delivery)->orWhere('metadata->document_id',$document);
                })->limit(2)->get();
            if ($links->isNotEmpty()) {
                $prior=$links->first();
                abort_unless(count($links)===1 && (int)$prior->actor_user_id===$actor && (int)$prior->entity_id===$delivery,409);
                $previous=json_decode($prior->metadata,true,16,JSON_THROW_ON_ERROR);
                foreach ($binding as $field=>$value) abort_unless(($previous[$field]??null)===$value,409);
            } else {
                DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>$event,
                    'entity_type'=>'delivery_note','entity_id'=>(string)$delivery,
                    'metadata'=>json_encode($binding,JSON_THROW_ON_ERROR),'created_at'=>now()]);
            }
            return $binding+$flags+['review_only'=>false,'delivery_linked'=>true,'already_linked'=>$links->isNotEmpty()];
        });
    }

    public function status(int $userId, int $companyId, string $documentId): array
    {
        $this->authorize($userId, $companyId, $documentId);
        $row = DB::table('synthetic_receipt_sync_events')
            ->where('user_id', $userId)->where('company_id', $companyId)
            ->where('document_id', $documentId)->orderByDesc('version')->first();
        if ($row) {
            self::restoreEnvelope($row, $userId, $companyId, $documentId);
        }
        $version = $row ? (int)$row->version : 0;
        return [
            'company_id' => $companyId,
            'document_id' => $documentId,
            'version' => $version,
            'demo_only' => true,
            'real_sync_enabled' => false,
        ];
    }

    /**
     * Returns only the latest *client-encrypted* envelope to the same authenticated
     * user/company. Never exposes the Laravel-encrypted DB value or plaintext.
     * The client must still supply its private passphrase to decrypt locally.
     */
    public function latest(int $userId, int $companyId, string $documentId): array
    {
        $this->authorize($userId, $companyId, $documentId);
        $row = DB::table('synthetic_receipt_sync_events')
            ->where('user_id', $userId)->where('company_id', $companyId)
            ->where('document_id', $documentId)
            ->orderByDesc('version')->first();
        if (!$row) {
            return [
                'company_id' => $companyId, 'document_id' => $documentId,
                'version' => 0, 'envelope' => null,
                'demo_only' => true, 'real_sync_enabled' => false,
            ];
        }
        $envelope = self::restoreEnvelope($row, $userId, $companyId, $documentId);
        return [
            'company_id' => $companyId, 'document_id' => $documentId,
            'version' => (int) $row->version,
            'envelope' => $envelope, // already client-encrypted, not plaintext
            'demo_only' => true, 'real_sync_enabled' => false,
        ];
    }

    public function accept(
        int $userId, int $companyId, string $documentId,
        string $eventId, int $expectedVersion, array $envelope
    ): array {
        $this->authorize($userId, $companyId, $documentId, write: true);
        abort_unless($expectedVersion >= 0 && $expectedVersion <= 2147483646
            && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $eventId),
            422, 'Invalid synthetic sync event.');
        self::validateEnvelope($envelope, $companyId, $documentId);

        if ($envelope['format'] === 'finai-windows-synthetic-outbox-v1') {
            // Direct service callers cannot bypass the signed-receipt gate.
            abort_unless(app()->environment(['local', 'testing'])
                && config('finai.synthetic_windows_ack_enabled', false), 404);
            app(SyntheticWindowsAckSigner::class)->assertAvailable();
        }

        $payload = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        abort_unless(strlen($payload) <= 260000, 413);
        $digest = hash('sha256', $payload);

        return DB::transaction(function () use (
            $userId, $companyId, $documentId, $eventId, $expectedVersion,
            $payload, $digest
        ): array {
            // Serializes events within a company for a guarded test runtime.
            // Real sync will require a separate production-grade concurrency design.
            $company = DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();
            abort_unless($company && $company->active, 403);
            // Recheck after the serialization lock, before any replay or write.
            $this->authorize($userId, $companyId, $documentId, write: true);

            $previous = DB::table('synthetic_receipt_sync_events')
                ->where('company_id', $companyId)
                ->where('user_id', $userId)->where('client_event_id', $eventId)->lockForUpdate()->first();
            if ($previous) {
                self::restoreEnvelope($previous, $userId, $companyId, $documentId);
                abort_unless($previous->document_id === $documentId
                    && (int) $previous->version === $expectedVersion + 1
                    && hash_equals($previous->payload_sha256, $digest),
                    409, 'Changed duplicate event rejected.');
                return $this->acknowledge($companyId, $documentId, (int) $previous->version, true, $eventId, $digest);
            }

            $current = DB::table('synthetic_receipt_sync_events')
                ->where('company_id', $companyId)
                ->where('user_id', $userId)->where('document_id', $documentId)
                ->orderByDesc('version')->lockForUpdate()->first();
            if ($current) {
                self::restoreEnvelope($current, $userId, $companyId, $documentId);
            }
            $currentVersion = $current ? (int)$current->version : 0;
            abort_unless($currentVersion === $expectedVersion, 409,
                'Sync conflict: refresh demo receipt version before retrying.');

            $version = $currentVersion + 1;
            DB::table('synthetic_receipt_sync_events')->insert([
                'company_id' => $companyId,
                'user_id' => $userId,
                'client_event_id' => $eventId,
                'document_id' => $documentId,
                'version' => $version,
                'payload_sha256' => $digest,
                'encrypted_envelope' => Crypt::encryptString($payload),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('audit_logs')->insert([
                'company_id' => $companyId,
                'actor_user_id' => $userId,
                'event_type' => 'synthetic_receipt.encrypted_envelope_received',
                'entity_type' => 'synthetic_receipt',
                'entity_id' => $documentId,
                'metadata' => json_encode([
                    'client_event_id' => $eventId, 'version' => $version,
                    'sha256' => $digest, 'demo_only' => true,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            return $this->acknowledge($companyId, $documentId, $version, false, $eventId, $digest);
        });
    }

    private function acknowledge(int $companyId, string $documentId, int $version,
        bool $duplicate, string $eventId, string $digest): array
    {
        return [
            'company_id' => $companyId,
            'document_id' => $documentId,
            'version' => $version,
            'already_received' => $duplicate,
            'client_event_id' => $eventId,
            'expected_version' => $version - 1,
            'payload_sha256' => $digest,
            'encrypted_demo_envelope_stored' => true,
            'business_document_created' => false,
            'real_sync_enabled' => false,
            'demo_only' => true,
        ];
    }
}

