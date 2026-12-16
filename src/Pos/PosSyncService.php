<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Document;
use App\Models\Organization;
use App\Models\PosDevice;
use App\Services\Sales\DocumentWriter;
use App\Services\Sales\ReceiptService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Receives sales uploaded from offline POS tills.
 * - Idempotent: each sale carries a device-generated UUID, so retries never double-bill.
 * - Per-sale transactions: one bad sale doesn't block the rest of the batch.
 * - The price on the receipt is the price that posts, even if it changed while offline.
 */
final class PosSyncService
{
    public function __construct(
        private readonly DocumentWriter $writer,
        private readonly ReceiptService $receipts,
    ) {}

    public function receive(PosDevice $device, array $sales): array
    {
        $results = [];
        $accepted = $duplicates = $rejected = 0;

        foreach ($sales as $sale) {
            $uuid = $sale['uuid'] ?? null;

            if (! is_string($uuid) || $uuid === '') {
                $rejected++;
                $results[] = ['uuid' => null, 'status' => 'rejected', 'error' => 'Missing sale uuid.'];
                continue;
            }

            $existing = Document::withoutGlobalScopes()
                ->where('org_id', $device->org_id)
                ->where('pos_uuid', $uuid)
                ->first();

            if ($existing !== null) {
                $duplicates++;
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'duplicate',
                    'number' => $existing->number,
                    'document_id' => $existing->id,
                ];
                continue;
            }

            try {
                $document = DB::transaction(fn (): Document => $this->createSale($device, $sale));

                $accepted++;
                $results[] = [
                    'uuid' => $uuid,
                    'status' => 'accepted',
                    'number' => $document->number,
                    'document_id' => $document->id,
                    'total' => $document->total,
                ];
            } catch (Throwable $e) {
                $rejected++;
                $results[] = ['uuid' => $uuid, 'status' => 'rejected', 'error' => $e->getMessage()];
            }
        }

        $device->touchSeen(request()?->ip());

        return compact('accepted', 'duplicates', 'rejected', 'results');
    }

    private function createSale(PosDevice $device, array $sale): Document
    {
        $lines = $sale['lines'] ?? [];

        if (! is_array($lines) || $lines === []) {
            throw new RuntimeException('A sale must have at least one line.');
        }

        $session = $this->resolveSession($device, $sale);

        // Date the sale when it happened on the till, not when it synced.
        $soldAt = isset($sale['sold_at']) ? Carbon::parse((string) $sale['sold_at']) : now();
        $till = $device->till;

        $document = Document::create([
            'org_id' => $device->org_id,
            'branch_id' => $till?->branch_id,
            'warehouse_id' => $till?->warehouseId(),
            'doc_type' => 'invoice',
            'status' => 'draft',
            'party_id' => $this->resolveCustomer($device, $sale)->id,
            'issue_date' => $soldAt->toDateString(),
            'due_date' => $soldAt->toDateString(),
            'currency' => $sale['currency']
                ?? Organization::whereKey($device->org_id)->value('base_currency')
                ?? 'USD',
            'pos_uuid' => $sale['uuid'],
            'pos_reference' => $sale['reference'] ?? null,
            'pos_device_id' => $device->id,
            'sold_at' => $soldAt,
        ]);

        $this->writer->saveLines($document, $this->mapLines($lines, $document->currency));

        $fresh = $document->fresh();

        // Optional: cash sales roll up into one daily ledger entry per till.
        $consolidate = $this->shouldConsolidate($device, $fresh, $sale);
        if ($consolidate) {
            $fresh->forceFill(['ledger_deferred' => true])->save();
        }

        // The invoice number is assigned server-side, under the sequence lock.
        $issued = $this->writer->issue($fresh, null, creditOverride: 'Point of sale');

        $this->recordTender($issued, $session, $sale, deferLedger: $consolidate);

        return $issued->fresh();
    }

    // resolveSession(), resolveCustomer(), mapLines(), shouldConsolidate()
    // and recordTender() omitted from this sample.
}
