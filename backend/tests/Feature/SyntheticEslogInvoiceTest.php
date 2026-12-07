<?php

namespace Tests\Feature;

use App\Domain\Accounting\SyntheticEslogInvoice;
use DomainException;
use PHPUnit\Framework\TestCase;

final class SyntheticEslogInvoiceTest extends TestCase
{
    private function moa(string $kind,string $amount): string
    {
        return '<S_MOA><C_C516><D_5025>'.$kind.'</D_5025><D_5004>'.$amount.'</D_5004></C_C516></S_MOA>';
    }

    private function tax(string $rate): string
    {
        return '<S_TAX><D_5283>7</D_5283><C_C241><D_5153>VAT</D_5153></C_C241><C_C243><D_5278>'.$rate.'</D_5278></C_C243><D_5305>S</D_5305></S_TAX>';
    }

    private function line(int $id,string $qty,string $price,string $net,string $rate): string
    {
        return '<G_SG26><S_LIN><D_1082>'.$id.'</D_1082></S_LIN>'.
            '<S_IMD><D_7077>A</D_7077><C_C273><D_7008>Synthetic item '.$id.'</D_7008></C_C273></S_IMD>'.
            '<S_QTY><C_C186><D_6063>47</D_6063><D_6060>'.$qty.'</D_6060><D_6411>C62</D_6411></C_C186></S_QTY>'.
            '<G_SG27>'.$this->moa('203',$net).'</G_SG27><G_SG29><S_PRI><C_C509><D_5125>AAA</D_5125><D_5118>'.$price.'</D_5118></C_C509></S_PRI></G_SG29>'.
            '<G_SG34>'.$this->tax($rate).'</G_SG34></G_SG26>';
    }

    private function fixture(): string
    {
        $xml='<?xml version="1.0" encoding="UTF-8"?><Invoice xmlns="urn:eslog:2.00"><M_INVOIC Id="data">'.
            '<S_UNH><D_0062>SYN-ESL-1</D_0062><C_S009><D_0065>INVOIC</D_0065><D_0052>D</D_0052><D_0054>01B</D_0054><D_0051>UN</D_0051></C_S009></S_UNH>'.
            '<S_BGM><C_C002><D_1001>380</D_1001></C_C002><C_C106><D_1004>SYN-ESL-1</D_1004></C_C106></S_BGM>'.
            '<S_DTM><C_C507><D_2005>137</D_2005><D_2380>2026-12-01</D_2380></C_C507></S_DTM>'.
            '<S_DTM><C_C507><D_2005>35</D_2005><D_2380>2026-11-30</D_2380></C_C507></S_DTM>';
        foreach (['SE'=>1,'BY'=>2] as $role=>$id)
            $xml.='<G_SG2><S_NAD><D_3035>'.$role.'</D_3035><C_C082><D_3039>SYN-PART-'.$id.'</D_3039></C_C082>'.
                '<C_C080><D_3036>Synthetic e-SLOG partner '.$id.'</D_3036></C_C080><D_3207>SI</D_3207></S_NAD></G_SG2>';
        $xml.='<G_SG7><S_CUX><C_C504><D_6347>2</D_6347><D_6345>EUR</D_6345></C_C504></S_CUX></G_SG7>'.
            '<G_SG8><S_PAT><D_4279>1</D_4279></S_PAT><S_DTM><C_C507><D_2005>13</D_2005><D_2380>2026-12-31</D_2380></C_C507></S_DTM></G_SG8>'.
            $this->line(1,'2.5','40.00','100.00','22.00').
            $this->line(2,'1','50.00','50.00','9.5').
            $this->line(3,'1','0.03','0.03','22').
            $this->line(4,'1','0.03','0.03','22').
            '<S_UNS><D_0081>D</D_0081></S_UNS>';
        // Category tax on 100.06 EUR at 22% is 22.01 (not 22.02 line-rounded).
        foreach (['79'=>'150.06','389'=>'150.06','176'=>'26.76','388'=>'176.82','9'=>'176.82'] as $code=>$amount)
            $xml.='<G_SG50>'.$this->moa((string)$code,$amount).'</G_SG50>';
        $xml.='<G_SG52>'.$this->tax('22').$this->moa('125','100.06').$this->moa('124','22.01').'</G_SG52>';
        $xml.='<G_SG52>'.$this->tax('9.5').$this->moa('125','50.00').$this->moa('124','4.75').'</G_SG52>';
        return $xml.'</M_INVOIC></Invoice>';
    }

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
