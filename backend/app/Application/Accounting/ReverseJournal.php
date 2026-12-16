<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\BalanceCalculator;
use Illuminate\Support\Facades\DB;

final class ReverseJournal
{
    public function execute(int $journalId, int $userId, string $reversalNumber,
        string $postingDate, ?string $managedSnapshot=null,
        ?\App\Application\Sp01\UnifiedJournal $batch=null): int
    {
        $reversalNumber = trim($reversalNumber);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $postingDate);
        if ($reversalNumber === '' || mb_strlen($reversalNumber) > 50
            || ! $date || $date->format('Y-m-d') !== $postingDate) {
            throw new \InvalidArgumentException('Invalid reversal number or date.');
        }
        return DB::transaction(function () use ($journalId, $userId,
            $reversalNumber, $postingDate, $managedSnapshot, $batch): int {
            $original = DB::table('journals')->lockForUpdate()->find($journalId);
            if (! $original || $original->status !== 'posted'
                || $original->reversal_of_id !== null) {
                throw new \DomainException('Only an original posted journal can be reversed.');
            }

            LedgerPostingGuard::requireWriter((int) $original->company_id, $userId);
            if ((str_starts_with((string)$original->number,'SP02-') ||
                str_starts_with((string)$original->document_ref,'SP02-') ||
                str_starts_with($reversalNumber,'SP02-')) &&
                !$batch?->consumeReversal($journalId,$userId,$reversalNumber,$postingDate)) {
                throw new \DomainException('Linked return and credit required.');
            }
            if (str_starts_with($reversalNumber,'SYN-PROD-') ||
                str_starts_with((string)$original->number,'SYN-PROD-') ||
                str_starts_with((string)$original->document_ref,'SYN-PROD-') ||
                $original->description==='Synthetic production cost journal') {
                throw new \DomainException('Production QA journal reversal is not implemented.');
            }
            // Reserved QA clearing requires its own current subledger evidence.
            $clearing=null;
            if (str_starts_with((string)$original->number,'SYN-ADV-CLR-') ||
                str_starts_with((string)$original->document_ref,'SYN-ADV-CLR-') ||
                DB::table('audit_logs')->where('entity_type','synthetic_advance_clearing')
                    ->where('entity_id',(string)$journalId)->where('event_type','synthetic_advance.clearing_prepared')->exists()) {
                $clearing=app(SyntheticOpenItemSettlement::class)->assertAdvanceClearingReversalAllowed(
                    $original,$userId,$reversalNumber,$postingDate,$managedSnapshot);
            } elseif ($managedSnapshot!==null || str_starts_with($reversalNumber,'SYN-ADV-REV-') ||
                str_starts_with($reversalNumber,'SYN-COR-REV-') ||
                str_starts_with((string)$original->number,'SYN-COR-REV-') ||
                str_starts_with((string)$original->document_ref,'SYN-COR-REV-') ||
                str_starts_with((string)$original->number,'SYN-ADJ-') ||
                str_starts_with((string)$original->document_ref,'SYN-ADJ-PLAN-') ||
                str_starts_with((string)$original->document_ref,'SYN-ADJ-SOURCE-') ||
                DB::table('audit_logs')->where('entity_type','synthetic_adjustment_workflow')
                    ->where('entity_id',(string)$journalId)->where('event_type','synthetic_adjustment.prepared')->exists()) {
                throw new \DomainException('Managed synthetic journal requires its dedicated reversal workflow.');
            }
            $period = LedgerPostingGuard::openPeriod(
                (int) $original->company_id, (int) $original->fiscal_year_id,
                (int) $original->accounting_period_id
            );
            if ($postingDate < $original->posting_date || $postingDate < $period->starts_on || $postingDate > $period->ends_on) {
                throw new \DomainException('Reversal posting date is outside the open accounting period.');
            }
            if (DB::table('journals')->where('company_id', $original->company_id)
                ->where('number', $reversalNumber)->exists()) {
                throw new \DomainException('Reversal number already exists in this company.');
            }

            $lines = LedgerPostingGuard::journalEntries(
                (int) $original->company_id, $journalId
            );
            foreach ($lines as $line) {
                if (($line->partner_id ?? null) !== null && ! DB::table('partners')
                    ->where('id', $line->partner_id)->where('company_id', $original->company_id)->exists()) {
                    throw new \DomainException('Foreign partner on journal reversal.');
                }
            }
            // The reversal must balance before any write, even if its source was edited.
            BalanceCalculator::assertBalanced(array_map(static fn ($line) => [
                'debit' => $line->credit, 'credit' => $line->debit,
            ], $lines));

            $reversalId = DB::table('journals')->insertGetId([
                'company_id' => $original->company_id,
                'fiscal_year_id' => $original->fiscal_year_id,
                'accounting_period_id' => $original->accounting_period_id,
                'number' => $reversalNumber,
                'posting_date' => $postingDate,
                'document_date' => $original->document_date,
                'document_ref' => $original->document_ref,
                'description' => 'STORNO: '.$original->description,
                'status' => 'posted',
                'reversal_of_id' => $original->id,
                'created_by' => $userId,
                'posted_by' => $userId,
                'posted_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($lines as $line) {
                $entry = [
                    'journal_id' => $reversalId,
                    'line_no' => $line->line_no,
                    'account_id' => $line->account_id,
                    'cost_center_id' => $line->cost_center_id,
                    'tax_code_id' => $line->tax_code_id,
                    'counterparty_ref' => $line->counterparty_ref,
                    'open_item_ref' => $line->open_item_ref,
                    'description' => $line->description,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                // The original accounting-core-only schema predates partner_id.
                if (property_exists($line, 'partner_id')) $entry['partner_id'] = $line->partner_id;
                DB::table('journal_entries')->insert($entry);
            }

            $changed = DB::table('journals')->where('id', $journalId)
                ->where('company_id', $original->company_id)
                ->where('status', 'posted')->update([
                    'status' => 'reversed', 'updated_at' => now(),
                ]);
            if ($changed !== 1) {
                throw new \DomainException('Original journal was already changed.');
            }

            DB::table('audit_logs')->insert([
                'company_id' => $original->company_id,
                'actor_user_id' => $userId,
                'event_type' => 'journal.reversed',
                'entity_type' => 'journal',
                'entity_id' => (string) $journalId,
                'metadata' => json_encode([
                    'reversal_journal_id' => $reversalId,
                    'number' => $reversalNumber,
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            if ($clearing!==null) DB::table('audit_logs')->insert([
                'company_id'=>$original->company_id,'actor_user_id'=>$userId,
                'entity_type'=>'synthetic_advance_clearing','entity_id'=>(string)$journalId,
                'event_type'=>'synthetic_advance.clearing_reversed',
                'metadata'=>json_encode(['plan'=>$clearing,'reversalJournalId'=>$reversalId],JSON_THROW_ON_ERROR),'created_at'=>now(),
            ]);
            return $reversalId;
        }, 3);
    }
}
