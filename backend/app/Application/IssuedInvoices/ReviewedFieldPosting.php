<?php

namespace App\Application\IssuedInvoices;

use App\Application\Accounting\LedgerPostingGuard;
use App\Application\Documents\SyntheticReceiptSync;
use Illuminate\Support\Facades\DB;

/** Application-only QA. Caller holds the transaction through posting. */
final class ReviewedFieldPosting
{
    public function preview(int $company, int $actor, string $document, int $id): array
    {
        abort_unless(DB::transactionLevel()>0 && app()->environment(['local','testing'])
            && DB::connection()->getDriverName()==='sqlite' && DB::connection()->getDatabaseName()===':memory:',404);
        abort_unless(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first(),403);
        LedgerPostingGuard::requireWriter($company,$actor);
        abort_unless(DB::table('users')->where('id',$actor)->whereNotNull('two_factor_confirmed_at')->exists(),403);
        $proof=app(SyntheticPolicyInvoiceIssue::class)->archiveSourceProof($company,$actor,$id,false);
        $invoice=DB::table('issued_invoices')->where('company_id',$company)->where('id',$id)->lockForUpdate()->first();
        abort_if(in_array($actor,[(int)$invoice->issued_by,(int)$invoice->created_by],true),403);

        $source=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','issued_invoice')
            ->where('entity_id',(string)$id)->where('event_type','synthetic_issued_invoice.source_linked')->sole();
        $meta=json_decode($source->metadata,true,16,JSON_THROW_ON_ERROR);
        $delivery=$meta['deliveryNoteId'];
        $links=DB::table('audit_logs')->where('company_id',$company)->where('entity_type','delivery_note')
            ->where('entity_id',(string)$delivery)->where('event_type','synthetic_receipt.delivery_linked')->limit(2)->get();
        abort_unless(count($links)===1,409);
        $link=$links->first();
        $reviewer=(int)$link->actor_user_id;
        abort_if($actor===$reviewer,403);
        $binding=json_decode($link->metadata,true,16,JSON_THROW_ON_ERROR);
        abort_unless(($binding['document_id']??null)===$document && ($binding['delivery_id']??null)===$delivery
            && ($binding['source_fingerprint']??null)===$meta['sourceFingerprint'],409);
        // Recheck the original reviewer's current license, receipt revision and source.
        $current=app(SyntheticReceiptSync::class)->reviewedDelivery($reviewer,$company,$document,null);
        foreach (['company_id','document_id','version','client_event_id','delivery_id','delivery_number',
            'payload_sha256','source_fingerprint','quantities','units'] as $key) {
            abort_unless(($binding[$key]??null)===($current[$key]??null),409);
        }

        $accounts=[];
        foreach (['receivable'=>'9104','revenue'=>'9105','vat'=>'9106'] as $name=>$code) {
            $rows=DB::table('accounts')->where('company_id',$company)->where('code',$code)
                ->where('type','synthetic')->where('active',true)->where('postable',true)->lockForUpdate()->limit(2)->get();
            abort_unless(count($rows)===1,409);
            $accounts[$name]=['code'=>$code,'id'=>(int)$rows->first()->id];
        }
        $periods=DB::table('accounting_periods as p')->join('fiscal_years as y','y.id','=','p.fiscal_year_id')
            ->where('y.company_id',$company)->where('p.starts_on','<=',$invoice->issue_date)
            ->where('p.ends_on','>=',$invoice->issue_date)->select('p.*')->limit(2)->get();
        abort_unless(count($periods)===1,409);
        $p=$periods->first();
        LedgerPostingGuard::openPeriod($company,(int)$p->fiscal_year_id,(int)$p->id);
        $preview=['company'=>$company,'actor'=>$actor,'document'=>$document,'delivery'=>$delivery,
            'receipt_version'=>$current['version'],'receipt_digest'=>$current['payload_sha256'],
            'invoice'=>$id,'number'=>$invoice->number,'net'=>$invoice->net_amount,'vat'=>$invoice->tax_amount,
            'gross'=>$invoice->gross_amount,'currency'=>'EUR','accounts'=>$accounts,'period'=>(int)$p->id,
            'source'=>$proof['sourceFingerprint']];
        return $preview+['snapshot'=>hash('sha256',json_encode([$preview,$binding,$p],JSON_THROW_ON_ERROR))];
    }
}
