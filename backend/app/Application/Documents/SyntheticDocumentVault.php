<?php

namespace App\Application\Documents;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class SyntheticDocumentVault
{
    public const MAX_BYTES=65536;

    private function assertAllowed(int $userId, int $companyId): void
    {
        // Deliberately unavailable in any public/production deployment.
        abort_unless(app()->environment(['testing','local']) &&
            config('finai.synthetic_document_vault_enabled', false), 404);
        $user=User::findOrFail($userId);
        abort_unless(Gate::forUser($user)->allows('company.access',$companyId),403);
    }

    private function validate(string $name, string $mime, string $bytes): void
    {
        abort_unless(strlen($bytes)>0 && strlen($bytes)<=self::MAX_BYTES, 422,
            'Demo dokument mora biti manjši od 64 KiB.');
        abort_unless((bool)preg_match('/\Asynthetic-[a-zA-Z0-9_-]{1,96}\.(pdf|png|jpg)\z/D',$name),422,
            'Samo sintetično poimenovani dokumenti.');
        $extension=strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types=['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg'];
        abort_unless($types[$extension]===$mime,422,'Vrsta in končnica se ne ujemata.');
        $valid=match($extension){
            'pdf'=>str_starts_with($bytes,'%PDF-'),
            'png'=>str_starts_with($bytes,"\x89PNG\r\n\x1a\n"),
            'jpg'=>str_starts_with($bytes,"\xff\xd8\xff"),
            default=>false,
        };
        abort_unless($valid,422,'Neveljaven podpis testne datoteke.');
    }

    public function store(int $userId,int $companyId,string $name,string $mime,string $bytes): array
    {
        $this->assertAllowed($userId,$companyId);
        abort_if(str_starts_with($name,'synthetic-archive-'),422);
        return $this->storePayload($userId,$companyId,$name,$mime,$bytes);
    }

    private function storePayload(int $userId,int $companyId,string $name,string $mime,string $bytes): array
    {
        $this->validate($name,$mime,$bytes);
        $digest=hash('sha256',$bytes);
        return DB::transaction(function()use($userId,$companyId,$name,$mime,$bytes,$digest):array{
            $id=DB::table('synthetic_documents')->insertGetId([
                'company_id'=>$companyId,'created_by'=>$userId,
                'original_name'=>$name,'mime'=>$mime,'size_bytes'=>strlen($bytes),
                'sha256'=>$digest,
                'encrypted_payload'=>Crypt::encryptString(base64_encode($bytes)),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$userId,
                'event_type'=>'synthetic_document.stored',
                'entity_type'=>'synthetic_document','entity_id'=>(string)$id,
                'metadata'=>json_encode(['sha256'=>$digest,'demo_only'=>true]),
                'created_at'=>now(),
            ]);
            return ['id'=>$id,'company_id'=>$companyId,'sha256'=>$digest,
                'size_bytes'=>strlen($bytes),'demo_only'=>true];
        });
    }

    public function listMetadata(int $userId,int $companyId): array
    {
        $this->assertAllowed($userId,$companyId);
        return DB::table('synthetic_documents')
            ->where('company_id',$companyId)->where('original_name','not like','synthetic-archive-%')->orderByDesc('id')->limit(100)
            ->get(['id','company_id','original_name','mime','size_bytes','sha256'])
            ->toArray();
    }

    public function read(int $userId,int $companyId,int $id): string
    {
        $this->assertAllowed($userId,$companyId);
        $row=DB::table('synthetic_documents')
            ->where('company_id',$companyId)->where('id',$id)->where('original_name','not like','synthetic-archive-%')->first();
        abort_unless($row,404);
        return $this->decode($row);
    }

    private function decode(object $row): string
    {
        $decoded=base64_decode(Crypt::decryptString($row->encrypted_payload),true);
        if($decoded===false || strlen($decoded)!==(int)$row->size_bytes || !hash_equals($row->sha256,hash('sha256',$decoded))){
            throw new RuntimeException('Integrity check failed for synthetic document.');
        }
        return $decoded;
    }

