<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

class LinkTargetController extends Controller
{
    /** targetType → the relation the server assigns for it (client never picks the relation). */
    private const RELATION_FOR = [
        SpreadsheetsRelation::INVENTORY_TARGET_TYPE => SpreadsheetsRelation::ABOUT,
        SpreadsheetsRelation::STAFF_TARGET_TYPE => SpreadsheetsRelation::STEWARDED_BY,
    ];

    private function inventoryAvailable(): bool
    {
        return class_exists(InventoryDirectory::class) && app()->bound(InventoryDirectory::class);
    }

    private function staffAvailable(): bool
    {
        return class_exists(StaffDirectory::class) && app()->bound(StaffDirectory::class);
    }

    /** Is the sibling directory seam that resolves this target type bound & available? */
    private function seamAvailableFor(string $targetType): bool
    {
        return match ($targetType) {
            SpreadsheetsRelation::INVENTORY_TARGET_TYPE => $this->inventoryAvailable(),
            SpreadsheetsRelation::STAFF_TARGET_TYPE => $this->staffAvailable(),
            default => false,
        };
    }

    public function inventory(Request $request): JsonResponse
    {
        if (! $this->inventoryAvailable()) {
            return ApiResponse::success(['vehicles' => []]);
        }
        $ctx = app(TenantContext::class);
        $rows = app(InventoryDirectory::class)->search($ctx->activeTenantType(), $ctx->activeTenantId(), $request->query('q'));
        $vehicles = array_map(function (array $v): array {
            $label = trim(implode(' ', array_filter([$v['year'] ?? null, $v['make'] ?? null, $v['model'] ?? null, $v['trim'] ?? null])));

            return ['vin' => $v['vin'] ?? '', 'label' => $label !== '' ? $label : ($v['vin'] ?? '')];
        }, $rows);

        return ApiResponse::success(['vehicles' => array_values(array_filter($vehicles, fn ($v) => $v['vin'] !== ''))]);
    }

    public function staff(Request $request): JsonResponse
    {
        if (! $this->staffAvailable()) {
            return ApiResponse::success(['employees' => []]);
        }
        $ctx = app(TenantContext::class);
        $rows = app(StaffDirectory::class)->listAssignable($ctx->activeTenantType(), $ctx->activeTenantId(), null, $request->query('q'));
        $employees = array_map(fn (array $e): array => ['id' => $e['id'], 'display_name' => $e['display_name'] ?? ''], $rows);

        return ApiResponse::success(['employees' => $employees]);
    }

    public function attach(Request $request, string $id): JsonResponse
    {
        [$targetType, $targetId] = $this->validated($request);
        // Refuse to create an edge whose sibling seam is unavailable: its label would
        // never resolve (the picker UI hides these, but a direct API call could reach here).
        abort_unless($this->seamAvailableFor($targetType), 422, 'The linked directory is unavailable.');
        $ctx = app(TenantContext::class);
        SpreadsheetRecord::query()->whereNull('deleted_at')->findOrFail($id);

        DB::transaction(function () use ($ctx, $id, $targetType, $targetId) {
            app(EntityReferenceService::class)->link(
                $ctx->activeTenantType(), $ctx->activeTenantId(),
                SpreadsheetsRelation::SOURCE_TYPE, $id,
                $targetType, $targetId, self::RELATION_FOR[$targetType],
                $ctx->userId() !== '' ? $ctx->userId() : null,
            );
        });

        return ApiResponse::success(['linked' => true]);
    }

    public function detach(Request $request, string $id): JsonResponse
    {
        [$targetType, $targetId] = $this->validated($request);
        $ctx = app(TenantContext::class);
        // Symmetry with attach(): validate the record exists (tenant-scoped) so a bad
        // id returns 404 rather than silently no-op'ing the unlink.
        SpreadsheetRecord::query()->whereNull('deleted_at')->findOrFail($id);

        DB::transaction(function () use ($ctx, $id, $targetType, $targetId) {
            app(EntityReferenceService::class)->unlink(
                $ctx->activeTenantType(), $ctx->activeTenantId(),
                SpreadsheetsRelation::SOURCE_TYPE, $id,
                $targetType, $targetId, self::RELATION_FOR[$targetType],
            );
        });

        return ApiResponse::success(['unlinked' => true]);
    }

    /**
     * @return array{0: string, 1: string}  [targetType, normalized targetId]
     */
    private function validated(Request $request): array
    {
        $v = $request->validate([
            'targetType' => ['required', 'string', 'in:'.SpreadsheetsRelation::INVENTORY_TARGET_TYPE.','.SpreadsheetsRelation::STAFF_TARGET_TYPE],
            'targetId' => ['required', 'string', 'max:64'],
        ]);
        // Inventory keys on VIN — normalize to uppercase so link/unlink/lookup agree.
        $targetId = $v['targetType'] === SpreadsheetsRelation::INVENTORY_TARGET_TYPE
            ? strtoupper(trim($v['targetId']))
            : trim($v['targetId']);

        return [$v['targetType'], $targetId];
    }
}
