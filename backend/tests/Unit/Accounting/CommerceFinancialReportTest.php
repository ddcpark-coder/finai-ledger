<?php
declare(strict_types=1);
namespace Tests\Unit\Accounting;
use App\Domain\Accounting\CommerceFinancialReport;
use PHPUnit\Framework\TestCase;
use DomainException;
final class CommerceFinancialReportTest extends TestCase
{
    public function testPartialPaymentsAndBalance(): void
    {
        $r=CommerceFinancialReport::build(
            [['id'=>'r','kind'=>'receipt','net_cents'=>10000,'cost_cents'=>10000],
             ['id'=>'s','kind'=>'sale','net_cents'=>15000,'cost_cents'=>8000]],
            [['id'=>'p','kind'=>'received','net_cents'=>10000,'tax_cents'=>2200],
             ['id'=>'v','kind'=>'issued','net_cents'=>15000,'tax_cents'=>3300]],
            [['stock'=>'r','invoice'=>'p'],['stock'=>'s','invoice'=>'v']],
            [['id'=>'b','invoice'=>'v','amount_cents'=>10000]]);
        self::assertSame(7000,$r['result_cents']);
        self::assertSame(2000,$r['assets']['inventory']);
        self::assertSame(8300,$r['open_items']['receivable']);
        self::assertSame(12200,$r['open_items']['payable']);
        self::assertSame(1100,$r['tax_due_cents']);
        self::assertSame(22500,$r['assets_cents']);
        self::assertSame(15500,$r['liabilities_cents']);
    }
    public function testStandaloneExpenseAndOverdraft(): void
    {
        $r=CommerceFinancialReport::build([],[
            ['id'=>'p','kind'=>'received','net_cents'=>1000,'tax_cents'=>0]
        ],[],[['id'=>'b','invoice'=>'p','amount_cents'=>1000]]);
        self::assertSame(-1000,$r['result_cents']);
        self::assertSame(1000,$r['liabilities']['overdraft']);
        self::assertSame(0,$r['assets_cents']);
    }
    public function testNegativeInventoryRejected(): void
    {
        $this->expectException(DomainException::class);
        CommerceFinancialReport::build(
            [['id'=>'s','kind'=>'sale','net_cents'=>1000,'cost_cents'=>500]],
            [['id'=>'v','kind'=>'issued','net_cents'=>1000,'tax_cents'=>0]],
            [['stock'=>'s','invoice'=>'v']]);
    }
}
