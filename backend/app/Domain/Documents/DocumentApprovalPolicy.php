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

    /** Only optional internal workflow approval; never grants a permission to issue/post/send. */
    public static function requiresApproval(string $type,string $default,array $overrides): bool
    {
        $policy=self::normalize($default,$overrides);
        // Unknown document types must be explicitly classified before direct mode is supported.
        if (! in_array($type,self::TYPES,true)) return true;
        return ($policy['overrides'][$type] ?? $policy['defaultMode']) === 'approval_required';
    }
}
