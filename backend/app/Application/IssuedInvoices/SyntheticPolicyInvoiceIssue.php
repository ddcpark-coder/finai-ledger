<?php

namespace App\Application\IssuedInvoices;

use App\Domain\Documents\DocumentApprovalPolicy;
use App\Domain\IssuedInvoices\IssuedInvoiceValidator;
use Illuminate\Support\Facades\DB;

/** Application-only pilot. No public route, outbound delivery or ledger posting. */
final class SyntheticPolicyInvoiceIssue
{
    public function __construct(private IssueInvoice $issue) {}

    public function guard(int $companyId,int $actorId,string $permission): void
    {
        if (!app()->environment('local','testing') ||
            !config('finai.synthetic_issued_invoice_policy_enabled',false))
            throw new \DomainException('Synthetic invoice issue is disabled.');
        if (!DB::table('company_user as m')
            ->join('companies as c','c.id','=','m.company_id')
            ->join('users as u','u.id','=','m.user_id')
            ->join('roles as r','r.id','=','m.role_id')
            ->join('permission_role as pr','pr.role_id','=','r.id')
            ->join('permissions as p','p.id','=','pr.permission_id')
            ->where('m.company_id',$companyId)->where('m.user_id',$actorId)
            ->where('m.status','active')->where('c.active',true)->where('u.active',true)
            ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
            ->where(function($q): void {
                $q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at');
            })->exists()) throw new \DomainException('Invoice action not permitted.');
    }

    private function snapshot(int $companyId,int $invoiceId,int $actorId,string $permission): array
    {
        if (!DB::table('companies')->where('id',$companyId)->where('active',true)->lockForUpdate()->first())
            throw new \DomainException('Company unavailable.');
        // Establish the consistent read only after acquiring the company lock.
        $this->guard($companyId,$actorId,$permission);
        $policy=DocumentApprovalPolicy::forCompany($companyId);
        $invoice=DB::table('issued_invoices')->where('company_id',$companyId)
            ->where('id',$invoiceId)->lockForUpdate()->first();
        if (!$invoice || $invoice->status!=='draft' || $invoice->number!==null ||
            $invoice->journal_id!==null || $invoice->currency!=='EUR' ||
            !preg_match('/^SYN-OUT-[0-9]{1,12}$/D',(string)$invoice->external_ref) ||
            !DB::table('partners')->where('id',$invoice->partner_id)->where('company_id',$companyId)->exists())
            throw new \DomainException('Only linked synthetic drafts are allowed.');
        IssuedInvoiceValidator::assertReadyToIssue((array)$invoice);
        $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)
            ->orderBy('line_no')->limit(101)->lockForUpdate()->get();
        if ($lines->count()<1 || $lines->count()>100)
            throw new \DomainException('Invalid synthetic line count.');
        foreach ($lines as $line) {
            if ($line->description!=='Synthetic invoice line' || $line->tax_code_id!==null ||
                $line->revenue_account_id!==null || $line->cost_center_id!==null)
                throw new \DomainException('Non-synthetic invoice line.');
        }
        IssuedInvoiceValidator::assertTotals((array)$invoice,$lines->map(fn($l)=>(array)$l));
        $year=(int)substr((string)$invoice->issue_date,0,4);
        $sequence=DB::table('invoice_sequences')->where('company_id',$companyId)
            ->where('key','sales_invoice')->where('year',$year)->lockForUpdate()->first();
        if (!$sequence || $sequence->prefix!=='SYN-OUT-' || (int)$sequence->next_number<1 ||
            (int)$sequence->next_number>999999999999 || (int)$sequence->padding<1 || (int)$sequence->padding>12)
            throw new \DomainException('Dedicated synthetic sequence required.');
        return [
            'requiresApproval'=>DocumentApprovalPolicy::requiresApproval('issued_invoice',$policy['defaultMode'],$policy['overrides']),
            'policyVersion'=>$policy['version'],
            'snapshot'=>hash('sha256',json_encode([$policy,$invoice,$lines],JSON_THROW_ON_ERROR)),
        ];
    }

    public function preview(int $companyId,int $invoiceId,int $actorId): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(fn()=>$this->snapshot($companyId,$invoiceId,$actorId,'invoices.write'),1);
    }

    /** Approvers can inspect the exact snapshot independently of writer permission. */
    public function approvalPreview(int $companyId,int $invoiceId,int $actorId): array
    {
        $this->guard($companyId,$actorId,'invoices.approve');
        return DB::transaction(fn()=>$this->snapshot($companyId,$invoiceId,$actorId,'invoices.approve'),1);
    }

    public function approve(int $companyId,int $invoiceId,int $actorId,string $expected): void
    {
        $this->guard($companyId,$actorId,'invoices.approve');
        DB::transaction(function() use($companyId,$invoiceId,$actorId,$expected): void {
            $s=$this->snapshot($companyId,$invoiceId,$actorId,'invoices.approve');
            if (!$s['requiresApproval'] || !hash_equals($s['snapshot'],$expected))
                throw new \DomainException('Approval not required or draft changed.');
            $last=$this->lastApproval($companyId,$invoiceId);
            if ($last && (int)$last->actor_user_id===$actorId &&
                (json_decode($last->metadata,true)['snapshot']??null)===$expected)
                return;
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$actorId,
                'event_type'=>'synthetic_issued_invoice.approved','entity_type'=>'issued_invoice',
                'entity_id'=>(string)$invoiceId,'metadata'=>json_encode($s,JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
        },1);
    }

    private function lastApproval(int $companyId,int $invoiceId): ?object
    {
        return DB::table('audit_logs')->where('company_id',$companyId)
            ->where('entity_type','issued_invoice')->where('entity_id',(string)$invoiceId)
            ->where('event_type','synthetic_issued_invoice.approved')->orderByDesc('id')->first();
    }

    public function issue(int $companyId,int $invoiceId,int $actorId,string $expected): array
    {
        $this->guard($companyId,$actorId,'invoices.write');
        return DB::transaction(function() use($companyId,$invoiceId,$actorId,$expected): array {
            $s=$this->snapshot($companyId,$invoiceId,$actorId,'invoices.write');
            if (!hash_equals($s['snapshot'],$expected))
                throw new \DomainException('Invoice or policy changed.');
            if ($s['requiresApproval']) {
                $approval=$this->lastApproval($companyId,$invoiceId);
                if (!$approval || (json_decode($approval->metadata,true)['snapshot']??null)!==$expected)
                    throw new \DomainException('Current internal approval required.');
                $this->guard($companyId,(int)$approval->actor_user_id,'invoices.approve');
            }
            $this->issue->execute($invoiceId,$actorId);
            DB::table('audit_logs')->insert([
                'company_id'=>$companyId,'actor_user_id'=>$actorId,
                'event_type'=>'synthetic_issued_invoice.policy_issued','entity_type'=>'issued_invoice',
                'entity_id'=>(string)$invoiceId,'metadata'=>json_encode($s,JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
            return ['invoiceId'=>$invoiceId,'syntheticOnly'=>true,'status'=>'issued',
                'number'=>DB::table('issued_invoices')->where('company_id',$companyId)->where('id',$invoiceId)->value('number'),
                'sent'=>false,'posted'=>false];
        },1);
    }
}
