<?php

namespace Tests\Feature;

use App\Domain\Accounting\SyntheticEslogInvoice;
use DomainException;
use PHPUnit\Framework\TestCase;

final class SyntheticEslogInvoiceTest extends TestCase
{
    use \Tests\Fixtures\SyntheticEslogFixture;

    private function denied(string $xml): void
    {
        try {SyntheticEslogInvoice::parse($xml);$this->fail('Invalid synthetic XML accepted.');}
        catch (DomainException) {$this->assertTrue(true);}
    }

    public function test_extract_and_reconcile_mixed_rate_invoice(): void
    {
        $xml=$this->fixture();$r=SyntheticEslogInvoice::parse($xml);
        $this->assertSame('SYN-ESL-1',$r['reference']);
        $this->assertSame('SYN-PART-1',$r['seller']['reference']);
        $this->assertSame('SYN-PART-2',$r['buyer']['reference']);
        $this->assertSame('2026-12-31',$r['dueDate']);
        $this->assertSame(2500,$r['lines'][0]['quantityMilli']);
        $this->assertSame(15006,$r['netCents']);
        $this->assertSame(2676,$r['vatCents']);
        $this->assertSame(17682,$r['payableCents']);
        $this->assertSame(['baseCents'=>10006,'vatCents'=>2201],$r['byRate'][220]);
        $this->assertFalse($r['officialSchemaValidated']);
        $this->assertFalse($r['postingAllowed']);
        $this->assertFalse($r['submissionAllowed']);
        $this->assertSame($r,SyntheticEslogInvoice::parse(str_replace('><',">\n<",$xml)));
    }

    public function test_reject_unsafe_and_inconsistent_xml(): void
    {
        $xml=$this->fixture();
        foreach ([
            ['urn:eslog:2.00','urn:eslog:1.6'],
            ['<D_1001>380','<D_1001>381'],
            ['<D_1004>SYN-ESL-1','<D_1004>SYN-ESL-2'],
            ['<D_6345>EUR','<D_6345>USD'],
            ['2026-11-30','2026-11-31'],
            ['2026-12-31','2026-11-30'],
            ['<D_3039>SYN-PART-2','<D_3039>SYN-PART-1'],
            ['Synthetic item 1','Real item'],
            ['<D_6060>2.5','<D_6060>2.5555'],
            ['<D_5118>40.00','<D_5118>40.01'],
            ['<D_1082>4','<D_1082>3'],
            ['<D_5278>22.00','<D_5278>21.00'],
            ['<D_5004>22.01','<D_5004>22.02'],
            ['<D_5004>176.82','<D_5004>176.83'],
            ['</M_INVOIC>','<S_FTX/></M_INVOIC>'],
            ['<S_LIN>','<S_LIN unexpected="true">'],
        ] as [$a,$b]) {
            $this->denied(str_replace($a,$b,$xml));
        }
        $this->denied(str_replace('?><Invoice','?><!DOCTYPE Invoice [<!ENTITY x SYSTEM "file:///etc/passwd">]><Invoice',$xml));
        $this->denied(str_replace('?><Invoice','?><?unexpected instruction?><Invoice',$xml));
        $this->denied(str_replace('Synthetic item 1','<![CDATA[Synthetic item 1]]>',$xml));
        $this->denied(str_repeat(' ',262145));
    }
}
