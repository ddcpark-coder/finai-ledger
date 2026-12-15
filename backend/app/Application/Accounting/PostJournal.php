<?php

namespace App\Application\Accounting;

use Illuminate\Support\Facades\DB;

final class PostJournal
{
    public function execute(int $journalId, int $userId): void
    {
        DB::transaction(function () use ($journalId, $userId): void {
            $journal = DB::table('journals')->lockForUpdate()->find($journalId);
            if (! $journal || $journal->status !== 'draft') {
                throw new \DomainException('Only draft journals can be posted.');
            }
            LedgerPostingGuard::requireWriter((int) $journal->company_id, $userId);
            if (preg_match('/^SYN-CRM-INVOICE-([0-9]+)$/D',(string)$journal->document_ref,$match) &&
                \Illuminate\Support\Facades\Schema::hasTable('sp02_postings') &&
                DB::table('sp01_invoices')->where('company_id',$journal->company_id)
                    ->where('document','SP02CRM_'.(int)$match[1])->lockForUpdate()->exists()) {
                throw new \DomainException('CRM invoice already assigned to integrated accounting.');
            }
            if (str_starts_with((string)$journal->number,'SYN-PROD-') ||
                str_starts_with((string)$journal->document_ref,'SYN-PROD-') ||
                $journal->description==='Synthetic production cost journal') {
                throw new \DomainException('Production QA journals require the dedicated completed-order workflow.');
            }
            // Reserved purchase QA documents cannot bypass source and separation-of-duty checks.
            if (preg_match('/^SYN-INV-96[0-9]{10}$/D',(string)$journal->number) ||
                str_starts_with((string)$journal->document_ref,'SYN-PUR-MATCH-') ||
                DB::table('audit_logs')->where('entity_type','synthetic_purchase_payable')
                    ->where('entity_id',(string)$journalId)->where('event_type','synthetic_purchase.journal_prepared')->exists()) {
                app(SyntheticOpenItemSettlement::class)->assertPurchasePostingAllowed($journal,$userId);
            }
            // Managed adjustment drafts require source verification and current internal approval.
            if (preg_match('/^SYN-ADJ-[0-9]{1,12}$/D',(string)$journal->number) ||
                str_starts_with((string)$journal->document_ref,'SYN-ADJ-PLAN-') ||
                DB::table('audit_logs')->where('entity_type','synthetic_adjustment_workflow')
                    ->where('entity_id',(string)$journalId)->where('event_type','synthetic_adjustment.prepared')->exists()) {
                app(\App\Application\Documents\SyntheticCommercialAdjustmentPlans::class)->assertAdjustmentPostingAllowed($journal,$userId);
            }
            if (str_starts_with((string)$journal->number,'SYN-ADV-REV-')) {
                throw new \DomainException('Managed advance reversal requires the dedicated storno workflow.');
            }
            if (str_starts_with((string)$journal->number,'SYN-COR-REV-') ||
                str_starts_with((string)$journal->document_ref,'SYN-COR-REV-')) {
                throw new \DomainException('Correction compensation requires its dedicated workflow.');
            }
            // Clearing must consume the advance and the receivable in the same posting transaction.
            $advanceClearing=null;
            if (str_starts_with((string)$journal->number,'SYN-ADV-CLR-') ||
                str_starts_with((string)$journal->document_ref,'SYN-ADV-CLR-') ||
                DB::table('audit_logs')->where('entity_type','synthetic_advance_clearing')
                    ->where('entity_id',(string)$journalId)->where('event_type','synthetic_advance.clearing_prepared')->exists()) {
                $advanceClearing=app(SyntheticOpenItemSettlement::class)->assertAdvanceClearingPostingAllowed($journal,$userId);
            }
            $period = LedgerPostingGuard::openPeriod(
                (int) $journal->company_id, (int) $journal->fiscal_year_id,
                (int) $journal->accounting_period_id
            );
            if ($journal->posting_date < $period->starts_on
                || $journal->posting_date > $period->ends_on) {
                throw new \DomainException('Posting date is outside the selected accounting period.');
            }

            LedgerPostingGuard::journalEntries((int) $journal->company_id, $journalId);
            $changed = DB::table('journals')->where('id', $journalId)
                ->where('company_id', $journal->company_id)
                ->where('status', 'draft')->update([
                    'status' => 'posted', 'posted_by' => $userId,
                    'posted_at' => now(), 'updated_at' => now(),
                ]);
            if ($changed !== 1) {
                throw new \DomainException('Concurrent journal posting was rejected.');
            }

            DB::table('audit_logs')->insert([
                'company_id' => $journal->company_id,
                'actor_user_id' => $userId,
                'event_type' => 'journal.posted',
                'entity_type' => 'journal',
                'entity_id' => (string) $journalId,
                'metadata' => json_encode([
                    'number' => $journal->number,
                    'period_id' => (int) $journal->accounting_period_id,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            if ($advanceClearing!==null) DB::table('audit_logs')->insert([
                'company_id'=>$journal->company_id,'actor_user_id'=>$userId,
                'entity_type'=>'synthetic_advance_clearing','entity_id'=>(string)$advanceClearing['itemId'],
                'event_type'=>'synthetic_advance.clearing_applied',
                'metadata'=>json_encode($advanceClearing['metadata'],JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
        }, 3);
    }
}
