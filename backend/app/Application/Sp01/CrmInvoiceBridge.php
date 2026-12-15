<?php
declare(strict_types=1);
namespace App\Application\Sp01;

use App\Application\CRM\CrmQaDatabase;
use App\Application\Integrations\CompanyWorkflowAccess;
use App\Application\IssuedInvoices\SyntheticPolicyInvoiceIssue;
use App\Domain\Accounting\BalanceCalculator;
use Illuminate\Support\Facades\{DB,Schema};
use DomainException;

/** Isolated CRM only. The caller cannot supply price, tax, partner or stock overrides. */
final class CrmInvoiceBridge
{
    private function check(bool $ok): void
    {
        if (!$ok) throw new DomainException('CRM invoice and delivery evidence required.');
    }

    public static function available(): bool
    {
        return CrmQaDatabase::allowed() && config('finai.synthetic_commerce_staging_enabled',false)
            && config('finai.synthetic_crm_persistence_enabled',false)
            && config('finai.synthetic_issued_invoice_policy_enabled',false)
            && config('finai.synthetic_commercial_chain_enabled',false)
            && Schema::hasTable('sp02_postings') && Schema::hasTable('issued_invoices');
    }

    public function evidence(int $company,int $actor,int $invoiceId,string $period): array
    {
        $this->check(self::available() && $invoiceId>0 && DB::transactionLevel()>0);
        foreach (['crm.read','orders.read','ledger.read'] as $permission) {
            CompanyWorkflowAccess::requirePermission($company,$actor,$permission);
        }
        $proof=app(SyntheticPolicyInvoiceIssue::class)->crmIssuedProof($company,$invoiceId,$actor);
        $source=$proof['source'];
        $this->check(!$source['partial'] && count($source['items'])===1 &&
            substr($proof['issueDate'],0,7)===$period && substr($source['deliveryDate'],0,7)===$period);
        $item=$source['items'][0];
        $net=BalanceCalculator::toCents($source['totals']['net_amount']);
        $tax=BalanceCalculator::toCents($source['totals']['tax_amount']);
        $this->check($net>0 && $net===$item['quantity']*$item['unitCents'] &&
            $net===$source['crmSource']['valueCents'] &&
            $net+$tax===BalanceCalculator::toCents($source['totals']['gross_amount']));
        $this->check(!DB::table('journals')->where('company_id',$company)
            ->where('document_ref','SYN-CRM-INVOICE-'.$invoiceId)->lockForUpdate()->first());
        $this->check(!DB::table('open_items')->where('company_id',$company)
            ->where('reference','SYN-OI-'.$invoiceId)->lockForUpdate()->first());
        $stock='SP01:SP02CRM_'.$source['salesOrderId'];
        $row=DB::table('sp01_movements')->where('company_id',$company)->where('source',$stock)->lockForUpdate()->first();
        $this->check($row && $row->kind==='sale' && $row->status==='posted' &&
            (int)$row->quantity===$item['quantity'] && (int)$row->total_cents===$net &&
            substr($row->created_at,0,7)===$period);
        return ['input'=>['document'=>'SP02CRM_'.$invoiceId,'period'=>$period,'kind'=>'issued',
                'net_cents'=>$net,'tax_cents'=>$tax,'vat_bps'=>$item['taxPermille']*10],
            'proof'=>['invoice_id'=>$invoiceId,'invoice_number'=>$proof['invoiceNumber'],
                'issued_by'=>$proof['issuedBy'],'unit'=>$source['crmSource']['unitCode'],
                'quote_id'=>$source['quoteId'],'order_id'=>$source['salesOrderId'],
                'delivery_id'=>$source['deliveryNoteId'],'stock'=>$stock,
                'fingerprint'=>hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR))]];
    }

    public function import(int $company,int $actor,int $id,string $period): array
    {
        return DB::transaction(function () use ($company,$actor,$id,$period) {
            DB::table('companies')->where('id',$company)->lockForUpdate()->first();
            $data=$this->evidence($company,$actor,$id,$period);
            $this->check($actor!==$data['proof']['issued_by']);
            app(StockLedger::class)->reconcile($company,$actor);
            return app(FinanceBook::class)->run($company,$actor,$data['input'],'sp01.invoice')+['crm'=>$data['proof']];
        });
    }
}
