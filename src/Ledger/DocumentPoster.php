<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\JournalEntry;
use App\Services\Inventory\StockPoster;
use App\Services\Sales\CommissionService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Turns a sales document into a ledger entry.
 *
 *     Dr  Accounts receivable       total
 *         Cr  Income (per line)          net
 *         Cr  Tax payable (per tax)      tax
 *
 * Credit notes post the same entry with the sides swapped. Quotes and orders post nothing.
 */
final class DocumentPoster
{
    public function __construct(
        private readonly JournalPoster $journal,
    ) {}

    public function post(Document $document, ?string $userId = null): JournalEntry
    {
        if (! in_array($document->doc_type, ['invoice', 'credit_note'], true)) {
            throw new RuntimeException("A {$document->doc_type} does not post to the ledger.");
        }
        if ($document->journal_entry_id !== null) {
            throw new RuntimeException("Document {$document->number} is already posted.");
        }
        if ($document->voided_at !== null) {
            throw new RuntimeException("Document {$document->number} is void.");
        }

        $document->loadMissing(['lines.taxes', 'party']);

        if ($document->lines->isEmpty()) {
            throw new RuntimeException('Cannot post a document with no lines.');
        }

        $sign = $document->doc_type === 'credit_note' ? -1 : 1;
        $fxRate = (int) $document->fx_rate;
        $currency = $document->currency;
        $isForeign = $currency !== $document->organization->base_currency;
        $toBase = static fn (int $amount): int => Money::convert($amount, $fxRate);

        $lines = [];
        $creditTotal = 0;

        foreach ($document->lines as $line) {
            if ($line->line_net === 0 && $line->line_tax === 0) {
                continue;
            }

            $net = $toBase((int) $line->line_net);

            if ($net !== 0) {
                $creditTotal += $net;
                $lines[] = [
                    'account_id' => $line->income_account_id
                        ?? $this->systemAccountId($document->org_id, 'sales_income'),
                    'debit' => $sign > 0 ? 0 : $net,
                    'credit' => $sign > 0 ? $net : 0,
                    'description' => $line->description,
                    'party_id' => $document->party_id,
                    'cost_centre_id' => $line->cost_centre_id ?? $document->cost_centre_id,
                    'currency' => $isForeign ? $currency : null,
                    'fx_rate' => $isForeign ? $fxRate : null,
                    'currency_amount' => $isForeign ? $sign * (int) $line->line_net : null,
                ];
            }

            foreach ($line->taxes as $tax) {
                if ((int) $tax->amount === 0) {
                    continue;
                }

                $taxBase = $toBase((int) $tax->amount);
                $creditTotal += $taxBase;

                $lines[] = [
                    'account_id' => $tax->account_id
                        ?? $this->systemAccountId($document->org_id, 'tax_payable'),
                    'debit' => $sign > 0 ? 0 : $taxBase,
                    'credit' => $sign > 0 ? $taxBase : 0,
                    'description' => "{$tax->name} on {$line->description}",
                    'party_id' => $document->party_id,
                    'currency' => $isForeign ? $currency : null,
                    'fx_rate' => $isForeign ? $fxRate : null,
                    'currency_amount' => $isForeign ? $sign * (int) $tax->amount : null,
                ];
            }
        }

        // Converting line by line can drift a cent from the converted total.
        // The receivable is authoritative; the difference goes to exchange rounding.
        $receivable = $toBase((int) $document->total);
        $drift = $receivable - $creditTotal;

        if ($drift !== 0) {
            $lines[] = [
                'account_id' => $this->systemAccountId($document->org_id, 'exchange_rounding'),
                'debit' => $sign * $drift < 0 ? abs($drift) : 0,
                'credit' => $sign * $drift > 0 ? abs($drift) : 0,
                'description' => 'Currency rounding',
                'party_id' => $document->party_id,
            ];
        }

        // Receivable is a balance-sheet item, so it carries no cost centre.
        array_unshift($lines, [
            'account_id' => $this->systemAccountId($document->org_id, 'accounts_receivable'),
            'debit' => $sign > 0 ? $receivable : 0,
            'credit' => $sign > 0 ? 0 : $receivable,
            'description' => trim(($document->party->name ?? 'Customer') . ' ' . ($document->number ?? '')),
            'party_id' => $document->party_id,
            'currency' => $isForeign ? $currency : null,
            'fx_rate' => $isForeign ? $fxRate : null,
            'currency_amount' => $isForeign ? $sign * (int) $document->total : null,
        ]);

        return DB::transaction(function () use ($document, $lines, $userId): JournalEntry {
            $entry = $this->journal->post(
                orgId: $document->org_id,
                entryDate: $document->issue_date->toDateString(),
                lines: $lines,
                sourceType: $document->doc_type,
                sourceId: $document->id,
                memo: ucfirst(str_replace('_', ' ', $document->doc_type))
                    . " {$document->number} - " . ($document->party->name ?? ''),
                userId: $userId,
            );

            $document->forceFill([
                'journal_entry_id' => $entry->id,
                'status' => 'posted',
                'posted_at' => now(),
                'balance_due' => $document->total - $document->amount_paid,
            ])->save();

            return $entry;
        });
    }

    /**
     * Void a posted document: reverse its entry, return the stock at the cost it
     * left at, claw back commission, and keep the document on file as void.
     */
    public function void(
        Document $document,
        string $reason,
        ?string $reversalDate = null,
        ?string $userId = null,
    ): ?JournalEntry {
        if ($document->voided_at !== null) {
            throw new RuntimeException("Document {$document->number} is already void.");
        }
        if ($document->amount_paid !== 0) {
            throw new RuntimeException("Document {$document->number} has payments allocated. Unallocate them first.");
        }

        return DB::transaction(function () use ($document, $reason, $reversalDate, $userId): ?JournalEntry {
            $date = $reversalDate ?? now()->toDateString();

            $reversal = $document->journalEntry === null ? null : $this->journal->reverse(
                entry: $document->journalEntry,
                reversalDate: $date,
                memo: "Void {$document->number}: {$reason}",
                userId: $userId,
            );

            $document->forceFill([
                'status' => 'void',
                'voided_at' => now(),
                'void_reason' => $reason,
                'balance_due' => 0,
            ])->save();

            $stock = app(StockPoster::class);

            if ($document->doc_type === 'credit_note') {
                $stock->reverseCreditNote($document, $date, $userId);
            } else {
                $stock->reverseSale($document, $date, $userId);
                app(CommissionService::class)->clawBack(
                    document: $document,
                    reason: "Voided: {$reason}",
                    onDate: $date,
                    userId: $userId,
                );
            }

            AuditLog::record(
                entityType: 'Document',
                entityId: $document->id,
                action: 'voided',
                summary: "{$document->display_name}: {$reason}",
                before: ['status' => 'posted', 'total' => $document->total],
                after: ['status' => 'void'],
            );

            return $reversal;
        });
    }

    /** System accounts are found by role, not code, since users can renumber their chart. */
    private function systemAccountId(string $orgId, string $key): string
    {
        $id = Account::query()
            ->where('org_id', $orgId)
            ->where('system_key', $key)
            ->value('id');

        if ($id === null) {
            throw new RuntimeException("No account is mapped to \"{$key}\". Set it in Settings > Chart of accounts.");
        }

        return (string) $id;
    }
}
