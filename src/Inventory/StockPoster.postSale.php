<?php

// Excerpt from App\Services\Inventory\StockPoster
// The ledger side of inventory. Buying stock is an asset swap (Dr Inventory / Cr Payables);
// the expense is booked when stock is SOLD, at what those exact units cost:
//
//     Dr  Cost of goods sold      cost of units issued (from StockService layers)
//         Cr  Inventory               same
//
// Posted as its own entry, separate from the invoice's revenue entry.

public function __construct(
    private readonly JournalPoster $journal,
    private readonly StockService $stock,
) {}

public function postSale(Document $document, ?string $userId = null): ?JournalEntry
{
    $document->loadMissing(['lines.product', 'organization']);

    $lines = [];
    $totalCost = 0;
    $warehouseId = $document->warehouse_id ?? Warehouse::defaultId();
    $date = $document->issue_date->toDateString();

    foreach ($document->lines as $line) {
        $product = $line->product;

        // Services and untracked products have no cost of sales.
        if ($product === null || ! $product->track_inventory) {
            continue;
        }

        // Products built from a formula (kits) can be produced on demand.
        $this->autoProduceIfShort($product, (int) $line->quantity, $warehouseId, $date, $userId);

        $result = $this->stock->issue(
            product: $product,
            quantity: (int) $line->quantity,
            date: $date,
            sourceType: $document->doc_type,
            sourceId: $document->id,
            documentLineId: $line->id,
            userId: $userId,
            warehouseId: $warehouseId,
        );

        // Cost layers keep the accounts right; lots keep traceability and expiry right.
        $this->consumeLots($product, (int) $line->quantity, $warehouseId, $result['movement']);

        if ($result['cost'] === 0) {
            continue;
        }

        $totalCost += $result['cost'];

        $lines[] = [
            'account_id' => $product->expense_account_id
                ?? $this->systemAccountId($document->org_id, 'cogs'),
            'debit' => $result['cost'],
            'description' => "Cost of sales - {$line->description}",
            'party_id' => $document->party_id,
            // Same cost centre as the revenue line, so job margins stay correct.
            'cost_centre_id' => $line->cost_centre_id ?? $document->cost_centre_id,
        ];
    }

    if ($lines === []) {
        return null;
    }

    $lines[] = [
        'account_id' => $this->systemAccountId($document->org_id, 'inventory'),
        'credit' => $totalCost,
        'description' => 'Stock issued against ' . ($document->number ?? 'sale'),
        'party_id' => $document->party_id,
    ];

    return DB::transaction(fn (): JournalEntry => $this->journal->post(
        orgId: $document->org_id,
        entryDate: $date,
        lines: $lines,
        sourceType: 'cogs',
        sourceId: $document->id,
        memo: 'Cost of sales - ' . ($document->number ?? ''),
        userId: $userId,
    ));
}
