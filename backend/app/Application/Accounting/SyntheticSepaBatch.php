<?php

namespace App\Application\Accounting;

use DOMDocument;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Internal QA envelope, deliberately incompatible with bank import. */
final class SyntheticSepaBatch
{
    public function __construct(private readonly SyntheticLiquidityControl $liquidity) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or stale synthetic SEPA batch.');
    }

    public function preview(int $company,int $actor,int $year,string $asOf,int $bank,int $reserve,
        string $reference): array
    {
        $this->require((bool)preg_match('/^SYN-SEPA-[1-9][0-9]{0,11}$/D',$reference));
        return DB::transaction(function() use($company,$actor,$year,$asOf,$bank,$reserve,$reference) {
            $r=$this->liquidity->preview($company,$actor,$year,$asOf,14,10000,$bank,$reserve);
            $rows=[];$seen=[];
            foreach ($r['duePaymentProposals'] as $p) {
                if ($p['proposedCents']===0) continue;
                $id=$p['itemId'];
                $this->require(!isset($seen[$id]) && $p['direction']==='payable' && $p['dueDate']<=$asOf &&
                    $p['proposedCents']===$p['remainingCents'] && $p['proposedCents']>0 &&
                    $p['bankAccountId']===$bank && $p['paymentAllowed']===false);
                $seen[$id]=true;
                $rows[]=['endToEndId'=>'SYN-E2E-'.$id,'itemId'=>$id,'partnerId'=>$p['partnerId'],
                    'recipientToken'=>$p['counterpartyRef'],'reference'=>$p['reference'],
                    'amountCents'=>$p['proposedCents'],'currency'=>'EUR'];
            }
            $total=array_sum(array_column($rows,'amountCents'));
            $this->require($total===$r['proposedPaymentTotalCents'] && count($rows)<=100);
            $body=['reference'=>$reference,'companyId'=>$company,'actorId'=>$actor,'yearId'=>$year,
                'requestedDate'=>$asOf,'debtorToken'=>'SYN-BANK-'.$bank,'bankAccountId'=>$bank,
                'reserveCents'=>$reserve,'liquiditySnapshot'=>$r['snapshot'],'paymentCount'=>count($rows),
                'totalCents'=>$total,'items'=>$rows,'bankAfterProposalsCents'=>$r['bankAfterProposalsCents'],
                'syntheticOnly'=>true,'officialSchemaValidated'=>false,'paymentAllowed'=>false,
                'reservationCreated'=>false,'submissionAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))];
        });
    }

    public function exportQaXml(int $company,int $actor,int $year,string $asOf,int $bank,int $reserve,
        string $reference,string $expected): string
    {
        $r=$this->preview($company,$actor,$year,$asOf,$bank,$reserve,$reference);
        $this->require(hash_equals($r['snapshot'],$expected) && $r['paymentCount']>0);
        // No real IBANs, official namespace, bank endpoint or executable file.
        $doc=new DOMDocument('1.0','UTF-8');
        $root=$doc->createElementNS('urn:finai:qa:sepa-control:1','NOT_FOR_SUBMISSION');
        $doc->appendChild($root);
        $root->setAttribute('profileReference','pain.001.001.09');
        $root->setAttribute('snapshot',$r['snapshot']);
        $add=function($parent,string $name,string $value) use($doc) {
            $child=$doc->createElementNS('urn:finai:qa:sepa-control:1',$name);
            $child->appendChild($doc->createTextNode($value));$parent->appendChild($child);return $child;
        };
        $decimal=fn(int $c): string=>intdiv($c,100).'.'.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);
        $header=$add($root,'Batch','');
        foreach (['MessageId'=>$reference,'DebtorToken'=>$r['debtorToken'],'RequestedDate'=>$asOf,
            'PaymentCount'=>(string)$r['paymentCount'],'ControlSumEUR'=>$decimal($r['totalCents'])] as $k=>$v)
            $add($header,$k,$v);
        foreach ($r['items'] as $p) {
            $row=$add($root,'Payment','');
            foreach (['EndToEndId'=>$p['endToEndId'],'RecipientToken'=>$p['recipientToken'],
                'AmountEUR'=>$decimal($p['amountCents']),'Reference'=>$p['reference']] as $k=>$v) $add($row,$k,$v);
        }
        $xml=$doc->saveXML();$this->require(is_string($xml));
        return $xml;
    }
}
