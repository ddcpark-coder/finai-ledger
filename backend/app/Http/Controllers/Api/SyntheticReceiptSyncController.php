<?php

namespace App\Http\Controllers\Api;

use App\Application\Documents\SyntheticReceiptSync;
use App\Application\Documents\SyntheticWindowsAckSigner;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;

final class SyntheticReceiptSyncController extends Controller
{
    private function activeActor(Request $request,int $companyId): int
    {
        abort_unless(app()->environment(['local','testing']),404);
        \Illuminate\Support\Facades\Gate::authorize('company.access',$companyId);
        abort_unless($request->hasSession() && (int)$request->session()->get('active_company_id')===$companyId,403);
        return (int)$request->user()->id;
    }

    public function modules(Request $request,int $companyId,\App\Application\Modules\SyntheticFieldModules $modules): JsonResponse
    {
        $actor=$this->activeActor($request,$companyId);
        $selection=null;
        if ($request->isMethod('post')) {
            abort_unless(count($request->all())===2,422);
            $selection=$request->validate(['version'=>['required','integer','min:0'],
                'enabled'=>['present','array','max:4'],'enabled.*'=>['string','size:3','distinct:strict']]);
        }
        return response()->json(['data'=>$modules->manage($companyId,$actor,$selection)])
            ->header('Cache-Control','private, no-store');
    }

    public function delivery(Request $request,int $companyId,string $documentId,SyntheticReceiptSync $sync): JsonResponse
    {
        $actor=$this->activeActor($request,$companyId);
        abort_if(strlen($request->getContent())>2048,413);
        return response()->json(['data'=>$sync->reviewedDelivery($actor,$companyId,$documentId,
            $request->isMethod('post')?$request->all():null)])->header('Cache-Control','private, no-store');
    }

    public function fieldJournal(Request $request,int $companyId,string $documentId,int $invoiceId,
        \App\Application\IssuedInvoices\BuildIssuedInvoiceJournal $service): JsonResponse
    {
        $actor=$this->activeActor($request,$companyId);
        abort_if(strlen($request->getContent())>1024,413);
        try {
            $result=$service->reviewedField($companyId,$actor,$documentId,$invoiceId,
                $request->isMethod('post')?$request->all():null);
        } catch (\DomainException) {
            abort(409,'Posting review unavailable.');
        }
        return response()->json(['data'=>$result])->header('Cache-Control','private, no-store');
    }

    public function show(Request $request, int $companyId, string $documentId,
        SyntheticReceiptSync $sync): JsonResponse
    {
        return response()->json(['data' => $sync->status(
            (int) $request->user()->id, $companyId, $documentId
        )])->header('Cache-Control', 'private, no-store');
    }

    public function latest(Request $request, int $companyId, string $documentId,
        SyntheticReceiptSync $sync): JsonResponse
    {
        return response()->json(['data' => $sync->latest(
            (int) $request->user()->id, $companyId, $documentId
        )])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $companyId, string $documentId,
        SyntheticReceiptSync $sync, SyntheticWindowsAckSigner $signer): JsonResponse
    {
        // A canonical JSON contract, not Laravel's coercing integer validator.
        // Reject unrecognized fields before they can be silently discarded.
        abort_if(strlen($request->getContent()) > 260000, 413);
        $keys = array_keys($request->all());
        sort($keys);
        abort_unless($request->isJson()
            && $keys === ['client_event_id', 'envelope', 'expected_version']
            && is_int($request->input('expected_version')), 422);
        $data = $request->validate([
            'client_event_id' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'envelope' => ['required',
                'array:format,companyId,documentId,version,iterations,salt,iv,ciphertext'],
            'envelope.format' => ['required', Rule::in([
                'finai-mobile-synthetic-vault-v1',
                'finai-windows-synthetic-outbox-v1',
            ])],
            'envelope.companyId' => ['required', 'integer'],
            'envelope.documentId' => ['required', 'string', 'max:64'],
            'envelope.version' => ['required', 'integer', Rule::in([1])],
            'envelope.iterations' => ['required', 'integer', Rule::in([250000])],
            'envelope.salt' => ['required', 'string', 'size:24',
                'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/D'],
            'envelope.iv' => ['required', 'string', 'size:16',
                'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/D'],
            'envelope.ciphertext' => ['required', 'string', 'min:64', 'max:220000',
                'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/D'],
        ]);
        $isWindows = $data['envelope']['format'] === 'finai-windows-synthetic-outbox-v1';
        if ($isWindows) {
            // Must be configured BEFORE any synthetic DB write; production
            // or missing/private-key failures deny the entire Windows request.
            $signer->assertAvailable();
        }

        $result = DB::transaction(function () use ($request, $companyId,
            $documentId, $data, $sync, $signer, $isWindows): array {
            $ack = $sync->accept(
                (int) $request->user()->id, $companyId, $documentId,
                $data['client_event_id'], $data['expected_version'], $data['envelope']
            );
            if ($isWindows) {
                $ack['signed_windows_ack'] = $signer->sign(
                    (int) $request->user()->id, $companyId, $documentId,
                    $data['client_event_id'], $data['expected_version'],
                    $data['envelope']
                );
            }
            return $ack;
        });
        return response()->json(['data' => $result])
            ->header('Cache-Control', 'private, no-store');
    }
}

