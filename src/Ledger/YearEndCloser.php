<?php

// Excerpt from App\Services\Ledger\YearEndCloser
// Closes a fiscal year: empties income and expense accounts into retained
// earnings and locks the year's periods so it can't be restated afterwards.
//
//     Dr  each income account        its balance
//         Cr  each expense account        its balance
//         Cr  Retained earnings           profit (Dr for a loss)

public function close(
    Organization $organization,
    string $yearEnding,
    bool $lockPeriods = true,
    ?string $userId = null,
): array {
    [$start, $end] = $organization->fiscalYearFor($yearEnding);

    return CurrentOrganization::run($organization->id, function () use (
        $organization, $start, $end, $lockPeriods, $userId
    ): array {
        $this->assertNotAlreadyClosed($organization->id, $end);

        $totals = LedgerBalances::totals($start, $end);
        $lines = [];
        $netIncome = 0;
        $closed = 0;

        foreach (LedgerBalances::chart() as $account) {
            if (! in_array($account->type, ['income', 'expense'], true)) {
                continue;
            }

            $row = $totals->get($account->id);
            $net = $row === null ? 0 : $row['debit'] - $row['credit'];

            if ($net === 0) {
                continue;
            }

            // Post the account's balance on the opposite side to empty it.
            $lines[] = [
                'account_id' => $account->id,
                'debit' => max(-$net, 0),
                'credit' => max($net, 0),
                'description' => "Year-end close {$end}",
            ];

            $netIncome -= $net;
            $closed++;
        }

        $entry = null;

        if ($lines !== []) {
            $lines[] = [
                'account_id' => $this->systemAccountId($organization->id, 'retained_earnings'),
                'debit' => max(-$netIncome, 0),
                'credit' => max($netIncome, 0),
                'description' => "Retained earnings for the year to {$end}",
            ];

            $entry = $this->journal->post(
                orgId: $organization->id,
                entryDate: $end,
                lines: $lines,
                sourceType: 'year_end',
                memo: "Year-end close, {$start} to {$end}",
                userId: $userId,
            );
        }

        $locked = $lockPeriods ? $this->lockPeriods($organization->id, $start, $end, $userId) : 0;

        AuditLog::record(
            entityType: 'Organization',
            entityId: $organization->id,
            action: 'year_closed',
            summary: "Year {$start} to {$end} closed, retained earnings "
                . Money::format($netIncome, $organization->base_currency),
            after: ['net_income' => $netIncome, 'accounts_closed' => $closed, 'periods_locked' => $locked],
        );

        return ['entry' => $entry, 'net_income' => $netIncome, 'accounts_closed' => $closed, 'periods_locked' => $locked];
    });
}