    private function archiveGate(int $company,int $actor): void
    {
        $this->assertAllowed($actor,$company);
        if (!\App\Application\CRM\CrmQaDatabase::allowed())
            throw new \DomainException('Only isolated synthetic archive QA is allowed.');
    }

    /** Deterministic one-page evidence slip, not the commercial document itself. */
    private function archivePdf(array $source): string
    {
        $lines=['FINAI SYNTHETIC QA - NOT A COMMERCIAL DOCUMENT',
            'Company: '.$source['companyId'].' / '.$source['kind'].' / ID '.$source['documentId'],
            'Source fingerprint: '.$source['sourceFingerprint'],'Line count: '.count($source['items'])];
        $net=0;$tax=0;
        foreach ($source['items'] as $item) {
            $n=$item['quantity']*$item['unitCents'];
            $net+=$n;$tax+=intdiv($n*$item['taxPermille']+500,1000);
        }
        $lines[]='Net cents: '.$net.' / Tax cents: '.$tax.' / Gross cents: '.($net+$tax);
        return $this->renderEvidencePdf($lines);
    }

    private function adjustmentPdf(array $source): string
    {
        $lines=['FINAI SYNTHETIC QA - NOT A FISCAL DOCUMENT',
            'Type: '.$source['adjustmentKind'].' / Evidence ID: '.$source['documentId'],
            'Company: '.$source['companyId'].' / Partner: '.$source['partnerId'],
            'Source: '.$source['sourceKind'].' / ID '.$source['sourceId'],
            'Plan: '.$source['reference'].' / Date: '.$source['date'],
            'Journal ID: '.$source['journalId'],
            'Plan hash: '.$source['planSnapshot'],
            'Journal hash: '.$source['journalFingerprint'],
            'Gross cents: '.$source['grossCents'],
            'Net cents: '.($source['netCents']??'not calculated').' / Tax cents: '.($source['taxCents']??'not calculated'),
            'Correction line count: '.count($source['lines']),
            'No bank confirmation, tax filing, stock movement or actual invoice.'];
        return $this->renderEvidencePdf($lines);
    }

