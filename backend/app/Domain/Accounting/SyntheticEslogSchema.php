<?php

namespace App\Domain\Accounting;

use DOMDocument;
use DomainException;

/** Offline XSD evidence for a bounded, unsigned, synthetic document chain. */
final class SyntheticEslogSchema
{
    private const INVOICE='cc6cd50a390e0f5db72f42a532e2fc6947d7346c52f71c54be86db0c0f9c9fce';
    private const SIGNATURE='95662daef3f30b699409017fac9e210e8f8870e9268de7496fed3d0d75ab058f';

    public static function review(string $invoiceXml, array $creditXml, string $invoiceXsd, string $signatureXsd): array
    {
        if (strlen($invoiceXsd)!==70866 || strlen($signatureXsd)!==10292 ||
            !hash_equals(self::INVOICE,hash('sha256',$invoiceXsd)) ||
            !hash_equals(self::SIGNATURE,hash('sha256',$signatureXsd))) {
            throw new DomainException('Unrecognized e-SLOG schema bundle.');
        }
        $review=SyntheticEslogInvoice::reconcileCredits($invoiceXml,$creditXml);
        // The pinned dependency contains a W3C external DTD. Never resolve it.
        $local=preg_replace('/<!DOCTYPE.*?\]>/s','',$signatureXsd,1,$removed);
        if (!is_string($local) || $removed!==1 || preg_match('/<!DOCTYPE|<!ENTITY/i',$local)) {
            throw new DomainException('Unexpected XML signature dependency.');
        }
        $dir=sys_get_temp_dir().'/finai-eslog-'.bin2hex(random_bytes(16));
        if (!mkdir($dir,0700)) throw new DomainException('Cannot isolate schema validation.');
        $dependency=$dir.'/xmldsig-core-schema.xsd';
        $schema=$dir.'/invoice.xsd';
        $previous=libxml_use_internal_errors(true);
        try {
            if (file_put_contents($dependency,$local)!==strlen($local) ||
                file_put_contents($schema,$invoiceXsd)!==strlen($invoiceXsd)) {
                throw new DomainException('Cannot stage verified schemas.');
            }
            $hashes=[];
            foreach ([$invoiceXml,...$creditXml] as $i=>$xml) {
                $doc=new DOMDocument();
                if (!$doc->loadXML($xml,LIBXML_NONET) || $doc->doctype!==null || !$doc->schemaValidate($schema)) {
                    throw new DomainException('e-SLOG XSD rejected document '.($i+1).'.');
                }
                $hashes[]=hash('sha256',$xml);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            if (is_file($schema)) unlink($schema);
            if (is_file($dependency)) unlink($dependency);
            rmdir($dir);
        }
        $review['officialSchemaValidated']=true;
        $review['evidence']=['invoiceSchemaSha256'=>self::INVOICE,'signatureSchemaSha256'=>self::SIGNATURE,
            'xmlSha256'=>$hashes,'en16931Validated'=>false,'signatureVerified'=>false];
        $review['snapshot']=hash('sha256',json_encode($review,JSON_THROW_ON_ERROR));
        return $review;
    }
}
