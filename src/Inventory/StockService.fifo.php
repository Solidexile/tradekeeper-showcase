<?php

// Excerpt from App\Services\Inventory\StockService
// Issuing stock and costing it with FIFO or weighted average, per warehouse.

public function issue(
    Product $product,
    int $quantity,
    string $date,
    ?string $sourceType = null,
    ?string $sourceId = null,
    ?string $documentLineId = null,
    ?string $userId = null,
    ?string $warehouseId = null,
): array {
    if ($quantity <= 0) {
        throw new RuntimeException('An issue must be for a positive quantity.');
    }

    $this->assertTracked($product);
    $warehouseId ??= Warehouse::defaultId();

    return DB::transaction(function () use (
        $product, $quantity, $date, $sourceType, $sourceId, $documentLineId, $userId, $warehouseId
    ): array {
        $movement = StockMovement::create([
            'org_id' => $product->org_id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'moved_on' => $date,
            'type' => 'issue',
            'quantity' => -$quantity,
            'total_cost' => 0,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'document_line_id' => $documentLineId,
            'created_by' => $userId,
        ]);

        $method = CurrentOrganization::get()?->valuation_method ?? 'fifo';

        $result = $method === 'average'
            ? $this->consumeAverage($product, $quantity, $movement, $warehouseId)
            : $this->consumeFifo($product, $quantity, $movement, $warehouseId);

        $movement->forceFill(['total_cost' => $result['cost']])->save();

        if ($result['shortfall'] > 0) {
            $movement->forceFill([
                'notes' => 'Issued ' . Money::formatQty($result['shortfall'])
                    . ' more than on hand, valued at last known cost.',
            ])->save();
        }

        return [
            'movement' => $movement->fresh(),
            'cost' => $result['cost'],
            'shortfall' => $result['shortfall'],
        ];
    });
}

private function consumeFifo(
    Product $product,
    int $quantity,
    StockMovement $movement,
    string $warehouseId,
): array {
    $remaining = $quantity;
    $cost = 0;

    // Layers are per warehouse, locked so two tills can't consume the same layer.
    $layers = StockLayer::query()
        ->where('product_id', $product->id)
        ->where('warehouse_id', $warehouseId)
        ->available()
        ->oldestFirst()
        ->lockForUpdate()
        ->get();

    foreach ($layers as $layer) {
        if ($remaining <= 0) {
            break;
        }

        $take = min($remaining, $layer->quantity_remaining);
        $lineCost = Money::mulDiv($take, $layer->unit_cost, Money::QTY_SCALE * Money::PRICE_SCALE);

        StockConsumption::create([
            'movement_id' => $movement->id,
            'layer_id' => $layer->id,
            'quantity' => $take,
            'unit_cost' => $layer->unit_cost,
            'total_cost' => $lineCost,
        ]);

        $layer->decrement('quantity_remaining', $take);

        $cost += $lineCost;
        $remaining -= $take;
    }

    // Selling below zero is allowed (offline tills); the shortfall is costed at the last known price.
    if ($remaining > 0) {
        $cost += Money::mulDiv(
            $remaining,
            $this->lastKnownUnitCost($product),
            Money::QTY_SCALE * Money::PRICE_SCALE,
        );
    }

    return ['cost' => $cost, 'shortfall' => max(0, $remaining)];
}
