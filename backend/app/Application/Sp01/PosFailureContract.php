<?php
declare(strict_types=1);

namespace App\Application\Sp01;

use DomainException;

/** Pure synthetic decision contract. Never contacts a terminal or posts a sale. */
final class PosFailureContract
{
    public static function decision(string $outcome): array
    {
        $action=match ($outcome) {
            'approved' => 'verify_approval',
            'declined', 'cancelled' => 'close_attempt',
            'disconnected', 'timeout', 'unknown' => 'reconcile_original',
            default => throw new DomainException('Unsupported synthetic POS outcome.'),
        };
        return [
            'demo_only'=>true,
            'outcome'=>$outcome,
            'next_action'=>$action,
            'automatic_payment_retry'=>false,
            'posting_authorized'=>false,
        ];
    }
}
