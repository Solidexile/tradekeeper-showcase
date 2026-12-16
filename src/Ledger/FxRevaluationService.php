<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Models\Account;
use App\Models\Document;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\Organization;
use App\Support\Money;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Period-end revaluation of open foreign-currency invoices and bills.
 *
 * Open balances are restated at the closing rate and the difference is booked to
 * unrealised exchange gain/loss. The entry reverses the next day, so the realised
 * gain/loss at settlement (PaymentAllocator) is never double-counted.
 */
final class FxRevaluationService
{
    public function __construct(
        private readonly JournalPoster $journal,
    ) {}

    /** What a revaluation would book on this date, without posting anything. */
    public function preview(string $orgId, string $onDate): array
    {
        $base = Organization::query()->whereKey($orgId)->value('base_currency') ?? 'USD';

        $rows = [];
        $missing = [];
        $receivable = 0;
        $payable = 0;

        $open = Document::query()
            ->where('org_id', $orgId)
            ->whereIn('doc_type', ['invoice', 'bill'])
            ->whereNull('voided_at')
            ->where('balance_due', '>', 0)
            ->where('currency', '!=', $base)
            ->get();

        foreach ($open as $document) {
            $closingRate = ExchangeRate::rateFor($document->currency, $base, $onDate);

            // No rate available: report it rather than guess.
            if ($closingRate === null) {
                $missing[$document->currency] = true;
                continue;
            }

            $balance = (int) $document->balance_due;
            $bookedBase = Money::convert($balance, (int) $document->fx_rate);
            $closingBase = Money::convert($balance, $closingRate);
            $delta = $closingBase - $bookedBase;

            if ($delta === 0) {
                continue;
            }

            $isReceivable = $document->doc_type === 'invoice';
            $isReceivable ? $receivable += $delta : $payable += $delta;

            $rows[] = [
                'document' => $document,
                'currency' => $document->currency,
                'balance' => $balance,
                'booked_base' => $bookedBase,
                'closing_base' => $closingBase,
                'delta' => $delta,
                'kind' => $isReceivable ? 'receivable' : 'payable',
            ];
        }

        return [
            'base' => $base,
            'receivable' => $receivable,
            'payable' => $payable,
            'net' => $receivable - $payable,
            'lines' => $rows,
            'missing_rates' => array_keys($missing),
        ];
    }

    /** Post the revaluation at period end and its reversal the next day. */
    public function revalue(string $orgId, string $onDate, ?string $reverseOn = null, ?string $userId = null): ?JournalEntry
    {
        $preview = $this->preview($orgId, $onDate);

        if ($preview['receivable'] === 0 && $preview['payable'] === 0) {
            return null;
        }

        $lines = [];

        if ($preview['receivable'] !== 0) {
            $delta = $preview['receivable'];
            $lines[] = [
                'account_id' => $this->account($orgId, 'accounts_receivable'),
                'debit' => max($delta, 0),
                'credit' => max(-$delta, 0),
                'description' => 'Revaluation of foreign receivables',
            ];
        }

        if ($preview['payable'] !== 0) {
            $delta = $preview['payable'];
            $lines[] = [
                'account_id' => $this->account($orgId, 'accounts_payable'),
                'debit' => max(-$delta, 0),
                'credit' => max($delta, 0),
                'description' => 'Revaluation of foreign payables',
            ];
        }

        $balancer = array_sum(array_column($lines, 'debit')) - array_sum(array_column($lines, 'credit'));

        if ($balancer !== 0) {
            $lines[] = [
                'account_id' => $this->account($orgId, 'unrealised_exchange_gain_loss'),
                'debit' => max(-$balancer, 0),
                'credit' => max($balancer, 0),
                'description' => 'Unrealised exchange difference',
            ];
        }

        $entry = $this->journal->post(
            orgId: $orgId,
            entryDate: $onDate,
            lines: $lines,
            sourceType: 'fx_revaluation',
            memo: "Foreign currency revaluation - {$onDate}",
            userId: $userId,
        );

        $this->journal->reverse(
            entry: $entry,
            reversalDate: $reverseOn ?? Carbon::parse($onDate)->addDay()->toDateString(),
            memo: "Reversal of foreign currency revaluation - {$onDate}",
            userId: $userId,
        );

        return $entry;
    }

    private function account(string $orgId, string $key): string
    {
        $id = Account::query()->where('org_id', $orgId)->where('system_key', $key)->value('id');

        if ($id === null) {
            throw new RuntimeException("No \"{$key}\" account, so foreign balances cannot be revalued.");
        }

        return $id;
    }
}
