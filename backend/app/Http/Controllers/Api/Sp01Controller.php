<?php

namespace App\Http\Controllers\Api;

use App\Application\Integrations\CompanyWorkflowAccess;
use App\Application\Sp01\CommerceEngine;
use App\Application\Sp01\StockLedger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class Sp01Controller extends Controller
{
    public function handle(Request $request, int $companyId, CommerceEngine $engine,
        StockLedger $ledger): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) &&
            config('finai.synthetic_commerce_staging_enabled', false), 404);
        $actor = (int) $request->user()->id;
        $action = $request->route()->getName();
        try {
            CompanyWorkflowAccess::requirePermission($companyId, $actor,
                $action === 'sp01.report' ? 'orders.read' : 'orders.write');
        } catch (\DomainException) {
            abort(403);
        }
        $key = ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{1,64}\z/'];
        $input = $request->validate(match ($action) {
            'sp01.report' => ['after_id' => 'sometimes|integer|min:0'],
            'sp01.retry' => ['event_key' => $key],
            'sp01.receive' => ['source' => $key, 'sku' => $key, 'lot' => $key,
                'quantity' => 'required|integer|between:1,10000',
                'unit_cents' => 'required|integer|between:1,100000000'],
            'sp01.events' => ['event_key' => $key, 'sku' => $key,
                'channel' => 'required|in:commerce,pos,rma',
                'quantity' => 'required|integer|between:1,10000',
                'unit_cents' => 'required|integer|between:1,100000000',
                'lot' => ['sometimes', ...$key], 'source_key' => ['sometimes', ...$key]],
        });
        foreach (['quantity', 'unit_cents'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = (int) $input[$field];
            }
        }
        try {
            $data = match ($action) {
                'sp01.report' => $engine->report($companyId, $actor, (int) ($input['after_id'] ?? 0)),
                'sp01.events' => $engine->ingest($companyId, $actor, $input),
                'sp01.retry' => $engine->retry($companyId, $actor, $input['event_key']),
                'sp01.receive' => $ledger->receive($companyId, $actor, $input['source'],
                    $input['sku'], $input['lot'], $input['quantity'], $input['unit_cents']),
            };
        } catch (\DomainException) {
            abort(409, 'Synthetic operation rejected.');
        }
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
