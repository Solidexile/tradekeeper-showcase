<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Models\AuditLog;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\NumberSequence;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single entry point for writing to the general ledger.
 * - Entries must balance (debits = credits, in minor units).
 * - Closed fiscal periods are protected.
 * - Posted entries are immutable; corrections are made by reversal.
 */
final class JournalPoster
{
    private const ENTRY_SEQUENCE = 'journal_entry';

    public function post(
        string $orgId,
        string $entryDate,
        array $lines,
        string $sourceType = 'manual',
        ?string $sourceId = null,
        ?string $memo = null,
        ?string $userId = null,
    ): JournalEntry {
        $normalised = $this->normalise($lines);
        $this->assertBalanced($normalised);
        $this->assertPeriodOpen($orgId, $entryDate);

        return DB::transaction(function () use (
            $orgId, $entryDate, $normalised, $sourceType, $sourceId, $memo, $userId
        ): JournalEntry {
            $entry = JournalEntry::create([
                'org_id' => $orgId,
                'entry_number' => $this->nextEntryNumber($orgId),
                'entry_date' => $entryDate,
                'memo' => $memo,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'posted_at' => now(),
                'created_by' => $userId,
            ]);

            foreach ($normalised as $sequence => $line) {
                JournalLine::create([
                    'entry_id' => $entry->id,
                    'org_id' => $orgId,
                    'sequence' => $sequence,
                ] + $line);
            }

            return $entry->fresh('lines');
        });
    }

    public function reverse(
        JournalEntry $entry,
        ?string $reversalDate = null,
        ?string $memo = null,
        ?string $userId = null,
    ): JournalEntry {
        if ($entry->reversed_by_entry_id !== null) {
            throw new RuntimeException("Journal entry #{$entry->entry_number} has already been reversed.");
        }

        // Dated today by default so closed periods and past reports stay unchanged.
        $date = $reversalDate ?? now()->toDateString();

        $lines = $entry->lines->map(fn (JournalLine $line): array => [
            'account_id' => $line->account_id,
            'debit' => $line->credit,
            'credit' => $line->debit,
            'description' => $line->description,
            'party_id' => $line->party_id,
            'cost_centre_id' => $line->cost_centre_id,
            'currency' => $line->currency,
            'fx_rate' => $line->fx_rate,
            'currency_amount' => $line->currency_amount === null ? null : -$line->currency_amount,
        ])->all();

        return DB::transaction(function () use ($entry, $date, $lines, $memo, $userId): JournalEntry {
            $reversal = $this->post(
                orgId: $entry->org_id,
                entryDate: $date,
                lines: $lines,
                sourceType: $entry->source_type,
                sourceId: $entry->source_id,
                memo: $memo ?? "Reversal of journal entry #{$entry->entry_number}",
                userId: $userId,
            );

            $reversal->forceFill(['reverses_entry_id' => $entry->id])->save();
            $entry->forceFill(['reversed_by_entry_id' => $reversal->id])->save();

            AuditLog::record(
                entityType: 'JournalEntry',
                entityId: $entry->id,
                action: 'reversed',
                summary: "Entry #{$entry->entry_number} reversed by #{$reversal->entry_number}",
                after: ['reversed_by_entry_id' => $reversal->id, 'reversal_date' => $date],
            );

            return $reversal;
        });
    }

    private function normalise(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            $debit = (int) ($line['debit'] ?? 0);
            $credit = (int) ($line['credit'] ?? 0);

            // Negative amounts are flipped to the other side.
            if ($debit < 0) {
                $credit -= $debit;
                $debit = 0;
            }
            if ($credit < 0) {
                $debit -= $credit;
                $credit = 0;
            }

            if ($debit !== 0 && $credit !== 0) {
                throw new RuntimeException('A journal line cannot carry both a debit and a credit.');
            }
            if ($debit === 0 && $credit === 0) {
                continue;
            }

            $out[] = [
                'account_id' => $line['account_id'],
                'debit' => $debit,
                'credit' => $credit,
                'description' => $line['description'] ?? null,
                'party_id' => $line['party_id'] ?? null,
                'cost_centre_id' => $line['cost_centre_id'] ?? null,
                'currency' => $line['currency'] ?? null,
                'fx_rate' => $line['fx_rate'] ?? null,
                'currency_amount' => $line['currency_amount'] ?? null,
            ];
        }

        return $out;
    }

    private function assertBalanced(array $lines): void
    {
        if (count($lines) < 2) {
            throw new RuntimeException('A journal entry needs at least two lines.');
        }

        $debits = array_sum(array_column($lines, 'debit'));
        $credits = array_sum(array_column($lines, 'credit'));

        if ($debits !== $credits) {
            throw new RuntimeException(
                "Journal entry does not balance: debits {$debits}, credits {$credits}, out by "
                . ($debits - $credits) . ' minor units.'
            );
        }
    }

    private function assertPeriodOpen(string $orgId, string $entryDate): void
    {
        $period = FiscalPeriod::query()
            ->where('org_id', $orgId)
            ->whereDate('start_date', '<=', $entryDate)
            ->whereDate('end_date', '>=', $entryDate)
            ->first();

        if ($period?->status === 'closed') {
            throw new RuntimeException(
                "Cannot post to {$entryDate}: period \"{$period->name}\" "
                . "({$period->start_date->toDateString()} to {$period->end_date->toDateString()}) is closed."
            );
        }
    }

    /**
     * Gapless entry numbers per organisation. Locking a counter row (not MAX())
     * keeps concurrent postings from taking the same number, and works on PostgreSQL.
     */
    private function nextEntryNumber(string $orgId): int
    {
        $sequence = NumberSequence::withoutGlobalScopes()
            ->where('org_id', $orgId)
            ->where('doc_type', self::ENTRY_SEQUENCE)
            ->lockForUpdate()
            ->first();

        if ($sequence === null) {
            $sequence = NumberSequence::create([
                'org_id' => $orgId,
                'doc_type' => self::ENTRY_SEQUENCE,
                'prefix' => '',
                'padding' => 0,
                'next_number' => (int) JournalEntry::withoutGlobalScopes()
                    ->where('org_id', $orgId)
                    ->max('entry_number') + 1,
                'reset_yearly' => false,
            ]);
        }

        $number = $sequence->next_number;
        $sequence->increment('next_number');

        return $number;
    }
}
