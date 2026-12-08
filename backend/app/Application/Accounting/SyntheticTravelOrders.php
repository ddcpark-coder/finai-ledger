<?php

namespace App\Application\Accounting;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Explicit approved-order QA path; does not change the existing standalone claim workflow. */
final class SyntheticTravelOrders
{
    public function __construct(private readonly SyntheticLedgerReports $reports,
        private readonly SyntheticTravelClaims $claims) {}

    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic travel order.');
    }

    private function date(string $s): \DateTimeImmutable
    {
        $this->require((bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return new \DateTimeImmutable($s,new \DateTimeZone('UTC'));
    }

    private function hash(array $p): string
    {
        return hash('sha256',json_encode($p,JSON_THROW_ON_ERROR));
    }

    private function authorize(int $company,int $actor,int $year,string $date,string $permission): array
    {
        $r=$this->reports->preview($company,$actor,$year,$date,$date);
        $this->require(Schema::hasTable('qa_travel_orders') && Schema::hasTable('qa_travel_claims') &&
            Schema::hasTable('qa_travel_receipts'));
        $this->require(DB::table('company_user as m')->join('permission_role as pr','pr.role_id','=','m.role_id')
            ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
            ->where('m.user_id',$actor)->where('m.status','active')->where('p.key',$permission)->exists());
        return $r;
    }

    private function audit(int $company,int $actor,string $event,string $ref,array $metadata,bool $write=false): bool
    {
        $data=['company_id'=>$company,'actor_user_id'=>$actor,'event_type'=>$event,
            'entity_type'=>'synthetic_travel_order','entity_id'=>$ref,'metadata'=>json_encode($metadata,JSON_THROW_ON_ERROR)];
        if ($write) {DB::table('audit_logs')->insert($data+['created_at'=>now()]);return true;}
        return DB::table('audit_logs')->where($data)->count()===1;
    }

    public function request(int $company,int $actor,int $year,array $input,string $action='preview',?string $expected=null): array
    {
        $keys=['reference','requestedDate','start','end','destinationToken','purposeToken','maxDistanceMeters','budgetCents'];
        $this->require(count($keys)===count($input) && array_diff($keys,array_keys($input))===[] &&
            in_array($action,['preview','request'],true) && ($action==='preview'?$expected===null:is_string($expected)));
        foreach (array_slice($keys,0,6) as $k) $this->require(is_string($input[$k]));
        $d=$this->date($input['requestedDate']);$start=$this->date($input['start']);$end=$this->date($input['end']);
        $days=(int)$start->diff($end)->format('%r%a')+1;
        $this->require($d<$start && $days>=1 && $days<=30 &&
            (bool)preg_match('/^SYN-TRIP-[1-9][0-9]{0,11}$/D',$input['reference']) &&
            (bool)preg_match('/^SYN-DEST-[1-9][0-9]{0,11}$/D',$input['destinationToken']) &&
            (bool)preg_match('/^SYN-PURPOSE-[1-9][0-9]{0,11}$/D',$input['purposeToken']) &&
            is_int($input['maxDistanceMeters']) && $input['maxDistanceMeters']>=0 && $input['maxDistanceMeters']<=10_000_000 &&
            is_int($input['budgetCents']) && $input['budgetCents']>0 && $input['budgetCents']<=100_000_000);
        return DB::transaction(function() use($company,$actor,$year,$input,$keys,$action,$expected) {
            $this->authorize($company,$actor,$year,$input['requestedDate'],'projects.time');
            $this->authorize($company,$actor,$year,$input['end'],'projects.time');
            $canonical=[];foreach ($keys as $k) $canonical[$k]=$input[$k];
            $p=['companyId'=>$company,'claimantId'=>$actor,'yearId'=>$year,'input'=>$canonical,
                'syntheticOnly'=>true,'paymentAllowed'=>false];
            $hash=$this->hash($p);$ref=$input['reference'];
            $row=DB::table('qa_travel_orders')->where('company_id',$company)->where('reference',$ref)->first();
            if ($row!==null) {
                $this->require($action==='request' && hash_equals($hash,$expected) && $row->snapshot===$hash &&
                    json_decode($row->plan,true,32,JSON_THROW_ON_ERROR)===$p &&
                    (int)$row->claimant_id===$actor && $row->status==='requested' && $row->decider_id===null &&
                    $row->decision_date===null && $row->claim_id===null &&
                    $this->audit($company,$actor,'synthetic_travel_order.requested',$ref,['snapshot'=>$hash]));
                return $p+['orderId'=>(int)$row->id,'snapshot'=>$hash,'replayed'=>true];
            }
            $this->require(DB::table('qa_travel_orders')->where('company_id',$company)->count()<100 &&
                !DB::table('qa_travel_claims')->where('company_id',$company)->where('reference',$ref)->exists());
            if ($action==='preview') return $p+['snapshot'=>$hash];
            $this->require(hash_equals($hash,$expected));
            $id=DB::table('qa_travel_orders')->insertGetId(['company_id'=>$company,'claimant_id'=>$actor,
                'reference'=>$ref,'status'=>'requested','snapshot'=>$hash,'plan'=>json_encode($p,JSON_THROW_ON_ERROR),
                'created_at'=>now(),'updated_at'=>now()]);
            $this->audit($company,$actor,'synthetic_travel_order.requested',$ref,['snapshot'=>$hash],true);
            return $p+['orderId'=>$id,'snapshot'=>$hash,'replayed'=>false];
        });
    }

    private function load(int $company,int $year,int $id): array
    {
        $row=DB::table('qa_travel_orders')->where('company_id',$company)->where('id',$id)->first();
        $this->require($row!==null);
        $p=json_decode($row->plan,true,32,JSON_THROW_ON_ERROR);
        $this->require(is_array($p) && $this->hash($p)===$row->snapshot && $p['companyId']===$company &&
            $p['yearId']===$year && $p['claimantId']===(int)$row->claimant_id && $p['input']['reference']===$row->reference &&
            $this->audit($company,(int)$row->claimant_id,'synthetic_travel_order.requested',$row->reference,['snapshot'=>$row->snapshot]));
        return [$row,$p];
    }

    private function decisionMetadata(string $hash,string $decision,string $date): array
    {
        return ['snapshot'=>$hash,'decision'=>$decision,'decisionDate'=>$date];
    }

    public function decide(int $company,int $actor,int $year,int $id,string $date,string $decision,string $expected): array
    {
        $this->date($date);$this->require(in_array($decision,['approved','rejected'],true));
        return DB::transaction(function() use($company,$actor,$year,$id,$date,$decision,$expected) {
            $this->authorize($company,$actor,$year,$date,'procurement.approve');
            [$row,$p]=$this->load($company,$year,$id);
            $this->require($actor!==(int)$row->claimant_id && hash_equals($row->snapshot,$expected) &&
                $date>=$p['input']['requestedDate'] && $date<$p['input']['start'] && $row->claim_id===null &&
                !DB::table('qa_travel_claims')->where('company_id',$company)->where('reference',$row->reference)->exists());
            $meta=$this->decisionMetadata($expected,$decision,$date);
            if ($row->status===$decision) {
                $this->require((int)$row->decider_id===$actor && $row->decision_date===$date &&
                    $this->audit($company,$actor,'synthetic_travel_order.decided',$row->reference,$meta));
                return ['orderId'=>$id,'status'=>$decision,'snapshot'=>$expected,'replayed'=>true];
            }
            $this->require($row->status==='requested' && $row->decider_id===null && $row->decision_date===null);
            DB::table('qa_travel_orders')->where('id',$id)->where('company_id',$company)
                ->update(['status'=>$decision,'decider_id'=>$actor,'decision_date'=>$date,'updated_at'=>now()]);
            $this->audit($company,$actor,'synthetic_travel_order.decided',$row->reference,$meta,true);
            return ['orderId'=>$id,'status'=>$decision,'snapshot'=>$expected,'replayed'=>false];
        });
    }

    public function claim(int $company,int $actor,int $year,int $id,array $input,string $action='preview',?string $expected=null): array
    {
        $this->require(is_string($input['end']??null) && in_array($action,['preview','submit'],true) &&
            ($action==='preview'?$expected===null:is_string($expected)));
        return DB::transaction(function() use($company,$actor,$year,$id,$input,$action,$expected) {
            $this->authorize($company,$actor,$year,$input['end'],'projects.time');
            [$row,$p]=$this->load($company,$year,$id);$order=$p['input'];
            $this->require($row->status==='approved' && (int)$row->claimant_id===$actor && $row->decider_id!==null &&
                (int)$row->decider_id!==$actor && $row->decision_date>=$order['requestedDate'] && $row->decision_date<$order['start'] &&
                $this->audit($company,(int)$row->decider_id,'synthetic_travel_order.decided',$row->reference,
                    $this->decisionMetadata($row->snapshot,'approved',$row->decision_date)) &&
                ($input['reference']??null)===$row->reference && ($input['start']??null)===$order['start'] &&
                $input['end']===$order['end'] && is_int($input['distanceMeters']??null) &&
                $input['distanceMeters']<=$order['maxDistanceMeters']);
            if ($row->claim_id!==null) {
                $this->require($action==='submit');
                $stored=DB::table('qa_travel_claims')->where('company_id',$company)->where('id',$row->claim_id)->first();
                $this->require($stored!==null);
                $claim=$this->claims->submit($company,$actor,$year,$input,'submit',$stored->snapshot);
            } else {
                $claim=$this->claims->submit($company,$actor,$year,$input);
            }
            $this->require($claim['totalCents']<=$order['budgetCents'] && $claim['advancedCents']<=$order['budgetCents'] &&
                ($claim['advanceEvidence']===null || $claim['advanceEvidence']['postingDate']>=$row->decision_date));
            $body=['orderId'=>$id,'orderSnapshot'=>$row->snapshot,'decisionDate'=>$row->decision_date,
                'deciderId'=>(int)$row->decider_id,'claimSnapshot'=>$claim['snapshot'],'totalCents'=>$claim['totalCents'],
                'budgetCents'=>$order['budgetCents'],'syntheticOnly'=>true,'postingAllowed'=>false];
            $hash=$this->hash($body);
            if ($action==='preview') return $body+['snapshot'=>$hash,'claim'=>$claim];
            $this->require(hash_equals($hash,$expected));
            if ($row->claim_id!==null) {
                $this->require((int)$row->claim_id===$claim['claimId'] &&
                    $this->audit($company,$actor,'synthetic_travel_order.claim_linked',$row->reference,['snapshot'=>$hash]));
                return $body+['snapshot'=>$hash,'claimId'=>$claim['claimId'],'replayed'=>true];
            }
            $claim=$this->claims->submit($company,$actor,$year,$input,'submit',$claim['snapshot']);
            DB::table('qa_travel_orders')->where('id',$id)->where('company_id',$company)->update(['claim_id'=>$claim['claimId'],'updated_at'=>now()]);
            $this->audit($company,$actor,'synthetic_travel_order.claim_linked',$row->reference,['snapshot'=>$hash],true);
            return $body+['snapshot'=>$hash,'claimId'=>$claim['claimId'],'replayed'=>false];
        });
    }
}
