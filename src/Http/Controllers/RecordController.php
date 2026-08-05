<?php

namespace Vctrs\Plugins\VbSpreadsheets\Http\Controllers;

use App\Audit\AuditContext;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\Concerns\LinksRecords;
use Vctrs\Plugins\VbSpreadsheets\Http\Requests\ReorderRecordsRequest;
use Vctrs\Plugins\VbSpreadsheets\Http\Requests\StoreRecordRequest;
use Vctrs\Plugins\VbSpreadsheets\Http\Requests\UpdateRecordRequest;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\VbSpreadsheets\Services\SpreadsheetSourceBuilder;
use Vctrs\Plugins\VbSpreadsheets\Services\VaultDocumentResolver;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

class RecordController extends Controller
{
    use LinksRecords;

    public function __construct(
        private readonly SpreadsheetSourceBuilder $sources,
        private readonly VaultDocumentResolver $vault,
    ) {}

    /**
     * GET /api/v1/spreadsheets/records — active records for the viewer + manage
     * list (was the Inertia Spreadsheets/Index + Spreadsheets/Manage `records` prop).
     */
    public function index(): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $records = SpreadsheetRecord::query()
            ->whereNull('deleted_at')
            ->orderBy('display_order')->orderBy('name')
            ->get();

        $ids = $records->pluck('id')->map(fn ($v) => (string) $v)->all();
        $edgeMap = app(EntityReferenceService::class)->resolveManyForSources(
            $ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $ids,
        );

        $labelCache = [];
        $out = $records->map(function ($rec) use ($edgeMap, $ctx, &$labelCache) {
            $row = $rec->toArray();
            $row['links'] = array_map(fn (array $edge): array => [
                'targetType' => $edge['target_type'],
                'targetId' => $edge['target_id'],
                'relation' => $edge['relation'],
                'label' => $this->resolveLinkLabel($edge, $ctx, $labelCache),
            ], $edgeMap[(string) $rec->id] ?? []);

            return $row;
        })->all();

        return ApiResponse::success(['records' => $out]);
    }

    /**
     * GET /api/v1/spreadsheets/vault-documents — eligible vault spreadsheets for the
     * manage picker (was the Inertia Spreadsheets/Manage `vaultDocuments` prop).
     * Empty list when the sibling vault plugin is disabled for the active tenant.
     */
    public function vaultDocuments(): JsonResponse
    {
        $ctx = app(TenantContext::class);

        return ApiResponse::success([
            'vaultDocuments' => $this->vault->eligibleDocuments($ctx->activeTenantType(), $ctx->activeTenantId()),
        ]);
    }

    public function store(StoreRecordRequest $r): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $values = $this->sources->build(
            $r->sourceType, $ctx->activeTenantType(), $ctx->activeTenantId(), $r->url, $r->vaultDocumentId,
        );

        $record = DB::transaction(function () use ($r, $ctx, $values) {
            AuditContext::tag('spreadsheets.createRecord');
            $record = SpreadsheetRecord::create([
                'name' => $r->name,
                'description' => $r->description,
                'category' => $r->category,
                'source_type' => $r->sourceType,
                'embed_url' => $values['embed_url'],
                'external_url' => $values['external_url'],
                'vault_document_id' => $values['vault_document_id'],
                'mime_type' => $values['mime_type'],
                'display_order' => (int) ($r->displayOrder ?? 0),
                'created_by' => $ctx->userId(),
            ]);

            $this->reconcileVaultEdge($ctx, (string) $record->id, null, $values['vault_document_id']);

            return $record;
        });

        $this->fireRecordFeed($record, 'spreadsheets.record.connected', "Spreadsheet connected: {$record->name}", $ctx);

        return ApiResponse::success(['id' => $record->id]);
    }

    public function update(UpdateRecordRequest $r, string $id): JsonResponse
    {
        $ctx = app(TenantContext::class);
        $values = $this->sources->build(
            $r->sourceType, $ctx->activeTenantType(), $ctx->activeTenantId(), $r->url, $r->vaultDocumentId,
        );

        $record = DB::transaction(function () use ($r, $id, $ctx, $values) {
            AuditContext::tag('spreadsheets.updateRecord');

            $record = SpreadsheetRecord::query()->whereNull('deleted_at')->lockForUpdate()->findOrFail($id);
            $previousVaultId = $record->vault_document_id;

            $record->update([
                'name' => $r->name,
                'description' => $r->description,
                'category' => $r->category,
                'source_type' => $r->sourceType,
                'embed_url' => $values['embed_url'],
                'external_url' => $values['external_url'],
                'vault_document_id' => $values['vault_document_id'],
                'mime_type' => $values['mime_type'],
                'display_order' => (int) ($r->displayOrder ?? $record->display_order),
                'edited_at' => now(),
                'edited_by_id' => $ctx->userId(),
                'edit_count' => $record->edit_count + 1,
            ]);

            $this->reconcileVaultEdge($ctx, (string) $record->id, $previousVaultId, $values['vault_document_id']);

            return $record;
        });

        $this->fireRecordFeed($record, 'spreadsheets.record.updated', "Spreadsheet updated: {$record->name}", $ctx);

        return ApiResponse::success(['id' => $id]);
    }

    public function destroy(Request $r, string $id): JsonResponse
    {
        $uid = app(TenantContext::class)->userId();

        DB::transaction(function () use ($r, $id, $uid) {
            AuditContext::tag('spreadsheets.softDeleteRecord');

            $record = SpreadsheetRecord::query()->whereNull('deleted_at')->lockForUpdate()->findOrFail($id);

            $record->update([
                'deleted_at' => now(),
                'deleted_by_id' => $uid,
                'delete_reason' => $r->input('reason'),
            ]);

            $this->unlinkAllEdges(app(TenantContext::class), (string) $record->id);
        });

        return ApiResponse::success(['id' => $id]);
    }

    /**
     * Re-sign a short-lived GET URL for a vault_excel record's backing document
     * and redirect. Tenant-scoped; the record must be active and vault-backed.
     * Stays a 302 redirect (not an enveloped body) — the ESM UI navigates here directly.
     */
    public function download(string $id): RedirectResponse
    {
        $record = SpreadsheetRecord::query()->whereNull('deleted_at')->findOrFail($id);

        abort_unless($record->source_type === 'vault_excel' && $record->vault_document_id !== null, 404);

        $url = $this->vault->signedDownloadUrl($record, (int) config('storage.download_url_ttl'));

        return redirect()->away($url);
    }

    /**
     * Bulk-update display_order for a list of records (drag-to-reorder).
     * Each update is tenant-scoped, so ids from another tenant are silently
     * ignored. Returns the number of ids submitted.
     */
    public function reorder(ReorderRecordsRequest $r): JsonResponse
    {
        $order = $r->input('order', []);

        DB::transaction(function () use ($order) {
            AuditContext::tag('spreadsheets.reorderRecords');

            foreach ($order as $entry) {
                SpreadsheetRecord::query()
                    ->whereNull('deleted_at')
                    ->where('id', $entry['recordId'])
                    ->update([
                        'display_order' => (int) $entry['displayOrder'],
                        'updated_at' => now(),
                    ]);
            }
        });

        return ApiResponse::success(['reordered' => count($order)]);
    }
}
