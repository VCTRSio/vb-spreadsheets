<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Http\Controllers\Concerns;

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

trait LinksRecords
{
    /**
     * Idempotently reconcile the record → vault.document 'evidence' edge: unlink the
     * previous target when it changed & was non-empty, link the new when non-empty.
     */
    protected function reconcileVaultEdge(TenantContext $ctx, string $recordId, ?string $prev, ?string $new): void
    {
        $refs = app(EntityReferenceService::class);
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();
        $createdBy = $ctx->userId() !== '' ? $ctx->userId() : null;

        if ($prev !== null && $prev !== '' && $prev !== $new) {
            $refs->unlink($tt, $tid, SpreadsheetsRelation::SOURCE_TYPE, $recordId, SpreadsheetsRelation::VAULT_TARGET_TYPE, $prev, SpreadsheetsRelation::EVIDENCE);
        }
        if ($new !== null && $new !== '') {
            $refs->link($tt, $tid, SpreadsheetsRelation::SOURCE_TYPE, $recordId, SpreadsheetsRelation::VAULT_TARGET_TYPE, $new, SpreadsheetsRelation::EVIDENCE, $createdBy);
        }
    }

    /**
     * Remove every entity_references edge sourced from this record (vault + any
     * inventory/staff tags), so a soft-deleted record stops appearing in other
     * plugins' forTarget(...) reads.
     */
    protected function unlinkAllEdges(TenantContext $ctx, string $recordId): void
    {
        $refs = app(EntityReferenceService::class);
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();
        foreach ($refs->forSource($tt, $tid, SpreadsheetsRelation::SOURCE_TYPE, $recordId) as $edge) {
            $refs->unlink($tt, $tid, SpreadsheetsRelation::SOURCE_TYPE, $recordId, $edge['target_type'], $edge['target_id'], $edge['relation']);
        }
    }

    /**
     * Best-effort feed event (the feed plugin's WriteFeedEvent is the sole listener;
     * absent → a no-op). Never blocks the request.
     */
    protected function fireRecordFeed(SpreadsheetRecord $record, string $eventType, string $summary, TenantContext $ctx): void
    {
        try {
            event(new FeedEventRequested(
                tenantType: (string) $record->tenant_type,
                tenantId: (string) $record->tenant_id,
                actorType: 'user',
                actorId: $ctx->userId(),
                sourceType: 'vb-spreadsheets',
                sourceId: (string) $record->id,
                pluginNamespace: 'vb-spreadsheets',
                eventType: $eventType,
                summary: $summary,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