    private function renderEvidencePdf(array $lines): string
    {
        $stream="BT /F1 10 Tf 36 790 Td 16 TL\n";
        foreach ($lines as $i=>$line) {
            $stream.=($i===0?'':"T*\n").'('.$line.") Tj\n";
        }
        $stream.="ET\n";
        $objects=[
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."endstream",
        ];
        $pdf="%PDF-1.4\n";$offsets=[];
        foreach ($objects as $i=>$object) {
            $offsets[]=strlen($pdf);$pdf.=($i+1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref=strlen($pdf);$pdf.="xref\n0 6\n0000000000 65535 f \n";
        foreach ($offsets as $offset) $pdf.=sprintf("%010d 00000 n \n",$offset);
        return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    private function archiveState(int $company,int $actor,string $kind,int $id,bool $write): array
    {
        $source=match($kind) {
            'issued_invoice'=>app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class)->archiveSourceProof($company,$actor,$id,$write),
            'adjustment_document'=>app(SyntheticCommercialAdjustmentPlans::class)->adjustmentDocumentProof($company,$actor,$id,$write),
            default=>app(SyntheticCommercialDocumentChain::class)->archiveSourceProof($company,$actor,$kind,$id,$write),
        };
        $name='synthetic-archive-'.$kind.'-'.$id.'.pdf';
        $pdf=$kind==='adjustment_document'?$this->adjustmentPdf($source):$this->archivePdf($source);
        $body=['companyId'=>$company,'kind'=>$kind,'documentId'=>$id,'sourceFingerprint'=>$source['sourceFingerprint'],
            'name'=>$name,'sha256'=>hash('sha256',$pdf),'sizeBytes'=>strlen($pdf),'syntheticOnly'=>true,'sent'=>false];
        if ($kind==='adjustment_document') $body['adjustment']=$source;
        return [$body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR))],$pdf];
    }

    private function linkedArchive(int $company,array $proof,string $pdf): ?array
    {
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_commercial_archive')
            ->where('entity_id',$proof['kind'].'-'.$proof['documentId'])->where('event_type','synthetic_document.archive_linked')->limit(2)->get();
        $rows=DB::table('synthetic_documents')->where('company_id',$company)->where('original_name',$proof['name'])->limit(2)->get();
        if ($events->isEmpty() && $rows->isEmpty()) return null;
        if ($events->count()!==1 || $rows->count()!==1)
            throw new \DomainException('Ambiguous commercial archive.');
        $row=$rows->first();$event=$events->first();
        $meta=json_decode($event->metadata,true,16,JSON_THROW_ON_ERROR);
        if ($meta!==$proof+['archiveId'=>(int)$row->id] || (int)$event->actor_user_id!==(int)$row->created_by ||
            $row->mime!=='application/pdf' || $row->sha256!==$proof['sha256'] || (int)$row->size_bytes!==$proof['sizeBytes'])
            throw new \DomainException('Commercial archive proof changed.');
        $stored=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_document')
            ->where('entity_id',(string)$row->id)->where('event_type','synthetic_document.stored')->limit(2)->get();
        if ($stored->count()!==1 || (int)$stored->first()->actor_user_id!==(int)$row->created_by ||
            json_decode($stored->first()->metadata,true,16,JSON_THROW_ON_ERROR)!==['sha256'=>$proof['sha256'],'demo_only'=>true] ||
            $this->decode($row)!==$pdf)
            throw new \DomainException('Commercial archive integrity failed.');
        return $meta;
    }

    public function previewCommercialArchive(int $company,int $actor,string $kind,int $id): array
    {
        $this->archiveGate($company,$actor);
        return DB::transaction(function() use($company,$actor,$kind,$id) {
            [$proof,$pdf]=$this->archiveState($company,$actor,$kind,$id,false);
            $link=$this->linkedArchive($company,$proof,$pdf);
            if ($kind==='quote_released' && $link===null && DB::table('quotes')->where('company_id',$company)->where('id',$id)->value('status')==='synthetic_accepted')
                throw new \DomainException('Historical archive not found.');
            return $proof+['archiveId'=>$link['archiveId']??null];
        },1);
    }

    public function archiveCommercial(int $company,int $actor,string $kind,int $id,string $expected): array
    {
        $this->archiveGate($company,$actor);
        return DB::transaction(function() use($company,$actor,$kind,$id,$expected) {
            [$proof,$pdf]=$this->archiveState($company,$actor,$kind,$id,true);
            if (!hash_equals($proof['snapshot'],$expected)) throw new \DomainException('Archive preview changed.');
            $prior=$this->linkedArchive($company,$proof,$pdf);
            if ($prior!==null) return $prior+['replayed'=>true];
            $row=$this->storePayload($actor,$company,$proof['name'],'application/pdf',$pdf);
            $result=$proof+['archiveId'=>$row['id']];
            DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_commercial_archive',
                'entity_id'=>$kind.'-'.$id,'event_type'=>'synthetic_document.archive_linked','created_at'=>now(),
                'metadata'=>json_encode($result,JSON_THROW_ON_ERROR)]);
            return $result+['replayed'=>false];
        },1);
    }

    /** Internal read only; never returns bytes if source or evidence no longer matches. */
    public function readCommercialArchive(int $company,int $actor,string $kind,int $id): string
    {
        $this->archiveGate($company,$actor);
        return DB::transaction(function() use($company,$actor,$kind,$id) {
            [$proof,$pdf]=$this->archiveState($company,$actor,$kind,$id,false);
            if ($this->linkedArchive($company,$proof,$pdf)===null) throw new \DomainException('Archive not found.');
            return $pdf;
        },1);
    }
}
