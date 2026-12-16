<?php

use App\Domain\Accounting\SyntheticEslogInvoice;
use App\Domain\Accounting\SyntheticEslogSchema;

require __DIR__.'/../app/Domain/Accounting/SyntheticEslogInvoice.php';
require __DIR__.'/../app/Domain/Accounting/SyntheticEslogSchema.php';
require __DIR__.'/Fixtures/SyntheticEslogFixture.php';

function check(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Unexpected synthetic e-SLOG review result.');
}
function reject(callable $fn, string $reason=''): void
{
    try { $fn(); }
    catch (DomainException $e) { check(str_contains($e->getMessage(),$reason)); return; }
    throw new RuntimeException('Invalid document chain accepted.');
}
$fixture=new class {
    use \Tests\Fixtures\SyntheticEslogFixture;
    public function invoice(): string {return $this->fixture();}
    public function credit(int $id, bool $first): string
    {
        $xml=str_replace(['SYN-ESL-1','<D_1001>380'],['SYN-ESL-'.$id,'<D_1001>381'],$this->fixture());
        $at=strpos($xml,'<G_SG2>');
        $link='<G_SG1><S_RFF><C_C506><D_1153>OI</D_1153><D_1154>SYN-ESL-1</D_1154></C_C506></S_RFF>'.
            '<S_DTM><C_C507><D_2005>384</D_2005><D_2380>2026-12-01</D_2380></C_C507></S_DTM></G_SG1>';
        $xml=substr_replace($xml,$link,$at,0);
        $xml=substr($xml,0,strpos($xml,'<G_SG26>'));
        if ($first) {
            $xml.=$this->line(1,'1','40.00','40.00','22');
            $buckets=[['22','40.00','8.80']];
            $net='40.00';$vat='8.80';$gross='48.80';
        } else {
            $xml.=$this->line(1,'1.5','40.00','60.00','22').$this->line(2,'1','50.00','50.00','9.5').
                $this->line(3,'1','0.03','0.03','22').$this->line(4,'1','0.03','0.03','22');
            $buckets=[['22','60.06','13.21'],['9.5','50.00','4.75']];
            $net='110.06';$vat='17.96';$gross='128.02';
        }
        $xml.='<S_UNS><D_0081>D</D_0081></S_UNS>';
        foreach ([79=>$net,389=>$net,176=>$vat,388=>$gross,9=>$gross] as $code=>$amount)
            $xml.='<G_SG50>'.$this->moa((string)$code,$amount).'</G_SG50>';
        foreach ($buckets as [$rate,$base,$tax])
            $xml.='<G_SG52>'.$this->tax($rate).$this->moa('125',$base).$this->moa('124',$tax).'</G_SG52>';
        return $xml.'</M_INVOIC></Invoice>';
    }
};
$xml=$fixture->invoice();$a=$fixture->credit(2,true);$b=$fixture->credit(3,false);
$xsd=file_get_contents($argv[1]);$sig=file_get_contents($argv[2]);
$partial=SyntheticEslogInvoice::reconcileCredits($xml,[$a]);
check($partial['remainingGrossCents']===12802 && $partial['remainingVatCents']===1796);
$full=SyntheticEslogSchema::review($xml,[$a,$b],$xsd,$sig);
check($full['officialSchemaValidated'] && $full['remainingGrossCents']===0 &&
    $full['remainingVatCents']===0 && !$full['postingAllowed'] && !$full['submissionAllowed'] &&
    !$full['deliveryAllowed'] && !$full['evidence']['en16931Validated'] &&
    $full['credits'][1]['originalSnapshot']===$full['invoice']['snapshot'] &&
    $full['evidence']['xmlSha256']===[hash('sha256',$xml),hash('sha256',$a),hash('sha256',$b)]);
reject(fn()=>SyntheticEslogInvoice::parse($a));
foreach ([[$a,$a],[$b,$fixture->credit(4,false)],[str_replace('SYN-ESL-1','SYN-ESL-9',$a)],
    [str_replace('384</D_2005><D_2380>2026-12-01','384</D_2005><D_2380>2026-11-30',$a)],
    [str_replace(['SYN-PART-2','partner 2'],['SYN-PART-3','partner 3'],$a)],
    [str_replace('8.80','8.81',$a)]] as $bad) reject(fn()=>SyntheticEslogInvoice::reconcileCredits($xml,$bad));
reject(fn()=>SyntheticEslogSchema::review($xml,[],strrev($xsd),$sig),'Unrecognized');
reject(fn()=>SyntheticEslogSchema::review($xml,[],$xsd,strrev($sig)),'Unrecognized');
// The subset parser accepts field reordering. The real XSD must reject it.
$wrong=preg_replace('~(<S_UNH>.*?</S_UNH>)(<S_BGM>.*?</S_BGM>)~','$2$1',$xml);
reject(fn()=>SyntheticEslogSchema::review($wrong,[],$xsd,$sig),'XSD rejected');
echo "PASS invoice, split credits, VAT, source binding, schema pins and XSD ordering\n";
