<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Local synthetic event inbox. No external traffic or payment operations. */
final class CommerceEngine
{
    private function guard(int $company, int $actor, string $permission): void
    {
        if (!app()->environment('local', 'testing') ||
            !config('finai.synthetic_commerce_staging_enabled', false)) {
            throw new DomainException('Commerce demo disabled.');
        }
        CompanyWorkflowAccess::requirePermission($company, $actor, $permission);
    }

    private function token(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value)) {
            throw new DomainException('Invalid synthetic identifier.');
        }
        return $value;
    }

    /** Authenticated demo adapter. Sign the original bytes before parsing. */
    public function webhook(int $companyId, int $actorId, string $timestamp,
        string $signature, string $body): array
    {
        $this->guard($companyId, $actorId, 'orders.write');
        $key = config('finai.sp01_webhook_keys.'.$companyId);
        if (!is_string($key) || strlen($key) < 32 || strlen($body) > 4096 ||
            !preg_match('/^[0-9]{10}$/D', $timestamp) ||
            abs(now()->getTimestamp() - (int)$timestamp) > 300 ||
            !preg_match('/^[a-f0-9]{64}$/D', $signature) ||
            !hash_equals(hash_hmac('sha256', $companyId.'.'.$actorId.'.'.$timestamp.'.'.$body, $key), $signature)) {
            throw new DomainException('Synthetic webhook denied.');
        }
        try {
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('Invalid synthetic webhook.');
        }
        if (!is_array($payload) || array_is_list($payload)) {
            throw new DomainException('Invalid synthetic webhook.');
        }
        return $this->ingest($companyId, $actorId, $payload);
    }

    public function ingest(int $companyId, int $actorId, array $input): array
    {
        $key = $this->token($input['event_key'] ?? null);
        $channel = $input['channel'] ?? null;
        $qty = $input['quantity'] ?? null;
        $unit = $input['unit_cents'] ?? null;
        if (array_diff(array_keys($input), ['event_key','channel','quantity','unit_cents','sku','lot','source_key','serial'])
            || !in_array($channel, ['commerce','pos','rma'], true)
            || !is_int($qty) || $qty < 1 || $qty > 10000
            || !is_int($unit) || $unit < 1 || $unit > 100000000
            || ($channel !== 'rma' && isset($input['source_key']))
            || ($channel === 'rma' && isset($input['lot']))
            || (isset($input['serial']) && ($qty !== 1 || ($channel !== 'rma' && !isset($input['lot']))))
            || ($input['source_key'] ?? null) === $key
            || (isset($input['lot']) && $qty * $unit > 1000000000)) {
            throw new DomainException('Invalid synthetic event.');
        }
        $payload = [
            'event_key' => $key, 'channel' => $channel,
            'sku' => $this->token($input['sku'] ?? null),
            'quantity' => $qty, 'unit_cents' => $unit,
            'lot' => isset($input['lot']) ? $this->token($input['lot']) : null,
            'source_key' => $channel === 'rma' ? $this->token($input['source_key'] ?? null) : null,
        ];
        if (isset($input['serial'])) {
            if (!Schema::hasColumn('sp01_events','movement_id')) {
                throw new DomainException('Serial sales unavailable.');
            }
            $payload['serial'] = strtoupper($this->token($input['serial']));
        }
        return $this->process($companyId, $actorId, $key, $payload);
    }

    public function retry(int $companyId, int $actorId, string $eventKey): array
    {
        return $this->process($companyId, $actorId, $this->token($eventKey), null);
    }

    private function process(int $company, int $actor, string $key, ?array $payload): array
    {
        return DB::transaction(function () use ($company, $actor, $key, $payload) {
            // Serialize new keys and competing returns on the same tenant.
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $this->guard($company, $actor, 'orders.write');
            $events = DB::table('sp01_events')->where('company_id', $company)
                ->where('key_hash', hash('sha256', $key));
            $event = (clone $events)->lockForUpdate()->first();
            if ($payload === null) {
                if (!$event || $event->status !== 'failed' || $event->attempts >= 3 ||
                    !in_array($event->error_code, ['SOURCE_PENDING','LEDGER_REJECTED'], true)) {
                    throw new DomainException('Retry denied.');
                }
            } elseif ($event) {
                if (($payload['serial'] ?? null) !== ($event->serial ?? null)) {
                    throw new DomainException('Serial conflict.');
                }
                foreach ($payload as $field => $value) {
                    $stored = is_int($value) ? (int)$event->$field : $event->$field;
                    if ($stored !== $value) {
                        throw new DomainException('Event key conflict.');
                    }
                }
                return $this->receipt($event);
            } else {
                DB::table('sp01_events')->insert($payload + [
                    'company_id' => $company, 'key_hash' => hash('sha256', $key),
                    'source_hash' => $payload['source_key'] === null ? null : hash('sha256', $payload['source_key']),
                    'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $event = (clone $events)->first();
            }

            try {
                $error = DB::transaction(fn () => $this->apply($company, $actor, $event));
            } catch (DomainException) {
                // Savepoint rolled back before recording the failed attempt.
                $error = 'LEDGER_REJECTED';
            }
            $event->attempts++;
            $event->status = $error === null ? 'processed' : 'failed';
            $event->error_code = $error;
            $evidence = $error === null && isset($event->serial)
                ? ['serial_cost'=>$event->serial_cost, 'movement_id'=>$event->movement_id] : [];
            $events->update($evidence + [
                'attempts' => $event->attempts, 'status' => $event->status,
                'error_code' => $error, 'updated_at' => now(),
            ]);
            DB::table('sp01_attempts')->insert([
                'company_id' => $company, 'actor_id' => $actor, 'event_id' => $event->id,
                'attempt' => $event->attempts, 'error_code' => $error, 'created_at' => now(),
            ]);
            return $this->receipt($event);
        });
    }

    private function apply(int $company, int $actor, object $event): ?string
    {
        if ($event->channel !== 'rma') {
            if ($event->lot !== null) {
                $finished = DB::table('sp01_movements')->where('company_id',$company)
                    ->where('kind','finish')->where('sku',$event->sku)->where('lot',$event->lot)->exists();
                if ($finished && !isset($event->serial)) {
                    return 'SERIAL_REQUIRED';
                }
                if (isset($event->serial)) {
                    $trace = $this->trace($company,$actor,$event,$event->lot);
                    if (!$finished || !$trace) {
                        return 'SERIAL_MISMATCH';
                    }
                    if ($trace['availability'] !== 'available') {
                        return 'SERIAL_SOLD';
                    }
                }
                $movement = app(StockLedger::class)->sell($company, $actor, 'SP01:'.$event->event_key,
                    $event->sku, $event->lot, $event->quantity, $event->quantity * $event->unit_cents);
                if (isset($event->serial)) {
                    $this->bindMovement($event,$movement,$trace['unit_cents']);
                }
            }
            return null;
        }

        $events = DB::table('sp01_events')->where('company_id', $company);
        $sale = (clone $events)->where('key_hash', $event->source_hash)->lockForUpdate()->first();
        if (!$sale || $sale->status !== 'processed') {
            return 'SOURCE_PENDING';
        }
        if ($sale->channel === 'rma' || $sale->sku !== $event->sku ||
            (int)$sale->unit_cents !== (int)$event->unit_cents) {
            return 'SOURCE_MISMATCH';
        }
        $returned = $events->where('source_hash', $event->source_hash)
            ->where('status', 'processed')->sum('quantity');
        if ($returned + $event->quantity > $sale->quantity) {
            return 'RETURN_LIMIT';
        }
        if (($sale->serial ?? null) !== ($event->serial ?? null)) {
            return 'SERIAL_MISMATCH';
        }
        if ($sale->lot !== null) {
            if ((int)$sale->quantity !== (int)$event->quantity) {
                return 'FULL_REVERSAL_REQUIRED';
            }
            if (isset($event->serial)) {
                $trace = $this->trace($company,$actor,$event,$sale->lot);
                if (!$trace || $trace['active_sale'] !== $sale->event_key) {
                    return 'SERIAL_MISMATCH';
                }
            }
            $movement = app(StockLedger::class)->reverse($company, $actor, 'SP01:'.$sale->event_key, 'SP01:'.$event->event_key);
            if (isset($event->serial)) {
                $this->bindMovement($event,$movement,$trace['unit_cents']);
            }
        }
        return null;
    }

    private function trace(int $company, int $actor, object $event, string $lot): ?array
    {
        $serial = DB::table('sp01_serials')->where('company_id',$company)
            ->where('serial_key',$event->serial)->lockForUpdate()->first();
        if (!$serial || $serial->lot !== $lot) {
            return null;
        }
        $trace = app(SerialTrace::class)->find($company,$actor,$event->serial);
        return $trace['sku'] === $event->sku ? $trace : null;
    }

    private function bindMovement(object $event, array $movement, int $cost): void
    {
        if ((int)$movement['cost_cents'] !== $cost || (int)$movement['quantity'] !== 1) {
            throw new DomainException('Serial valuation mismatch.');
        }
        $event->serial_cost = $event->channel === 'rma' ? -$cost : $cost;
        $event->movement_id = (int)$movement['id'];
    }

    private function receipt(object $event): array
    {
        $cost = isset($event->serial_cost) && $event->status === 'processed' ? (int)$event->serial_cost : null;
        return [
            'serial'=>$event->serial ?? null,'cost_cents'=>$cost,
            'margin_cents'=>$cost === null ? null : ($event->channel === 'rma' ? -1 : 1) * $event->unit_cents - $cost,
            'event_key' => $event->event_key, 'status' => $event->status,
            'attempts' => (int)$event->attempts, 'error_code' => $event->error_code,
        ];
    }

    /** Page-local EUR cents; rejected events contribute zero. */
    public function report(int $companyId, int $actorId, int $afterId = 0): array
    {
        $this->guard($companyId, $actorId, 'orders.read');
        if ($afterId < 0) {
            throw new DomainException('Invalid cursor.');
        }
        $rows = DB::table('sp01_events')->where('company_id', $companyId)
            ->where('id', '>', $afterId)->orderBy('id')->limit(51)->get();
        $items = [];
        $net = 0;
        foreach ($rows->take(50) as $row) {
            // Validate prior to arithmetic, including on drivers returning decimal strings.
            if (!in_array($row->channel, ['commerce','pos','rma'], true) ||
                !in_array($row->status, ['processed','failed'], true) ||
                !preg_match('/^[1-9][0-9]{0,4}$/D', (string)$row->quantity) ||
                !preg_match('/^[1-9][0-9]{0,8}$/D', (string)$row->unit_cents) ||
                $row->quantity > 10000 || $row->unit_cents > 100000000 ||
                ($row->lot !== null && $row->quantity * $row->unit_cents > 1000000000)) {
                throw new DomainException('Invalid commerce evidence.');
            }
            $amount = $row->status === 'processed'
                ? $row->quantity * $row->unit_cents * ($row->channel === 'rma' ? -1 : 1) : 0;
            if (!is_int($amount) || !is_int($net + $amount)) {
                throw new DomainException('Commerce evidence overflow.');
            }
            $net += $amount;
            $items[] = $this->receipt($row) + [
                'id' => (int)$row->id, 'channel' => $row->channel, 'source_key' => $row->source_key,
                'sku' => $row->sku, 'lot' => $row->lot, 'quantity' => (int)$row->quantity,
                'unit_cents' => (int)$row->unit_cents, 'signed_cents' => $amount,
            ];
        }
        $errors = DB::table('sp01_attempts as a')->join('sp01_events as e', 'e.id', '=', 'a.event_id')
            ->where('a.company_id', $companyId)->where('e.company_id', $companyId)
            ->whereIn('e.id', array_column($items, 'id'))->whereNotNull('a.error_code')
            ->orderBy('a.id')->get(['e.event_key','a.attempt','a.error_code'])
            ->map(fn ($row) => (array)$row)->all();
        return [
            'net_cents' => $net, 'items' => $items, 'errors' => $errors,
            'next_cursor' => $rows->count() > 50 ? $items[49]['id'] : null,
            'demo_only' => true, 'currency' => 'EUR',
        ];
    }
}
