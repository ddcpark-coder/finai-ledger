<?php

namespace App\Application\Sp01;

use App\Application\Integrations\CompanyWorkflowAccess;
use DomainException;
use Illuminate\Support\Facades\DB;

final class DocumentRegister
{
    private function code(mixed $code): string
    {
        if (!is_string($code) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$code)) {
            throw new DomainException('Invalid document identifier.');
        }
        return $code;
    }

    public function run(int $company, int $actor, array $input, string $action): array
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_commerce_staging_enabled',false) ||
            !in_array($action,['sp01.documents','sp01.document','sp01.annotate'],true)) {
            throw new DomainException('Document register disabled.');
        }
        return DB::transaction(function () use ($company,$actor,$input,$action) {
            CompanyWorkflowAccess::requirePermission($company,$actor,'orders.read');
            $archives = DB::table('sp01_archives')->where('company_id',$company);
            if ($action === 'sp01.documents') {
                $cursor = filter_var($input['after_id'] ?? 0,FILTER_VALIDATE_INT);
                if ($cursor === false || $cursor < 0) {
                    throw new DomainException('Invalid document cursor.');
                }
                if (($input['q'] ?? '') !== '') {
                    $term = strtolower($this->code($input['q']));
                    $archives->whereRaw('instr(lower(document), ?) > 0',[$term]);
                }
                // Do not load a page of multi-megabyte snapshots into memory.
                $ids = (clone $archives)->where('id','>',$cursor)->orderBy('id')->limit(21)->pluck('id');
                $items = [];
                foreach ($ids->take(20) as $id) {
                    $row = (clone $archives)->where('id',$id)->first();
                    $items[] = $this->read($row,false);
                    unset($row);
                }
                return ['items'=>$items,'next_cursor'=>count($ids)>20 ? $items[19]['id'] : null];
            }

            $document = $this->code($input['document'] ?? null);
            if ($action === 'sp01.annotate') {
                CompanyWorkflowAccess::requirePermission($company,$actor,'orders.write');
                $archives->lockForUpdate();
            }
            $row = $archives->where('document',$document)->first();
            if (!$row || $row->document !== $document) {
                throw new DomainException('Unknown document.');
            }
            $result = $this->read($row,true);
            if ($action === 'sp01.document') {
                return $result;
            }
            $key = $this->code($input['key'] ?? null);
            $note = $input['note'] ?? null;
            $expected = $input['version'] ?? null;
            if (!is_int($expected) || $expected < 0 || !is_string($note) ||
                !preg_match('/^.{1,500}$/usD',$note) || !preg_match('/\S/u',$note) ||
                preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$note)) {
                throw new DomainException('Invalid QA note.');
            }
            foreach ($result['notes'] as $old) {
                if (strcasecmp($old['key'],$key) === 0) {
                    if ($old['key'] !== $key || $old['note'] !== $note ||
                        $old['actor'] !== $actor || $old['version'] !== $expected + 1) {
                        throw new DomainException('Note key conflict.');
                    }
                    return $result;
                }
            }
            if ($expected !== $result['version']) {
                throw new DomainException('Refresh document before annotating.');
            }
            $version = $expected + 1;
            $entry = compact('version','key','note','actor') + ['created_at'=>now()->toIso8601String()];
            $digest = $this->digest($row,$row->note_head ?? $row->digest,$entry);
            DB::table('sp01_document_notes')->insert([
                'company_id'=>$company,'archive_id'=>$row->id,'actor_id'=>$actor,'version'=>$version,
                'note_key'=>$key,'note'=>$note,'digest'=>$digest,'created_at'=>$entry['created_at'],
            ]);
            $updated = DB::table('sp01_archives')->where('company_id',$company)->where('id',$row->id)
                ->where('note_version',$expected)->update(['note_version'=>$version,'note_head'=>$digest]);
            if ($updated !== 1) {
                throw new DomainException('Concurrent annotation.');
            }
            $result['version'] = $version;
            $result['notes'][] = $entry + compact('digest');
            return $result;
        });
    }

    private function digest(object $row, string $previous, array $entry): string
    {
        return hash('sha256',json_encode([(int)$row->company_id,(int)$row->id,$row->document,
            $previous,$entry],JSON_THROW_ON_ERROR));
    }

    private function read(object $row, bool $detail): array
    {
        if (!hash_equals($row->digest,hash('sha256',$row->snapshot))) {
            throw new DomainException('Damaged document.');
        }
        $snapshot = json_decode($row->snapshot,true,32);
        if (($snapshot['company'] ?? null) !== (int)$row->company_id ||
            ($snapshot['actor'] ?? null) !== (int)$row->actor_id ||
            ($snapshot['document'] ?? null) !== $row->document) {
            throw new DomainException('Document context mismatch.');
        }
        $notes = [];
        $head = null;
        $version = 0;
        $rows = DB::table('sp01_document_notes')->where('company_id',$row->company_id)
            ->where('archive_id',$row->id)->orderBy('version')->get();
        foreach ($rows as $item) {
            $entry = ['version'=>++$version,'key'=>$item->note_key,'note'=>$item->note,
                'actor'=>(int)$item->actor_id,'created_at'=>$item->created_at];
            $head = $this->digest($row,$head ?? $row->digest,$entry);
            if ($version !== (int)$item->version || !hash_equals($head,$item->digest)) {
                throw new DomainException('Damaged note history.');
            }
            if ($detail) {
                $notes[] = $entry + ['digest'=>$head];
            }
        }
        if ($head !== $row->note_head || $version !== (int)$row->note_version) {
            throw new DomainException('Incomplete note history.');
        }
        return ['id'=>(int)$row->id,'document'=>$row->document,'digest'=>$row->digest,
            'created_at'=>$row->created_at,'version'=>$version] + ($detail ? compact('snapshot','notes') : []);
    }
}
