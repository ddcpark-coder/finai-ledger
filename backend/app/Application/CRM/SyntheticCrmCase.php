<?php

namespace App\Application\CRM;

use Illuminate\Support\Facades\DB;

/** Existing CRM tables, disjoint synthetic markers, no communication transport. */
final class SyntheticCrmCase
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new \DomainException('Synthetic CRM case unavailable.');
    }

    private function transaction(int $company,int $actor,string $permission,callable $fn): mixed
    {
        $this->require(config('finai.synthetic_crm_persistence_enabled',false) && CrmQaDatabase::allowed());
        return DB::transaction(function() use($company,$actor,$permission,$fn) {
            $this->require(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first()!==null);
            $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
                ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
                ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
                ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
                ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
            return $fn();
        },1);
    }

    private function deal(int $company,string $dealId): object
    {
        $this->require(preg_match('/^SYN-CRM-[A-Z0-9-]{2,40}$/D',$dealId)===1);
        $d=DB::table('synthetic_crm_opportunities as d')->join('business_units as u','u.id','=','d.business_unit_id')
            ->where('d.company_id',$company)->where('d.deal_id',$dealId)->where('u.company_id',$company)->where('u.active',true)
            ->first(['d.*']);
        $this->require($d!==null && (int)$d->id>0 && (int)$d->value_cents>0);
        return $d;
    }

    private function partner(int $company,int $partner): void
    {
        $this->require(DB::table('partners')->where('company_id',$company)->where('id',$partner)
            ->where('name','Synthetic issued invoice partner')->where('status','active')->whereNull('tax_number')
            ->whereNull('vat_id')->whereNull('registration_number')->exists());
    }

    private function date(string $date): string
    {
        $this->require(preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$date)===1 &&
            checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)));
        return $date.' 00:00:00';
    }

    private function hash(array $data): string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }

    private function load(int $company,object $deal): array
    {
        $name='SYN-CRM-CASE-'.$deal->id;
        $leads=DB::table('crm_leads')->where('company_id',$company)->where('name',$name)->limit(2)->get();
        $this->require($leads->count()===1);
        $lead=$leads->first();$partner=(int)$lead->partner_id;$this->partner($company,$partner);
        $contact=DB::table('crm_contacts')->where('company_id',$company)->where('id',$lead->contact_id)->first();
        $this->require($lead->source==='synthetic_crm_qa' && $lead->status==='synthetic_qa' && $lead->notes===null &&
            $contact!==null && (int)$contact->partner_id===$partner && $contact->first_name==='Synthetic' &&
            $contact->last_name===$name && $contact->email===null && $contact->phone===null);
        $activities=DB::table('crm_activities')->where('lead_id',$lead->id)->orderBy('id')->limit(51)->get();
        $communications=DB::table('crm_communications')->where('lead_id',$lead->id)->orderBy('id')->limit(51)->get();
        $this->require($activities->count()<=50 && $communications->count()<=50);
        foreach ([$activities,$communications] as $rows) foreach ($rows as $row)
            $this->require((int)$row->company_id===$company && (int)$row->partner_id===$partner &&
                (int)$row->contact_id===(int)$contact->id && $row->opportunity_id===null &&
                $row->subject==='SYN-CRM-CASE-'.$deal->id);
        foreach ($activities as $a)
            $this->require(in_array($a->type,['synthetic_call','synthetic_meeting','synthetic_task'],true) &&
                in_array($a->status,['open','completed'],true) && $a->description===null &&
                ($a->status==='completed')===($a->completed_at!==null));
        foreach ($communications as $c)
            $this->require(in_array($c->channel,['synthetic_call','synthetic_email','synthetic_meeting'],true) &&
                in_array($c->direction,['incoming','outgoing'],true) && $c->summary===null && $c->external_message_id===null);
        return ['companyId'=>$company,'dealId'=>$deal->deal_id,'dealRowId'=>(int)$deal->id,'partnerId'=>$partner,
            'contact'=>(array)$contact,'lead'=>(array)$lead,'activities'=>$activities->map(fn($r)=>(array)$r)->all(),
            'communications'=>$communications->map(fn($r)=>(array)$r)->all()];
    }

    private function verified(int $company,object $deal): array
    {
        $data=$this->load($company,$deal);
        $events=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','synthetic_crm_case')
            ->where('entity_id',(string)$data['lead']['id'])->where('event_type','synthetic_crm.case_saved')->orderBy('id')->limit(152)->get();
        $this->require($events->count()>=1 && $events->count()<=151);
        $prior=null;$previous=null;$revision=0;
        foreach ($events as $event) {
            $p=json_decode($event->metadata,true,16,JSON_THROW_ON_ERROR);
            $this->require(($p['revision']??null)===++$revision && ($p['previous']??null)===$prior &&
                ($p['dealId']??null)===$deal->deal_id && is_string($p['snapshot']??null) &&
                preg_match('/^[a-f0-9]{64}$/D',$p['snapshot'])===1);
            $previous=$prior;$prior=$p['snapshot'];
        }
        $this->require($prior===$this->hash(['data'=>$data,'revision'=>$revision,'previous'=>$previous]));
        return $data+['revision'=>$revision,'snapshot'=>$prior,'syntheticOnly'=>true,'sent'=>false];
    }

    private function save(int $company,int $actor,object $deal,int $revision,?string $previous): array
    {
        $data=$this->load($company,$deal);$snapshot=$this->hash(['data'=>$data,'revision'=>$revision,'previous'=>$previous]);
        DB::table('audit_logs')->insert(['company_id'=>$company,'actor_user_id'=>$actor,'entity_type'=>'synthetic_crm_case',
            'entity_id'=>(string)$data['lead']['id'],'event_type'=>'synthetic_crm.case_saved','created_at'=>now(),
            'metadata'=>json_encode(['dealId'=>$deal->deal_id,'revision'=>$revision,'previous'=>$previous,'snapshot'=>$snapshot],JSON_THROW_ON_ERROR)]);
        return $this->verified($company,$deal);
    }

    public function register(int $company,int $actor,string $dealId,int $partner): array
    {
        return $this->transaction($company,$actor,'crm.write',function() use($company,$actor,$dealId,$partner) {
            $d=$this->deal($company,$dealId);$this->partner($company,$partner);
            $name='SYN-CRM-CASE-'.$d->id;
            $this->require(!DB::table('crm_leads')->where('company_id',$company)->where('name',$name)->exists() &&
                !DB::table('crm_contacts')->where('company_id',$company)->where('first_name','Synthetic')->where('last_name',$name)->exists());
            $contact=DB::table('crm_contacts')->insertGetId(['company_id'=>$company,'partner_id'=>$partner,
                'first_name'=>'Synthetic','last_name'=>$name,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('crm_leads')->insert(['company_id'=>$company,'partner_id'=>$partner,'contact_id'=>$contact,
                'owner_user_id'=>$actor,'name'=>$name,'source'=>'synthetic_crm_qa','status'=>'synthetic_qa',
                'created_at'=>now(),'updated_at'=>now()]);
            return $this->save($company,$actor,$d,1,null);
        });
    }

    public function read(int $company,int $actor,string $dealId): array
    {
        return $this->transaction($company,$actor,'crm.read',fn()=>$this->verified($company,$this->deal($company,$dealId)));
    }

    /** Existing issued CRM proof, not a new invoice or payment service. */
    public function invoiceHistory(int $company,int $actor,string $dealId,int $invoiceId,string $asOf): array
    {
        return $this->transaction($company,$actor,'crm.read',function() use($company,$actor,$dealId,$invoiceId,$asOf) {
            $case=$this->verified($company,$this->deal($company,$dealId));
            $invoice=app(\App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue::class)->crmIssuedProof($company,$invoiceId,$actor);
            $this->require($invoice['source']['crmSource']['dealId']===$dealId &&
                $invoice['partnerId']===$case['partnerId'] &&
                $invoice['source']['crmSource']['dealRowId']===$case['dealRowId']);
            $settlement=app(\App\Application\Accounting\SyntheticOpenItemSettlement::class)->crmInvoiceSettlement($company,$actor,$invoiceId,$asOf);
            return ['companyId'=>$company,'dealId'=>$dealId,'caseSnapshot'=>$case['snapshot'],
                'caseRevision'=>$case['revision'],'activityCount'=>count($case['activities']),
                'communicationCount'=>count($case['communications']),'settlement'=>$settlement,
                'syntheticOnly'=>true,'sent'=>false,'postingAllowed'=>false,'paymentAllowed'=>false];
        });
    }

    /** Explicit append/complete, optimistic case-level revision and immutable audit. */
    public function change(int $company,int $actor,string $dealId,string $expected,string $action,string $kind,string $date,?int $activityId=null): array
    {
        $date=$this->date($date);
        return $this->transaction($company,$actor,'crm.write',function() use($company,$actor,$dealId,$expected,$action,$kind,$date,$activityId) {
            $d=$this->deal($company,$dealId);$s=$this->verified($company,$d);
            $this->require(hash_equals($s['snapshot'],$expected) && $s['revision']<151);
            $common=['company_id'=>$company,'partner_id'=>$s['partnerId'],'contact_id'=>$s['contact']['id'],
                'lead_id'=>$s['lead']['id'],'subject'=>'SYN-CRM-CASE-'.$d->id,'created_at'=>now(),'updated_at'=>now()];
            if ($action==='activity.add') {
                $this->require($activityId===null && in_array($kind,['synthetic_call','synthetic_meeting','synthetic_task'],true) && count($s['activities'])<50);
                DB::table('crm_activities')->insert($common+['type'=>$kind,'assigned_to'=>$actor,'status'=>'open','due_at'=>$date]);
            } elseif ($action==='communication.add') {
                $this->require($activityId===null && in_array($kind,['synthetic_call','synthetic_email','synthetic_meeting'],true) && count($s['communications'])<50);
                DB::table('crm_communications')->insert($common+['channel'=>$kind,'direction'=>'incoming','occurred_at'=>$date,'created_by'=>$actor]);
            } elseif ($action==='activity.complete' || $action==='activity.reschedule') {
                $this->require($kind==='' && $activityId!==null && $activityId>0);
                $row=DB::table('crm_activities')->where('company_id',$company)->where('lead_id',$s['lead']['id'])
                    ->where('id',$activityId)->where('status','open');
                $values=$action==='activity.complete'?['status'=>'completed','completed_at'=>$date]:['due_at'=>$date];
                $this->require($row->update($values+['updated_at'=>now()])===1);
            } else $this->require(false);
            return $this->save($company,$actor,$d,$s['revision']+1,$s['snapshot']);
        });
    }
}
