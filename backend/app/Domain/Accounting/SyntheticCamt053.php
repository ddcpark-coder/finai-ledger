<?php

namespace App\Domain\Accounting;

use DOMDocument;
use DOMElement;
use DomainException;

/** Strict synthetic subset, not a full ISO 20022 XSD or actual bank adapter. */
final class SyntheticCamt053
{
    private const NS='urn:iso:std:iso:20022:tech:xsd:camt.053.001.08';

    private static function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Unsupported synthetic CAMT.053 document.');
    }

    /** Reject unknown, duplicate or foreign-namespace children; ignore whitespace only. */
    private static function children(DOMElement $e,array $allowed): array
    {
        $out=[];
        foreach ($e->childNodes as $n) {
            if ($n instanceof DOMElement) {
                self::require($n->namespaceURI===self::NS && in_array($n->localName,$allowed,true));
                $out[$n->localName][]=$n;
            } else self::require($n->nodeType===XML_TEXT_NODE && trim($n->nodeValue)==='');
        }
        return $out;
    }

    private static function one(array $nodes,string $key): DOMElement
    {
        self::require(count($nodes[$key]??[])===1);
        return $nodes[$key][0];
    }

    private static function value(DOMElement $e): string
    {
        foreach ($e->childNodes as $n) self::require($n->nodeType===XML_TEXT_NODE);
        $s=$e->textContent;
        self::require($s!=='' && trim($s)===$s && strlen($s)<=128);
        return $s;
    }

    private static function token(DOMElement $e,string $pattern): string
    {
        $s=self::value($e);
        self::require((bool)preg_match($pattern,$s));
        return $s;
    }

    public static function toCsv(string $xml,string $statement,string $accountCode): string
    {
        self::require(strlen($xml)>0 && strlen($xml)<=262144 &&
            !str_contains($xml,"\0") && preg_match('//u',$xml)===1 && !preg_match('/<!|<\?(?!xml\s)/i',$xml) &&
            (!str_starts_with($xml,'<?xml') || (bool)preg_match('/^<\?xml version="1\.0"(?: encoding="UTF-8")?\?>/D',$xml)) &&
            (bool)preg_match('/^[0-9]{3,8}$/D',$accountCode) &&
            (bool)preg_match('/^SYN-BST-[0-9]{1,12}$/D',$statement));
        // No entity expansion, external DTD, validation network access or XInclude.
        $doc=new DOMDocument();
        $flags=LIBXML_NONET|(defined('LIBXML_NO_XXE')?constant('LIBXML_NO_XXE'):0);
        self::require(@$doc->loadXML($xml,$flags) && $doc->doctype===null);
        $root=$doc->documentElement;
        self::require($root instanceof DOMElement && $root->localName==='Document' && $root->namespaceURI===self::NS);
        $message=self::one(self::children($root,['BkToCstmrStmt']),'BkToCstmrStmt');
        $nodes=self::children($message,['GrpHdr','Stmt']);
        $header=self::children(self::one($nodes,'GrpHdr'),['MsgId','CreDtTm']);
        self::token(self::one($header,'MsgId'),'/^SYN-MSG-[0-9]{1,12}$/D');
        self::token(self::one($header,'CreDtTm'),'/^20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D');
        $stmt=self::children(self::one($nodes,'Stmt'),['Id','Acct','Ntry']);
        self::require(self::value(self::one($stmt,'Id'))===$statement);
        $acct=self::children(self::one($stmt,'Acct'),['Id','Ccy']);
        $id=self::children(self::one($acct,'Id'),['Othr']);
        $othr=self::children(self::one($id,'Othr'),['Id']);
        self::require(self::value(self::one($othr,'Id'))==='SYN-BANK-'.$accountCode &&
            self::value(self::one($acct,'Ccy'))==='EUR');
        $entries=$stmt['Ntry']??[];
        self::require(count($entries)>=1 && count($entries)<=200);
        $csv=['transaction,date,partner,item_reference,amount_cents,currency'];
        $seen=[];
        foreach ($entries as $entry) {
            $n=self::children($entry,['Amt','CdtDbtInd','Sts','BookgDt','AcctSvcrRef','NtryDtls']);
            $ref=self::token(self::one($n,'AcctSvcrRef'),'/^SYN-BTX-[0-9]{1,12}$/D');
            self::require(!isset($seen[$ref]));$seen[$ref]=true;
            $amt=self::one($n,'Amt');
            self::require($amt->getAttribute('Ccy')==='EUR');
            $decimal=self::token($amt,'/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D');
            [$whole,$frac]=array_pad(explode('.',$decimal,2),2,'');
            $cents=(int)$whole*100+(int)str_pad($frac,2,'0');
            self::require($cents>0 && $cents<=999999999999);
            $direction=self::value(self::one($n,'CdtDbtInd'));
            self::require(in_array($direction,['CRDT','DBIT'],true));
            $status=self::children(self::one($n,'Sts'),['Cd']);
            self::require(self::value(self::one($status,'Cd'))==='BOOK');
            $booking=self::children(self::one($n,'BookgDt'),['Dt']);
            $date=self::token(self::one($booking,'Dt'),'/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D');
            self::require(checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
            $details=self::children(self::one($n,'NtryDtls'),['TxDtls']);
            $tx=self::children(self::one($details,'TxDtls'),['RltdPties','RmtInf']);
            $partyTag=$direction==='CRDT'?'Dbtr':'Cdtr';
            $parties=self::children(self::one($tx,'RltdPties'),[$partyTag]);
            $party=self::children(self::one($parties,$partyTag),['Pty']);
            $identity=self::children(self::one($party,'Pty'),['Nm']);
            $partner=self::token(self::one($identity,'Nm'),'/^SYN-PART-[0-9]{1,12}$/D');
            $item='';
            if (isset($tx['RmtInf'])) {
                $remit=self::children(self::one($tx,'RmtInf'),['Ustrd']);
                $item=self::token(self::one($remit,'Ustrd'),'/^SYN-OI-[0-9]{1,12}$/D');
            }
            $csv[]=implode(',',[$ref,$date,$partner,$item,$direction==='CRDT'?$cents:-$cents,'EUR']);
        }
        return implode("\n",$csv)."\n";
    }
}
