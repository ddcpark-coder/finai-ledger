<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Application\Sp01\PosFailureContract;
use DomainException;
use PHPUnit\Framework\TestCase;

final class PosFailureContractTest extends TestCase
{
    public function test_all_outcomes_require_explicit_followup_without_automatic_payment_or_posting(): void
    {
        foreach ([
            'approved'=>'verify_approval',
            'declined'=>'close_attempt',
            'cancelled'=>'close_attempt',
            'disconnected'=>'reconcile_original',
            'timeout'=>'reconcile_original',
            'unknown'=>'reconcile_original',
        ] as $outcome=>$action) {
            self::assertSame([
                'demo_only'=>true,
                'outcome'=>$outcome,
                'next_action'=>$action,
                'automatic_payment_retry'=>false,
                'posting_authorized'=>false,
            ],PosFailureContract::decision($outcome));
        }
        $this->expectException(DomainException::class);
        PosFailureContract::decision('unexpected');
    }
}
