<?php

// Excerpt from App\Services\Sales\DocumentWriter
// Issuing a document is where the modules meet: numbering, credit control,
// the revenue entry, cost of sales, commission, webhooks and the audit trail.
//
//   DocumentWriter::issue()
//     -> CreditControl::assessDocument()      block or allow on-account sales
//     -> DocumentNumberer::next()             gapless number, taken only on issue
//     -> DocumentPoster::post()               Dr Receivable / Cr Income, Tax
//          -> JournalPoster::post()           balance + period checks, immutable entry
//     -> StockPoster::postSale()              Dr COGS / Cr Inventory
//          -> StockService::issue()           FIFO / average cost layers
//          -> JournalPoster::post()
//     -> CommissionService::earn()
//     -> WebhookDispatcher::dispatch('invoice.issued')

public function issue(
    Document $document,
    ?string $userId = null,
    ?string $creditOverride = null,
): Document {
    if ($document->number !== null) {
        throw new RuntimeException("{$document->display_name} has already been issued.");
    }
    if ($document->lines()->count() === 0) {
        throw new RuntimeException('Cannot issue a document with no lines.');
    }

    $document->loadMissing('organization');
    $this->assertExchangeRateIsSet($document);
    $this->assertNotOverCrediting($document);
    $this->assertNotOverInvoicing($document);
    $this->assertDiscountWithinApprovalAuthority($document, $userId);

    // Credit control runs before a number is taken, so a refused sale leaves no gap.
    $verdict = CreditControl::assessDocument($document);

    if ($verdict->shouldBlock() && $creditOverride === null) {
        throw new RuntimeException(
            "{$document->party?->name} cannot be sold to on account. "
            . $verdict->explain($document->currency)
            . ' Someone with authority can override this with a reason.'
        );
    }

    return DB::transaction(function () use ($document, $userId, $verdict, $creditOverride): Document {
        $document->branch_id ??= CurrentBranch::forNewRecords();

        $document->number = $this->numberer->next(
            orgId: $document->org_id,
            docType: $document->doc_type,
            onDate: $document->issue_date->toDateString(),
            branchId: $document->branch_id,
        );

        $isPosting = in_array($document->doc_type, Document::POSTING_TYPES, true);
        $document->status = $isPosting ? 'posted' : 'sent';
        $document->sent_at = now();

        // An override is a written decision, stored on the document itself.
        if ($creditOverride !== null && $verdict->isRefused()) {
            $document->credit_override_reason = $creditOverride;
            $document->credit_overridden_by = $userId;
            $document->credit_overridden_at = now();
        }

        $document->save();

        app(LoyaltyService::class)->applyOnIssue($document, $userId);

        if ($isPosting) {
            // Consolidated POS cash sales post one daily summary when the till closes.
            if (! $document->ledger_deferred) {
                $this->poster->post($document, $userId);
            }

            if ($document->doc_type === 'invoice') {
                // Cost of sales is its own entry, separate from the revenue entry.
                app(StockPoster::class)->postSale($document, $userId);

                app(WebhookDispatcher::class)->dispatch('invoice.issued', [
                    'id' => $document->id,
                    'number' => $document->number,
                    'party_id' => $document->party_id,
                    'currency' => $document->currency,
                    'total' => $document->total,
                    'balance_due' => $document->balance_due,
                    'issue_date' => $document->issue_date->toDateString(),
                    'due_date' => $document->due_date?->toDateString(),
                ]);

                app(CommissionService::class)->earn($document, $userId);
            }

            if ($document->doc_type === 'credit_note') {
                // Returned goods go back on the shelf and the sale's cost is unwound.
                app(StockPoster::class)->postCreditNote($document, $userId);

                if ($document->applies_to_document_id !== null && ($invoice = Document::find($document->applies_to_document_id))) {
                    app(CommissionService::class)->clawBack(
                        document: $invoice,
                        reason: 'Credited by ' . ($document->number ?? 'a credit note'),
                        onDate: $document->issue_date->toDateString(),
                        userId: $userId,
                    );
                }
            }
        }

        if ($document->credit_override_reason !== null) {
            AuditLog::record(
                entityType: 'Document',
                entityId: $document->id,
                action: 'credit_override',
                summary: "{$document->party?->name} was sold to despite a credit block - {$document->credit_override_reason}",
                after: ['reason' => $document->credit_override_reason, 'limit' => $verdict->limit],
            );
        }

        return $document;
    });
}
