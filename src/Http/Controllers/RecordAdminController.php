<?php

namespace Vctrs\Plugins\VbSpreadsheets\Http\Controllers;

use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\Admin\AdminController;
use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\Concerns\LinksRecords;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

class RecordAdminController extends AdminController
{
    use LinksRecords;

    protected function model(): string
    {
        return SpreadsheetRecord::class;
    }

    protected function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:200'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'embed_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'external_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'display_order' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    protected function permission(): string
    {
        return 'spreadsheets.admin.manage.rooftop';
    }

    protected function procedurePrefix(): string
    {
        return 'spreadsheets';
    }

    /**
     * Restore a soft-deleted record AND re-create the edges that survive it.
     *
     * Soft-delete (RecordController::destroy) calls unlinkAllEdges, dropping every
     * entity_reference sourced from the record. The base restore only clears
     * deleted_at, so without this the record comes back edge-less.
     *
     * RECOVERABLE: the vault.document 'evidence' edge — its source of truth, the
     * record's vault_document_id column, is RETAINED across soft-delete, so we
     * re-link it here (idempotent firstOrCreate; safe when the edge already exists,
     * e.g. after an admin-path softDelete that never unlinked).
     *
     * NOT RECOVERABLE: the inventory (about) and staff (stewarded_by) tag edges. Their
     * ONLY store was the edge rows themselves — the record carries no retained column
     * for them — so once unlinkAllEdges removed them there is nothing to reconstruct
     * from. They are intentionally NOT fabricated on restore; a manager re-tags via
     * the link pickers. (Recovering them faithfully would need a core change to persist
     * the tags elsewhere, which is out of scope for this fast-follow.)
     */
    public function restore(Request $request, string $id): JsonResponse
    {
        $response = parent::restore($request, $id);

        $record = SpreadsheetRecord::query()->find($id);
        if ($record !== null && $record->vault_document_id !== null && $record->vault_document_id !== '') {
            $this->reconcileVaultEdge(
                app(TenantContext::class),
                (string) $record->id,
                null,
                (string) $record->vault_document_id,
            );
        }

        return $response;
    }
}
