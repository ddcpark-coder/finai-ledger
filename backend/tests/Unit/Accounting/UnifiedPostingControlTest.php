<?php
declare(strict_types=1);

namespace Tests\Unit\Accounting;

use App\Domain\Accounting\UnifiedPostingControl;
use PHPUnit\Framework\TestCase;
use DomainException;

final class UnifiedPostingControlTest extends TestCase
{
    public function testSyntheticPurchaseProductionSaleAndPayment(): void
    {
        $rows = [];
        foreach ([
            ['purchase','inventory','payable',10000],
            ['issue','wip','inventory',10000],
            ['finish','goods','wip',10000],
            ['invoice','receivable','revenue',15000],
            ['cost','cogs','goods',10000],
            ['payment','bank','receivable',15000],
            ['supplier','payable','bank',10000],
        ] as [$source,$debit,$credit,$amount_cents]) {
            $rows[] = compact('source','debit','credit','amount_cents');
        }
        $r = UnifiedPostingControl::summarize($rows);
        self::assertSame(80000,$r['debit_cents']);
        self::assertSame($r['debit_cents'],$r['credit_cents']);
        self::assertSame(5000,$r['balances']['bank']);
        self::assertSame(0,$r['balances']['inventory']);
        self::assertSame(0,$r['balances']['receivable']);
        self::assertSame(0,$r['balances']['payable']);
    }

    public function testRejectsDuplicate(): void
    {
        $row = ['source'=>'invoice','debit'=>'receivable','credit'=>'revenue','amount_cents'=>1];
        $this->expectException(DomainException::class);
        UnifiedPostingControl::summarize([$row,$row]);
    }

    public function testRejectsFloat(): void
    {
        $this->expectException(DomainException::class);
        UnifiedPostingControl::summarize([['source'=>'invoice','debit'=>'receivable','credit'=>'revenue','amount_cents'=>1.5]]);
    }
}
