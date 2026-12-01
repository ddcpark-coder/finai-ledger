<?php

namespace App\Domain\Documents;

final class DocumentApprovalPolicy
{
    public const TYPES = [
        'incoming_invoice','issued_invoice','credit_note','advance_invoice','quote',
        'proforma_invoice','sales_order','purchase_order','delivery_note','receipt_note',
        'stock_transfer','inventory_count','work_order','production_order',
        'expense_claim','contract','other_document',
    ];
    public const MODES = ['direct','approval_required'];

    public static function normalize(string $default,array $overrides): array
    {
        if (! in_array($default,self::MODES,true))
            throw new \DomainException('Invalid default approval mode.');
        foreach ($overrides as $type=>$mode) {
            if (! in_array($type,self::TYPES,true) || ! in_array($mode,self::MODES,true))
                throw new \DomainException('Invalid document approval override.');
        }
        ksort($overrides);
        return ['defaultMode'=>$default,'overrides'=>$overrides];
    }

    /** Database resolution is tenant-scoped; absence of a configured row is restrictive. */
    public static function forCompany(int $companyId): array
    {
        $row=\Illuminate\Support\Facades\DB::table('company_document_approval_policies')
            ->where('company_id',$companyId)->first();
        $policy=self::normalize($row?->default_mode ?? 'approval_required',
            $row ? json_decode($row->overrides,true,16,JSON_THROW_ON_ERROR) : []);
        return $policy+['version'=>(int)($row?->version ?? 0)];
    }

    /** Only optional internal workflow approval; never grants a permission to issue/post/send. */
    public static function requiresApproval(string $type,string $default,array $overrides): bool
    {
        $policy=self::normalize($default,$overrides);
        // Unknown document types must be explicitly classified before direct mode is supported.
        if (! in_array($type,self::TYPES,true)) return true;
        return ($policy['overrides'][$type] ?? $policy['defaultMode']) === 'approval_required';
    }
}
