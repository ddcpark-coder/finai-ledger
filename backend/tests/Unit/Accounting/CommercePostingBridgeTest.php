<?php
declare(strict_types=1);
namespace Tests\Unit\Accounting;
use App\Domain\Accounting\CommercePostingBridge;
use PHPUnit\Framework\TestCase;
use DomainException;
final class CommercePostingBridgeTest extends TestCase
{
    private function fixture(): array {
        return [
            [['id'=>'r','kind'=>'receipt','net_cents'=>10000,'cost_cents'=>10000],
             ['id'=>'i','kind'=>'issue','cost_cents'=>10000],
             ['id'=>'f','kind'=>'finish','cost_cents'=>10000],
             ['id'=>'s','kind'=>'sale','net_cents'=>15000,'cost_cents'=>10000]],
            [['id'=>'p','kind'=>'received','net_cents'=>10000,'tax_cents'=>2200],
             ['id'=>'v','kind'=>'issued','net_cents'=>15000,'tax_cents'=>3300]],
            [['stock'=>'r','invoice'=>'p'],['stock'=>'s','invoice'=>'v']],
            [['id'=>'b1','invoice'=>'p','amount_cents'=>12200],
             ['id'=>'b2','invoice'=>'v','amount_cents'=>18300]]
        ];
    }
    public function testFullCycleRecognizesRevenueAndPayableOnce(): void {
        $r=CommercePostingBridge::reconcile(...$this->fixture());
        self::assertSame(-15000,$r['balances']['revenue']);
        self::assertSame(10000,$r['balances']['cost_of_sales']);
        self::assertSame(6100,$r['balances']['bank']);
        self::assertSame(0,$r['balances']['inventory']);
        self::assertSame(0,$r['balances']['wip']);
        self::assertSame(0,$r['balances']['payable']);
        self::assertSame(0,$r['balances']['receivable']);
        self::assertSame(2200,$r['balances']['input_tax']);
        self::assertSame(-3300,$r['balances']['output_tax']);
        self::assertSame($r['debit_cents'],$r['credit_cents']);
    }
    public function testDuplicateLinkFails(): void {
        $f=$this->fixture(); $f[2][]=$f[2][0];
        $this->expectException(DomainException::class);
        CommercePostingBridge::reconcile(...$f);
    }
    public function testMissingLinkFails(): void {
        $f=$this->fixture(); array_pop($f[2]);
        $this->expectException(DomainException::class);
        CommercePostingBridge::reconcile(...$f);
    }
    public function testMismatchFails(): void {
        $f=$this->fixture(); $f[1][0]['net_cents']++;
        $this->expectException(DomainException::class);
        CommercePostingBridge::reconcile(...$f);
    }
    public function testOverpaymentFails(): void {
        $f=$this->fixture(); $f[3][0]['amount_cents']++;
        $this->expectException(DomainException::class);
        CommercePostingBridge::reconcile(...$f);
    }
}
