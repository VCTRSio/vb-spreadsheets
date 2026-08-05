# Spreadsheets Expand (Linking) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make vb-spreadsheets a first-class cross-plugin citizen (zero core edits): mirror the live `vault_document_id` into a visible `entity_references` edge, add optional inventory/staff whole-sheet tags, emit feed events, surface links on reads, and wire the widget drill-through.

**Architecture:** Additive linking over the existing single-model plugin. A plugin-local relation vocab (`SpreadsheetsRelation`) + a controller trait (`LinksRecords`) drive `EntityReferenceService` edges. Optional directory seams (Vault/Inventory/Staff) are guarded and degrade to empty/null. Inventory links key on **VIN** (the only stable identifier `InventoryDirectory` exposes). UI is the existing client-fetch ESM bundle.

**Tech Stack:** PHP 8 / Laravel (plugin runtime), Pest (`scripts/test-in-app.sh`), React via `R.createElement` ESM bundle (vitest + vite).

## Global Constraints

- **Core Change Firewall — ZERO edits to `../../vctrbase-php`.** After every task, `git -C ../../vctrbase-php status --porcelain` MUST be empty. Docs/tests live in the plugin repo (firewall-exempt).
- **Namespace `Vctrs\Plugins\VbSpreadsheets`.** Additive only; no RLS/tenant relaxation.
- **No NEW direct sibling-plugin model imports.** Consume host seams via `app()`: `App\Support\EntityReferenceService` + `App\Support\TenantContext` (core, always present, no guard); `App\Events\FeedEventRequested` (core event); OPTIONAL `Vctrs\Plugins\Vault\VaultDirectory`, `Vctrs\Plugins\InventoryHub\InventoryDirectory`, `Vctrs\Plugins\StaffHub\StaffDirectory` — each guarded `class_exists(X::class) && app()->bound(X::class)`, degrade to empty/null, never throw. (The plugin's PRE-EXISTING direct vault-model import in `VaultDocumentResolver` is OUT OF SCOPE and must not be extended or touched.)
- `EntityReferenceService::link()` does NOT validate the relation string; relation vocab is the plugin-local `Support\SpreadsheetsRelation`.
- **Test harness:** `bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/<File>.php` (bash). `shFeatureUser($overrides)` returns a `rooftop_owner` (carries `spreadsheets.view/manage/admin.manage.rooftop`) with the signed plugin installed+booted; `$this->actingAs($user)->getJson/postJson/...`. The standalone harness does NOT enable vault/inventory/staff siblings, so bind FAKE directory seams via `app()->instance(...)`. Feed assertions use `Event::fake([FeedEventRequested::class])`.
- **Pre-flight (T1):** confirm the `entity_references` core table exists in the restored test DB. If an edge write fails with `relation "entity_references" does not exist`, STOP and surface it as a harness/dump gap (do not work around it).

---

### Task 1: `SpreadsheetsRelation` vocab + `LinksRecords` trait + vault-evidence edge + feed events

**Files:**
- Create: `src/Support/SpreadsheetsRelation.php`
- Create: `src/Http/Controllers/Concerns/LinksRecords.php`
- Modify: `src/Http/Controllers/RecordController.php` (store/update/destroy)
- Test: `tests/SpreadsheetsLinkingTest.php`

**Interfaces:**
- Produces: `Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation` with consts (below). `LinksRecords` trait with `reconcileVaultEdge(TenantContext $ctx, string $recordId, ?string $prev, ?string $new): void`, `unlinkAllEdges(TenantContext $ctx, string $recordId): void`, `fireRecordFeed(SpreadsheetRecord $record, string $eventType, string $summary, TenantContext $ctx): void`. Consumed by Tasks 2 & 3.

- [ ] **Step 1: Write `SpreadsheetsRelation`**

Create `src/Support/SpreadsheetsRelation.php`:

```php
<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Support;

/**
 * Plugin-local relation vocabulary for App\Support\EntityReferenceService edges.
 * EVIDENCE/ABOUT reuse core App\Support\EntityRelation's shared string values verbatim;
 * link() does not validate against the core enum, so we redeclare here to keep this
 * Expand pass self-contained and zero-core.
 */
final class SpreadsheetsRelation
{
    public const SOURCE_TYPE = 'vb-spreadsheets.record';

    /** record → the vault document that backs / evidences it. */
    public const EVIDENCE = 'evidence';
    public const VAULT_TARGET_TYPE = 'vault.document';

    /** record → an inventory vehicle the sheet is about (target_id = VIN). */
    public const ABOUT = 'about';
    public const INVENTORY_TARGET_TYPE = 'inventory.vehicle';

    /** record → the staff employee who stewards it (target_id = employee id). */
    public const STEWARDED_BY = 'stewarded_by';
    public const STAFF_TARGET_TYPE = 'staff.employee';
}
```

- [ ] **Step 2: Write the `LinksRecords` trait**

Create `src/Http/Controllers/Concerns/LinksRecords.php`:

```php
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
```

- [ ] **Step 3: Write the failing linking test**

Create `tests/SpreadsheetsLinkingTest.php`. It seeds records over HTTP through the real store/update/destroy routes and asserts the edges + the dispatched feed events.

```php
<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

require_once __DIR__.'/sh_bootstrap.php';

function shRecordEdges(string $recordId): array
{
    $ctx = app(TenantContext::class);

    return app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId);
}

it('writes an evidence edge when a vault_excel record is connected, and fires a feed event', function () {
    $user = shFeatureUser();
    Event::fake([FeedEventRequested::class]);
    $vaultId = (string) Str::uuid();

    $res = $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Q3 Numbers', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ]);
    $res->assertOk();
    $recordId = (string) $res->json('data.id');

    $edges = shRecordEdges($recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('vault.document')
        ->and($edges[0]['target_id'])->toBe($vaultId)
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::EVIDENCE);

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->sourceId === $recordId && $e->eventType === 'spreadsheets.record.connected');
});

it('re-points the evidence edge when the vault document changes on update', function () {
    $user = shFeatureUser();
    $a = (string) Str::uuid();
    $b = (string) Str::uuid();

    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $a,
    ])->json('data.id');
    expect(array_column(shRecordEdges($recordId), 'target_id'))->toBe([$a]);

    $this->actingAs($user)->putJson("/api/v1/spreadsheets/records/{$recordId}", [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $b,
    ])->assertOk();
    expect(array_column(shRecordEdges($recordId), 'target_id'))->toBe([$b]);
});

it('unlinks all edges when a record is soft-deleted', function () {
    $user = shFeatureUser();
    $vaultId = (string) Str::uuid();
    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');
    expect(shRecordEdges($recordId))->toHaveCount(1);

    $this->actingAs($user)->deleteJson("/api/v1/spreadsheets/records/{$recordId}")->assertOk();
    expect(shRecordEdges($recordId))->toBe([]);
});
```

- [ ] **Step 4: Run it — expect FAIL**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/SpreadsheetsLinkingTest.php`
Expected: FAIL — no edges written, no feed event. (If it errors `relation "entity_references" does not exist`, STOP and report a harness/dump gap.)

- [ ] **Step 5: Wire `RecordController`**

Add `use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\Concerns\LinksRecords;` + `use ...\Support\SpreadsheetsRelation;` imports, and `use LinksRecords;` inside the class.

In `store()`: keep the existing `DB::transaction`/`create`. Inside the transaction, AFTER the `create`, add the edge; capture the record for the feed event AFTER commit:

```php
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
```

In `update()`: capture the previous vault id from the locked read, reconcile inside the txn, and fire the feed after commit. Return the record from the transaction so the feed can use it:

```php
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
```

In `destroy()`: inside the txn, after the soft-delete update, call `unlinkAllEdges`:

```php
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
```

(`$uid` is already resolved above `destroy()`'s transaction; the `TenantContext` singleton is the same instance.)

- [ ] **Step 6: Run it — expect PASS; then commit**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/SpreadsheetsLinkingTest.php`
Expected: PASS (3 cases). Also run `SpreadsheetsRecordsTest.php` for no regression.

```bash
git add src/Support/SpreadsheetsRelation.php src/Http/Controllers/Concerns/LinksRecords.php src/Http/Controllers/RecordController.php tests/SpreadsheetsLinkingTest.php
git commit -m "feat(linking): SpreadsheetsRelation + vault-evidence edge + feed events (Expand T1)"
```

---

### Task 2: Inventory + Staff category-level tags (pickers + assign/unassign edges)

**Files:**
- Create: `src/Http/Controllers/LinkTargetController.php`
- Modify: `src/routes.php` (4 routes)
- Test: `tests/SpreadsheetsLinkTargetsTest.php`

**Interfaces:**
- Consumes: `SpreadsheetsRelation` (T1), `EntityReferenceService`, optional `InventoryDirectory`/`StaffDirectory`.
- Produces: `GET api/v1/spreadsheets/link-targets/inventory?q=` → `{vehicles:[{vin,label}]}`; `GET .../link-targets/staff?q=` → `{employees:[{id,display_name}]}`; `POST api/v1/spreadsheets/records/{id}/links` `{targetType,targetId}` writes the edge; `DELETE .../records/{id}/links` `{targetType,targetId}` removes it.

- [ ] **Step 1: Write the failing link-targets test**

Create `tests/SpreadsheetsLinkTargetsTest.php`. Bind fake Inventory/Staff directories; drive the endpoints.

```php
<?php

declare(strict_types=1);

use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use App\Events\FeedEventRequested;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

require_once __DIR__.'/sh_bootstrap.php';

function shFakeInventory(): void
{
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $tenantType, string $tenantId, ?string $query = null, ?string $status = 'active', int $limit = 20): array
        {
            return [['vin' => '1HGCM82633A004352', 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']];
        }

        public function lookupByVin(string $tenantType, string $tenantId, string $vin): ?array
        {
            return ['vin' => strtoupper($vin), 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX'];
        }
    });
}

function shFakeStaff(): void
{
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $tenantType, string $tenantId, ?string $departmentId = null, ?string $search = null, int $limit = 100): array
        {
            return [['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'display_name' => 'Sam Steward', 'department_name' => 'Ops']];
        }

        public function lookup(string $tenantType, string $tenantId, string $id): ?array
        {
            return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops'];
        }
    });
}

function shMakeRecord($user): string
{
    // `test()` is Pest's accessor for the current TestCase — a free function has no
    // bound $this, so actingAs() must go through it.
    return (string) test()->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'google_sheet', 'url' => 'https://docs.google.com/spreadsheets/d/ABC123/edit',
    ])->json('data.id');
}

it('lists inventory + staff link targets (empty when the seam is unavailable)', function () {
    $user = shFeatureUser();

    // no fakes bound → seams unavailable → empty
    $this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/inventory')->assertOk()->assertJsonPath('data.vehicles', []);
    $this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/staff')->assertOk()->assertJsonPath('data.employees', []);

    shFakeInventory();
    shFakeStaff();
    expect($this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/inventory')->json('data.vehicles.0.vin'))->toBe('1HGCM82633A004352');
    expect($this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/staff')->json('data.employees.0.display_name'))->toBe('Sam Steward');
});

it('assigns + removes an inventory (VIN) tag as an about edge', function () {
    $user = shFeatureUser();
    shFakeInventory();
    $recordId = shMakeRecord($user);

    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1hgcm82633a004352',
    ])->assertOk();

    $ctx = app(TenantContext::class);
    $edges = app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('inventory.vehicle')
        ->and($edges[0]['target_id'])->toBe('1HGCM82633A004352') // uppercased
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::ABOUT);

    $this->actingAs($user)->deleteJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352',
    ])->assertOk();
    expect(app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId))->toBe([]);
});

it('assigns a staff steward as a stewarded_by edge', function () {
    $user = shFeatureUser();
    shFakeStaff();
    $recordId = shMakeRecord($user);
    $empId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'staff.employee', 'targetId' => $empId,
    ])->assertOk();

    $ctx = app(TenantContext::class);
    $edges = app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('staff.employee')
        ->and($edges[0]['target_id'])->toBe($empId)
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::STEWARDED_BY);
});

it('rejects an unknown targetType', function () {
    $user = shFeatureUser();
    $recordId = shMakeRecord($user);

    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'customer.person', 'targetId' => 'x',
    ])->assertStatus(422);
});
```

- [ ] **Step 2: Run it — expect FAIL** (`bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/SpreadsheetsLinkTargetsTest.php`) — routes 404.

- [ ] **Step 3: Add the routes**

In `src/routes.php`, add the import `use Vctrs\Plugins\VbSpreadsheets\Http\Controllers\LinkTargetController;` and, inside the group:

```php
    // Cross-plugin link targets (optional seams — empty when the sibling is disabled).
    Route::get('/link-targets/inventory', [LinkTargetController::class, 'inventory'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('link-targets.inventory');
    Route::get('/link-targets/staff', [LinkTargetController::class, 'staff'])
        ->middleware('can:spreadsheets.manage.rooftop')->name('link-targets.staff');
    Route::post('/records/{id}/links', [LinkTargetController::class, 'attach'])
        ->middleware('can:spreadsheets.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.links.attach');
    Route::delete('/records/{id}/links', [LinkTargetController::class, 'detach'])
        ->middleware('can:spreadsheets.manage.rooftop')->where('id', '[0-9a-f-]{36}')->name('records.links.detach');
```

(These static/`{id}`-suffixed paths do not collide with the existing `[0-9a-f-]{36}`-constrained `{id}` routes.)

- [ ] **Step 4: Write `LinkTargetController`**

Create `src/Http/Controllers/LinkTargetController.php`:

```php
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
```

- [ ] **Step 5: Run it — expect PASS; then commit**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/SpreadsheetsLinkTargetsTest.php`
Expected: PASS (4 cases).

```bash
git add src/Http/Controllers/LinkTargetController.php src/routes.php tests/SpreadsheetsLinkTargetsTest.php
git commit -m "feat(linking): inventory + staff category-level link targets (Expand T2)"
```

---

### Task 3: Read exposure (`links` on record reads) + widget drill-through

**Files:**
- Modify: `src/Http/Controllers/RecordController.php` (`index()`/`activeRecords()`)
- Modify: `src/Http/Controllers/Concerns/LinksRecords.php` (add `resolveLinkLabel`)
- Modify: `manifest.json` (widget `route` for drill-through)
- Test: `tests/SpreadsheetsLinkReadTest.php`

**Interfaces:**
- Consumes: `SpreadsheetsRelation` (T1), `EntityReferenceService::resolveManyForSources`, optional Vault/Inventory/Staff directories.
- Produces: `GET /records` rows each gain `links: [{targetType, targetId, relation, label|null}]`.

- [ ] **Step 1: Write the failing read test**

Create `tests/SpreadsheetsLinkReadTest.php`. Reuse the fake directories; attach edges via the T2 endpoints; assert `index()` resolves labels.

```php
<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\Vault\VaultDirectory;

require_once __DIR__.'/sh_bootstrap.php';

function shFakeVault(string $title = 'Q3 COI'): void
{
    app()->instance(VaultDirectory::class, new class($title) extends VaultDirectory {
        public function __construct(public string $t) {}

        public function lookup(string $tenantType, string $tenantId, string $id): ?array
        {
            return ['id' => $id, 'title' => $this->t, 'document_class' => 'spreadsheet', 'current_version' => 2];
        }
    });
}

it('resolves links (vault + inventory + staff) on the records read', function () {
    $user = shFeatureUser();
    $vaultId = (string) Str::uuid();
    shFakeVault();
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $t, string $i, ?string $q = null, ?string $s = 'active', int $l = 20): array { return [['vin' => '1HGCM82633A004352', 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']]; }
        public function lookupByVin(string $t, string $i, string $vin): ?array { return ['vin' => strtoupper($vin), 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']; }
    });
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $t, string $i, ?string $d = null, ?string $s = null, int $l = 100): array { return [['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'display_name' => 'Sam Steward', 'department_name' => 'Ops']]; }
        public function lookup(string $t, string $i, string $id): ?array { return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops']; }
    });

    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Linked Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');
    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", ['targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352'])->assertOk();
    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", ['targetType' => 'staff.employee', 'targetId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'])->assertOk();

    $rows = $this->actingAs($user)->getJson('/api/v1/spreadsheets/records')->assertOk()->json('data.records');
    $record = collect($rows)->firstWhere('id', $recordId);
    $links = collect($record['links']);

    expect($links)->toHaveCount(3);
    expect($links->firstWhere('targetType', 'vault.document')['label'])->toBe('Q3 COI');
    expect($links->firstWhere('targetType', 'inventory.vehicle')['label'])->toBe('2021 Honda Accord EX');
    expect($links->firstWhere('targetType', 'staff.employee')['label'])->toBe('Sam Steward');
});

it('returns records with an empty links array and null labels when seams are unavailable', function () {
    $user = shFeatureUser();
    $vaultId = (string) Str::uuid();
    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');

    // vault edge exists (written in store) but no directory bound → label null, no crash
    $rows = $this->actingAs($user)->getJson('/api/v1/spreadsheets/records')->assertOk()->json('data.records');
    $record = collect($rows)->firstWhere('id', $recordId);
    expect($record['links'])->toHaveCount(1)
        ->and($record['links'][0]['targetType'])->toBe('vault.document')
        ->and($record['links'][0]['label'])->toBeNull();
});
```

- [ ] **Step 2: Run it — expect FAIL** (`bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/SpreadsheetsLinkReadTest.php`) — no `links` key.

- [ ] **Step 3: Add a resolver + enrich `index()`**

Add to `src/Http/Controllers/Concerns/LinksRecords.php` a read helper (keep resolution here so it is testable + reused):

```php
    /**
     * Resolve an edge's display label via the optional directory seams. Guarded —
     * returns null when the seam is unavailable or the target is gone. Accepts a
     * per-request cache array (by "type|id") so repeated targets resolve once.
     *
     * @param  array{target_type: string, target_id: string, relation: string}  $edge
     * @param  array<string, ?string>  $cache
     */
    protected function resolveLinkLabel(array $edge, TenantContext $ctx, array &$cache): ?string
    {
        $key = $edge['target_type'].'|'.$edge['target_id'];
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $tt = $ctx->activeTenantType();
        $tid = $ctx->activeTenantId();
        $label = null;

        if ($edge['target_type'] === \Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation::VAULT_TARGET_TYPE
            && class_exists(\Vctrs\Plugins\Vault\VaultDirectory::class) && app()->bound(\Vctrs\Plugins\Vault\VaultDirectory::class)) {
            $doc = app(\Vctrs\Plugins\Vault\VaultDirectory::class)->lookup($tt, $tid, $edge['target_id']);
            $label = $doc['title'] ?? null;
        } elseif ($edge['target_type'] === \Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation::INVENTORY_TARGET_TYPE
            && class_exists(\Vctrs\Plugins\InventoryHub\InventoryDirectory::class) && app()->bound(\Vctrs\Plugins\InventoryHub\InventoryDirectory::class)) {
            $v = app(\Vctrs\Plugins\InventoryHub\InventoryDirectory::class)->lookupByVin($tt, $tid, $edge['target_id']);
            $label = $v ? (trim(implode(' ', array_filter([$v['year'] ?? null, $v['make'] ?? null, $v['model'] ?? null, $v['trim'] ?? null]))) ?: ($v['vin'] ?? null)) : null;
        } elseif ($edge['target_type'] === \Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation::STAFF_TARGET_TYPE
            && class_exists(\Vctrs\Plugins\StaffHub\StaffDirectory::class) && app()->bound(\Vctrs\Plugins\StaffHub\StaffDirectory::class)) {
            $emp = app(\Vctrs\Plugins\StaffHub\StaffDirectory::class)->lookup($tt, $tid, $edge['target_id']);
            $label = $emp['display_name'] ?? null;
        }

        return $cache[$key] = $label;
    }
```

Then rewrite `RecordController::index()`/`activeRecords()` to attach `links`:

```php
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
```

Add the imports `use App\Support\EntityReferenceService;` and `use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;` to `RecordController` if not already present from T1. The old private `activeRecords()` may be removed if now unused (full purge — no dead code), or kept only if another method calls it (it isn't).

- [ ] **Step 4: Widget drill-through**

In `manifest.json`, add a drill-through target to the widget spec. First VERIFY the plugin's own view URL: grep how the plugin's nav href/view path is formed (check `manifest.json` `nav` + how the host builds an extracted plugin's view route, e.g. `PluginManager` → `/dashboard/plugins/vb-spreadsheets/view`). Use that verbatim. Change the widget entry from:

```json
{ "key": "spreadsheets.connectedCount", "title": "Connected spreadsheets", "permission": "spreadsheets.view.rooftop" }
```

to add `"route": "<the verified view URL>"` (e.g. `"/dashboard/plugins/vb-spreadsheets/view"`). If — and only if — the manifest widget-spec `route` field is NOT consumed by the host widget renderer for this plugin type (confirm via the in-tree examples `plugins/inventory-hub/manifest.json` using `route`), DEFER D: leave the widget unchanged and note it in the report + CHANGELOG omission. Do NOT modify any core widget file.

- [ ] **Step 5: Run it — expect PASS; then commit**

Run: `bash scripts/test-in-app.sh tests/Feature/Plugins/VbSpreadsheets/SpreadsheetsLinkReadTest.php`
Expected: PASS (2 cases). Also run `SpreadsheetsRecordsTest.php` for no regression (the `index` shape changed — confirm existing assertions still hold; if an existing test asserts the raw record shape, the `records` array now carries the same fields plus `links`, so `toArray()`-based field assertions still pass).

```bash
git add src/Http/Controllers/RecordController.php src/Http/Controllers/Concerns/LinksRecords.php manifest.json tests/SpreadsheetsLinkReadTest.php
git commit -m "feat(linking): resolve + expose entity links on records read + widget drill-through (Expand T3)"
```

---

### Task 4: UI — RecordForm tag sections + Viewer link badges

**Files:**
- Modify: `ui/entry.tsx`
- Modify: `ui/__tests__/entry.test.tsx`
- Build: regenerate `dist/entry.js` via `npm run build` (gitignored — NOT committed)

**Interfaces:**
- Consumes: `GET /link-targets/inventory` → `{vehicles:[{vin,label}]}`; `GET /link-targets/staff` → `{employees:[{id,display_name}]}`; `POST/DELETE /records/{id}/links` `{targetType,targetId}`; each record from `/records` now carries `links:[{targetType,targetId,relation,label}]`.

- [ ] **Step 1: Inspect the current UI + test idiom**

Re-read `ui/entry.tsx` (the `useQuery` hook at ~`:109`, `api = createApiClient(...)` at `:46`, `RecordForm` ~`:331-468`, `Viewer` ~`:180-328`) and `ui/__tests__/entry.test.tsx`. Match the `R.createElement` idiom (no JSX), `useQuery` for reads, and `api.post/api.delete` for mutations (X-XSRF auto-attaches). No new deps.

- [ ] **Step 2: Add failing vitest cases**

In `ui/__tests__/entry.test.tsx`, mirror the existing mock style. Add cases: (a) a record whose `links` include a `vault.document` with a label renders a badge showing that label; (b) in `RecordForm`, selecting an inventory vehicle from the picker issues `POST /records/{id}/links` with `{targetType:'inventory.vehicle', targetId:<vin>}`; (c) selecting a staff steward issues `POST` with `{targetType:'staff.employee', targetId:<id>}`; (d) the inventory/staff tag section is HIDDEN when its picker endpoint returns an empty list. Stub `/link-targets/inventory` and `/link-targets/staff` via the existing fetch/axios mock.

- [ ] **Step 3: Run vitest — expect FAIL** (`npm test`) — the new cases fail.

- [ ] **Step 4: Implement the UI**

- In `RecordForm` (edit mode has a record `id`; the tag sections only make sense once the record exists — show them only when editing an existing record, i.e. an `id` is present): add two independent sections, Inventory and Staff. Each: a `useQuery` over its link-targets route; a `<select>`/search list of options; on choose, `api.post('/records/'+id+'/links', {targetType, targetId})` (inventory `targetId` = the option's `vin`; staff `targetId` = the option's `id`) then re-fetch the records query so `links` refresh. Show current tags (read from the record's `links`, filtered by relation) as removable chips → `api.delete('/records/'+id+'/links', {data: {targetType, targetId}})`. HIDE the whole section when its picker list is empty (seam unavailable). Match `useQuery`/`R.createElement`.
- In `Viewer` (active-record panel `:259-289` + connected table `:291-326`): render each record's `links` as small `Badge`s — vault (`IconFileSpreadsheet` + `label`), inventory (`🚗`/an inline icon + `label`), staff (`👤`/an inline icon + `label`). Skip a link whose `label` is null (seam unavailable) OR render the raw `targetId` — pick the simpler correct path (prefer skipping null-label links from the badge row, they add no info).
- Keep everything client-side; no new dependencies.

- [ ] **Step 5: Run vitest — expect PASS; then build**

Run: `npm test` → all pass. Then `npm run build` → succeeds (this repo has no `tsc`; the build is the compile gate). Confirm `git status` shows `dist/` untracked/ignored, NOT staged.

- [ ] **Step 6: Commit (source + test only, NOT dist)**

```bash
git add ui/entry.tsx ui/__tests__/entry.test.tsx
git commit -m "feat(ui): inventory/staff tag pickers + link badges on spreadsheet records (Expand T4)"
```

---

## Final gate (controller runs after T4 review is clean)

1. Bump `manifest.json` `version` 1.0.0 → **1.1.0**.
2. Prepend a `## [1.1.0]` CHANGELOG entry: **Added** (vault-evidence entity_reference edge mirrored from `vault_document_id`; inventory-vehicle + staff-steward category-level tags via guarded seams; `links` resolution on the records read; `FeedEventRequested` emission on connect/update; widget drill-through — omit this line if D was deferred) + **Changed** (none / note the index response now carries a `links` array per record). Commit `chore(release): vb-spreadsheets v1.1.0 — cross-plugin linking (Expand)`.
3. Run the full suite: `bash scripts/test-in-app.sh` — expect green except any PROVEN-pre-existing failures (verify base-identical before accepting). Re-run signing tests (`SignedInstallBootTest`, `SigningByteCompatTest`) after the bump. Run `npm test` + `npm run build`.
4. Whole-branch Opus review over `main..HEAD` (`scripts/review-package $(git merge-base main HEAD) HEAD`). Then STOP for owner Touchpoint 5 (build-zip + sign angusfox + publish v1.1.0). Do NOT merge/push/release.
