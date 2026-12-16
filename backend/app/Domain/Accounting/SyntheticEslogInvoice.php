<?php

namespace App\Domain\Accounting;

use DOMDocument;
use DOMElement;
use DomainException;

/** Strict synthetic subset, NOT complete e-SLOG XSD or EN 16931 validation. */
final class SyntheticEslogInvoice
{
    private const NS='urn:eslog:2.00';

    private static function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic e-SLOG invoice.');
    }

    private static function children(DOMElement $node,array $allowed): array
    {
        self::require($node->namespaceURI===self::NS);
        foreach ($node->attributes as $a) {
            self::require($node->localName==='M_INVOIC' && $a->namespaceURI===null &&
                $a->localName==='Id' && $a->value==='data');
        }
        $groups=[];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                self::require($child->namespaceURI===self::NS && in_array($child->localName,$allowed,true));
                $groups[$child->localName][]=$child;
            } else {
                self::require($child->nodeType===XML_TEXT_NODE && trim($child->nodeValue??'')==='');
            }
        }
        return $groups;
    }

    private static function one(array $groups,string $key): DOMElement
    {
        self::require(count($groups[$key]??[])===1);
        return $groups[$key][0];
    }

    private static function value(DOMElement $node): string
    {
        self::require($node->namespaceURI===self::NS && $node->attributes->length===0);
        foreach ($node->childNodes as $child) self::require($child->nodeType===XML_TEXT_NODE);
        $s=trim($node->textContent);
        self::require($s!=='' && strlen($s)<=128);
        return $s;
    }

    private static function values(DOMElement $node,array $keys): array
    {
        $g=self::children($node,$keys);$out=[];
        foreach ($keys as $key) $out[$key]=self::value(self::one($g,$key));
        return $out;
    }

    private static function nested(DOMElement $node,string $key): DOMElement
    {
        return self::one(self::children($node,[$key]),$key);
    }

    private static function date(string $s): string
    {
        self::require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return $s;
    }

    private static function decimal(string $s,int $places,int $maxWholeDigits): int
    {
        self::require((bool)preg_match('/^(0|[1-9][0-9]{0,'.($maxWholeDigits-1).'})' .
            '(?:\.([0-9]{1,'.$places.'}))?$/D',$s,$m));
        return (int)$m[1]*(10**$places)+(int)str_pad($m[2]??'',$places,'0',STR_PAD_RIGHT);
    }

    private static function money(string $s): int
    {
        return self::decimal($s,2,8);
    }

    private static function amountMap(array $nodes,array $allowed): array
    {
        $out=[];
        foreach ($nodes as $node) {
            $v=self::values(self::nested($node,'C_C516'),['D_5025','D_5004']);
            $key=$v['D_5025'];
            self::require(in_array($key,$allowed,true) && !isset($out[$key]));
            $out[$key]=self::money($v['D_5004']);
        }
        return $out;
    }

    private static function taxRate(DOMElement $node): int
    {
        $g=self::children($node,['D_5283','C_C241','C_C243','D_5305']);
        self::require(self::value(self::one($g,'D_5283'))==='7' &&
            self::value(self::one($g,'D_5305'))==='S' &&
            self::value(self::nested(self::one($g,'C_C241'),'D_5153'))==='VAT');
        $rate=self::decimal(self::value(self::nested(self::one($g,'C_C243'),'D_5278')),2,2);
        // Accept common two-decimal rate notation without allowing fractions below one decimal.
        self::require(in_array($rate,[500,950,2200],true));
        return intdiv($rate,10);
    }

    public static function parse(string $xml): array
    {
        return self::readDocument($xml, null);
    }

    /** Reconcile the supplied synthetic history only. No credit can enter the invoice intake. */
    public static function reconcileCredits(string $invoiceXml, array $creditXml): array
    {
        self::require(array_is_list($creditXml) && count($creditXml)<=50);
        $source=self::parse($invoiceXml);
        $lines=array_column($source['lines'],null,'lineNo');
        $remaining=$source['byRate'];
        $seen=[$source['reference']=>true];
        $date=$source['issueDate'];
        $credits=[];
        foreach ($creditXml as $xml) {
            self::require(is_string($xml));
            $note=self::readDocument($xml,$source);
            self::require(!isset($seen[$note['reference']]) && $note['issueDate']>=$date &&
                $note['seller']===$source['seller'] && $note['buyer']===$source['buyer'] &&
                $note['deliveryDate']===$source['deliveryDate']);
            $seen[$note['reference']]=true;
            $date=$note['issueDate'];
            foreach ($note['lines'] as $line) {
                $n=$line['lineNo'];
                self::require(isset($lines[$n]));
                foreach (['description','unit','unitPriceCents','ratePermille'] as $field)
                    self::require($line[$field]===$lines[$n][$field]);
                foreach (['quantityMilli','netCents'] as $field) {
                    $lines[$n][$field]-=$line[$field];
                    self::require($lines[$n][$field]>=0);
                }
                // Refuse a residual cent with no quantity left and vice versa.
                self::require(($lines[$n]['quantityMilli']===0)===($lines[$n]['netCents']===0));
            }
            foreach ($note['byRate'] as $rate=>$bucket) {
                self::require(isset($remaining[$rate]));
                foreach (['baseCents','vatCents'] as $field) {
                    $remaining[$rate][$field]-=$bucket[$field];
                    self::require($remaining[$rate][$field]>=0);
                }
                self::require($remaining[$rate]['baseCents']>0 || $remaining[$rate]['vatCents']===0);
            }
            $credits[]=$note;
        }
        $net=array_sum(array_column($remaining,'baseCents'));
        $vat=array_sum(array_column($remaining,'vatCents'));
        return ['invoice'=>$source,'credits'=>$credits,'remainingByRate'=>$remaining,
            'remainingNetCents'=>$net,'remainingVatCents'=>$vat,'remainingGrossCents'=>$net+$vat,
            'syntheticOnly'=>true,'officialSchemaValidated'=>false,'postingAllowed'=>false,
            'deliveryAllowed'=>false,'submissionAllowed'=>false];
    }

    private static function readDocument(string $xml, ?array $original): array
    {
        self::require(strlen($xml)>0 && strlen($xml)<=262144 &&
            !str_contains($xml,"\0") && preg_match('//u',$xml)===1);
        // Only a UTF-8 XML 1.0 declaration is accepted; no DTD, comments, CDATA or processing instructions.
        $body=preg_replace('/\A<\?xml\s+version=(["\x27])1\.0\1(?:\s+encoding=(["\x27])UTF-8\2)?\s*\?>/i','',$xml,1);
        self::require(is_string($body) && trim($body)!=='' && !str_contains($body,'<!') && !str_contains($body,'<?'));
        $old=libxml_use_internal_errors(true);
        try {
            $doc=new DOMDocument();
            $flags=LIBXML_NONET;
            if (defined('LIBXML_NO_XXE')) $flags|=LIBXML_NO_XXE;
            self::require($doc->loadXML($body,$flags) && $doc->doctype===null);
        } finally {
            libxml_clear_errors();libxml_use_internal_errors($old);
        }
        $root=$doc->documentElement;
        self::require($root instanceof DOMElement && $root->localName==='Invoice' && $root->namespaceURI===self::NS);
        $m=self::nested($root,'M_INVOIC');
        self::require($m->getAttribute('Id')==='data');
        $allowed=['S_UNH','S_BGM','S_DTM','G_SG2','G_SG7','G_SG8','G_SG26','S_UNS','G_SG50','G_SG52'];
        if ($original!==null) $allowed[]='G_SG1';
        $g=self::children($m,$allowed);
        $h=self::children(self::one($g,'S_UNH'),['D_0062','C_S009']);
        $reference=self::value(self::one($h,'D_0062'));
        self::require((bool)preg_match('/^SYN-ESL-[1-9][0-9]{0,11}$/D',$reference));
        self::require(self::values(self::one($h,'C_S009'),['D_0065','D_0052','D_0054','D_0051'])===
            ['D_0065'=>'INVOIC','D_0052'=>'D','D_0054'=>'01B','D_0051'=>'UN']);
        $b=self::children(self::one($g,'S_BGM'),['C_C002','C_C106']);
        self::require(self::value(self::nested(self::one($b,'C_C002'),'D_1001'))===($original===null?'380':'381') &&
            self::value(self::nested(self::one($b,'C_C106'),'D_1004'))===$reference);
        if ($original!==null) {
            $link=self::children(self::one($g,'G_SG1'),['S_RFF','S_DTM']);
            $rff=self::values(self::nested(self::one($link,'S_RFF'),'C_C506'),['D_1153','D_1154']);
            $when=self::values(self::nested(self::one($link,'S_DTM'),'C_C507'),['D_2005','D_2380']);
            self::require($rff===['D_1153'=>'OI','D_1154'=>$original['reference']] &&
                $when===['D_2005'=>'384','D_2380'=>$original['issueDate']]);
        }
        $dates=[];
        foreach ($g['S_DTM']??[] as $dt) {
            $v=self::values(self::nested($dt,'C_C507'),['D_2005','D_2380']);
            $q=$v['D_2005'];self::require(in_array($q,['137','35','131'],true) && !isset($dates[$q]));
            $dates[$q]=self::date($v['D_2380']);
        }
        self::require(isset($dates[137],$dates[35]));
        $p=self::children(self::one($g,'G_SG8'),['S_PAT','S_DTM']);
        self::require(self::value(self::nested(self::one($p,'S_PAT'),'D_4279'))==='1');
        $due=self::values(self::nested(self::one($p,'S_DTM'),'C_C507'),['D_2005','D_2380']);
        self::require($due['D_2005']==='13' && self::date($due['D_2380'])>=$dates[137]);
        $currency=self::values(self::nested(self::nested(self::one($g,'G_SG7'),'S_CUX'),'C_C504'),['D_6347','D_6345']);
        self::require($currency===['D_6347'=>'2','D_6345'=>'EUR']);
        $parties=[];
        foreach ($g['G_SG2']??[] as $party) {
            $n=self::children(self::nested($party,'S_NAD'),['D_3035','C_C082','C_C080','D_3207']);
            $role=self::value(self::one($n,'D_3035'));
            self::require(in_array($role,['SE','BY'],true) && !isset($parties[$role]));
            $id=self::value(self::nested(self::one($n,'C_C082'),'D_3039'));
            $name=self::value(self::nested(self::one($n,'C_C080'),'D_3036'));
            self::require((bool)preg_match('/^SYN-PART-([1-9][0-9]{0,11})$/D',$id,$match) &&
                $name==='Synthetic e-SLOG partner '.$match[1] && self::value(self::one($n,'D_3207'))==='SI');
            $parties[$role]=['reference'=>$id,'name'=>$name,'country'=>'SI'];
        }
        self::require(isset($parties['SE'],$parties['BY']) && $parties['SE']['reference']!==$parties['BY']['reference']);
        $lines=[];$buckets=[];$base=0;
        self::require(count($g['G_SG26']??[])>=1 && count($g['G_SG26'])<=100);
        foreach ($g['G_SG26'] as $line) {
            $l=self::children($line,['S_LIN','S_IMD','S_QTY','G_SG27','G_SG29','G_SG34']);
            $no=self::value(self::nested(self::one($l,'S_LIN'),'D_1082'));
            self::require((bool)preg_match('/^[1-9][0-9]{0,2}$/D',$no) && !isset($lines[$no]));
            $desc=self::children(self::one($l,'S_IMD'),['D_7077','C_C273']);
            self::require(self::value(self::one($desc,'D_7077'))==='A');
            $description=self::value(self::nested(self::one($desc,'C_C273'),'D_7008'));
            self::require((bool)preg_match('/^Synthetic item [1-9][0-9]{0,5}$/D',$description));
            $q=self::values(self::nested(self::one($l,'S_QTY'),'C_C186'),['D_6063','D_6060','D_6411']);
            self::require($q['D_6063']==='47' && $q['D_6411']==='C62');
            $quantity=self::decimal($q['D_6060'],3,6);
            $price=self::values(self::nested(self::nested(self::one($l,'G_SG29'),'S_PRI'),'C_C509'),['D_5125','D_5118']);
            self::require($price['D_5125']==='AAA');
            $unit=self::money($price['D_5118']);
            // Cap the product before multiplication; exact half-up net line calculation.
            self::require($quantity>0 && $unit>0 && $quantity<=intdiv(9_999_999_999_000,$unit));
            $net=intdiv($quantity*$unit+500,1000);
            $amount=self::amountMap([self::nested(self::one($l,'G_SG27'),'S_MOA')],['203']);
            self::require($net>0 && ($amount[203]??null)===$net);
            $rate=self::taxRate(self::nested(self::one($l,'G_SG34'),'S_TAX'));
            $lines[$no]=['lineNo'=>(int)$no,'description'=>$description,'quantityMilli'=>$quantity,
                'unit'=>'C62','unitPriceCents'=>$unit,'netCents'=>$net,'ratePermille'=>$rate];
            $buckets[$rate]=($buckets[$rate]??0)+$net;$base+=$net;
        }
        ksort($lines,SORT_NUMERIC);ksort($buckets,SORT_NUMERIC);
        $taxes=[];$tax=0;
        foreach ($g['G_SG52']??[] as $group) {
            $t=self::children($group,['S_TAX','S_MOA']);
            $rate=self::taxRate(self::one($t,'S_TAX'));
            self::require(isset($buckets[$rate]) && !isset($taxes[$rate]));
            $a=self::amountMap($t['S_MOA']??[],['125','124']);
            $vat=intdiv($buckets[$rate]*$rate+500,1000);
            self::require(($a[125]??null)===$buckets[$rate] && ($a[124]??null)===$vat);
            $taxes[$rate]=['baseCents'=>$buckets[$rate],'vatCents'=>$vat];$tax+=$vat;
        }
        ksort($taxes,SORT_NUMERIC);
        self::require(array_keys($taxes)===array_keys($buckets));
        $nodes=[];
        foreach ($g['G_SG50']??[] as $group) $nodes[]=self::nested($group,'S_MOA');
        $s=self::amountMap($nodes,['79','389','176','388','9','260','259','113','366']);
        foreach ([79=>$base,389=>$base,176=>$tax,388=>$base+$tax,9=>$base+$tax] as $key=>$expected)
            self::require(($s[$key]??null)===$expected);
        foreach ([260,259,113,366] as $key) self::require(($s[$key]??0)===0);
        if (isset($g['S_UNS'])) self::require(self::value(self::nested(self::one($g,'S_UNS'),'D_0081'))==='D');
        $result=['reference'=>$reference,'issueDate'=>$dates[137],'deliveryDate'=>$dates[35],'taxDate'=>$dates[131]??null,
            'dueDate'=>$due['D_2380'],'currency'=>'EUR','seller'=>$parties['SE'],'buyer'=>$parties['BY'],
            'lines'=>array_values($lines),'byRate'=>$taxes,'netCents'=>$base,'vatCents'=>$tax,
            'grossCents'=>$base+$tax,'payableCents'=>$base+$tax,'syntheticOnly'=>true,
            'officialSchemaValidated'=>false,'postingAllowed'=>false,'submissionAllowed'=>false];
        if ($original!==null) {
            $result['documentType']='381';
            $result['originalReference']=$original['reference'];
            $result['originalSnapshot']=$original['snapshot'];
        }
        return $result+['snapshot'=>hash('sha256',json_encode($result,JSON_THROW_ON_ERROR))];
    }
}
