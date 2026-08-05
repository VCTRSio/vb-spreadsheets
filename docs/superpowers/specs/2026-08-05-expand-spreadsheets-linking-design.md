# vb-spreadsheets Expand (Linking) — Design

**Date:** 2026-08-05
**Plugin:** `vb-spreadsheets` (namespace `Vctrs\Plugins\VbSpreadsheets`), v1.0.0 → **v1.1.0**
**Branch:** `feat/expand-linking` (base `main` `f1ab87c`)
**Recon:** `../../vctrbase-php/.superpowers/sdd/spreadsheets-recon.md` (facts + file:lines)
**Research:** `../../vctrbase-php/docs/research/marketplace/vb-spreadsheets.md`

## Goal

Make the spreadsheets plugin a first-class cross-plugin citizen without touching the host
core: mirror its already-live-but-invisible `vault_document_id` into a visible
`entity_references` edge, add optional whole-sheet tagging to inventory vehicles and staff
stewards, surface those links on reads, emit feed events (the plugin fires none today), and
wire the dashboard widget drill-through.

## Scope (owner-approved 2026-08-05)

**In (all Additive, zero-core):**
- **A. Vault-evidence edge** — mirror `vault_document_id` → `entity_references` `evidence` edge.
- **C. Feed events** — emit `FeedEventRequested` on record connect/update.
- **E. Inventory + Staff category-level tags (build)** — optional guarded-seam pickers +
  edges (`about`→`inventory.vehicle`, `stewarded_by`→`staff.employee`).
- **B. Read exposure** — resolve + attach a `links` block to record reads.
- **D. Widget drill-through** — `connectedCount` widget → view page.

**Deferred (owner, → backlog):**
- **Vault seam-hygiene refactor** (drop the direct `Vctrs\Plugins\Vault\Models\{Document,DocumentVersion}`
  import in `VaultDocumentResolver`). NOT zero-core achievable: the host `VaultDirectory`
  SAFE_FIELDS (`[id,title,document_class,current_version]`) lacks the `mime_type`/`storage_key`
  the resolver needs for MIME-filtered listing + `signedDownloadUrl`. A proper fix requires
  extending `VaultDirectory` inside `vctrbase-php` (core, owner-allowlist). Logged to the
  deferred-work backlog to weigh against the other P1 shared-core candidates after all 8
  plugins are expanded.
- Structured-sheet parsing / VIN validation, "snapshot external embed → owned Vault
  document", governed `category` taxonomy — data-engine features, out of scope for a linking
  pass. Backlog.

## Global constraints

- **Core Change Firewall — ZERO edits to `../../vctrbase-php`.** Audit
  `git -C ../../vctrbase-php status --porcelain` empty after every task. Docs/tests live in
  the plugin repo (firewall-exempt).
- **Additive only.** No RLS/tenant-isolation relaxation. No NEW direct imports of sibling
  plugin models — consume only the sanctioned host seams via `app()`:
  `App\Support\EntityReferenceService`, `App\Support\TenantContext`,
  `App\Events\FeedEventRequested` (core event), and the OPTIONAL directory seams
  `Vctrs\Plugins\Vault\VaultDirectory`, `Vctrs\Plugins\InventoryHub\InventoryDirectory`,
  `Vctrs\Plugins\StaffHub\StaffDirectory` (each guarded `class_exists(...) && app()->bound(...)`,
  degrading to empty/null, never throwing). (The plugin's PRE-EXISTING direct vault-model
  import in `VaultDocumentResolver` is out of scope — see Deferred — and is not extended.)
- **Namespace is `Vctrs\Plugins\VbSpreadsheets`.**
- `EntityReferenceService::link()` does NOT validate the relation string against core
  `EntityRelation`; relation vocabulary is a **plugin-local** `Support\SpreadsheetsRelation`
  class (same pattern as `VendorRelation`/`OemCertRelation`/`RecallRelation`/`LoanerRelation`).

## Host seam signatures (confirmed at core MAIN HEAD `dda744c`)

- `EntityReferenceService::link($tt,$tid,$srcType,$srcId,$tgtType,$tgtId,$relation,$createdBy=null): string`
  (idempotent firstOrCreate); `unlink($tt,$tid,$srcType,$srcId,$tgtType,$tgtId,$relation): void`;
  `forSource($tt,$tid,$srcType,$srcId): list<{target_type,target_id,relation}>`;
  `resolveManyForSources($tt,$tid,$srcType, array $srcIds): array<string, list<{target_type,target_id,relation}>>`
  (map keyed by EVERY requested id, empty list for id with no links).
- `VaultDirectory::lookup($tt,$tid,$id): ?array` → `[id,title,document_class,current_version]`
  (SAFE_FIELDS). Optional seam.
- `InventoryDirectory::search($tt,$tid,?$query=null,?$status='active',$limit=20): array` →
  rows of PICKER_FIELDS `[vin,stock_number,year,make,model,trim,exterior_color,condition,status]`
  — **NO `id` field**; `lookupByVin($tt,$tid,$vin): ?array` → PICKER_FIELDS (uppercases the vin).
  **Consequence: the inventory link keys on VIN**, not a UUID. Optional seam.
- `StaffDirectory::listAssignable($tt,$tid,?$dept=null,?$search=null,$limit=100): array` →
  SAFE_FIELDS rows (have `id`, `display_name`, `department_name`; NO email);
  `lookup($tt,$tid,$id): ?array` → SAFE_FIELDS. Optional seam.
- `FeedEventRequested` (core event, `App\Events\FeedEventRequested`) — 13-arg NAMED constructor:
  `tenantType,tenantId,actorType,actorId,sourceType,sourceId,pluginNamespace,eventType,summary,priority='normal',tags=[],detailPayload=[],traceId=''`.
  Fired via `event(new FeedEventRequested(...))` wrapped in `try/catch { report($e); }` (the
  feed plugin's `WriteFeedEvent` is the sole listener; absent in the standalone test harness →
  a no-op, so tests assert dispatch via `Event::fake`, never a `feed_events` row).

## Relation vocab — `src/Support/SpreadsheetsRelation.php`

```
SOURCE_TYPE        = 'vb-spreadsheets.record'
EVIDENCE           = 'evidence'          VAULT_TARGET_TYPE     = 'vault.document'
ABOUT              = 'about'             INVENTORY_TARGET_TYPE = 'inventory.vehicle'   (target_id = VIN)
STEWARDED_BY       = 'stewarded_by'      STAFF_TARGET_TYPE     = 'staff.employee'     (target_id = employee id)
```
`EVIDENCE`/`ABOUT` reuse core `EntityRelation` shared-vocabulary string values verbatim;
`link()` doesn't validate, so redeclaring here keeps the pass zero-core.

## Component A — Vault-evidence edge

`spreadsheets_records.vault_document_id` (migration `:39`, written by `SpreadsheetSourceBuilder`,
read by `VaultDocumentResolver::signedDownloadUrl`) is fully live but invisible to
`entity_references`. Mirror it as an `evidence` edge, additively (column stays load-bearing).

- **On `store()`** (`RecordController.php:57-72`): after `SpreadsheetRecord::create(...)`, INSIDE
  the same `DB::transaction`, if the new `vault_document_id` is non-empty, `link(record → vault.document 'evidence')`.
- **On `update()`** (`:84-103`): capture `$previous = $record->vault_document_id` from the
  `lockForUpdate()` read BEFORE the update; INSIDE the txn reconcile — unlink the previous
  target when it changed & was non-empty, link the new when non-empty (source id = the record id).
- **On `destroy()`** (`:112-122`): INSIDE the txn, `unlinkAllEdges(record)` — `forSource(...)`
  then `unlink(...)` each returned edge. This deliberately clears the vault edge AND (once E
  ships) the `about`/`stewarded_by` edges, so a soft-deleted sheet stops appearing in any other
  plugin's `forTarget(...)`. (Restore does not re-link — a soft-deleted record's tags are gone;
  acceptable, admin restore is a rescue op. Noted as a known minor.)

Edge writes go through a small controller-local helper set (a `LinksRecords` trait):
`reconcileVaultEdge($ctx,$recordId,?$prev,?$new)`, `unlinkAllEdges($ctx,$recordId)`. No new seam
guard needed — `EntityReferenceService` is core and always present.

## Component C — Feed events

Fire `FeedEventRequested` (try/catch, after the txn commits):
- `store()` → `eventType='spreadsheets.record.connected'`, `summary="Spreadsheet connected: {name}"`.
- `update()` → `eventType='spreadsheets.record.updated'`, `summary="Spreadsheet updated: {name}"`.
- Common args: `tenantType/tenantId` from the record, `actorType='user'`, `actorId=$ctx->userId()`,
  `sourceType='vb-spreadsheets'`, `sourceId=(string)$record->id`, `pluginNamespace='vb-spreadsheets'`.
  (Mirrors context-hub's `RecordController` firing idiom.)

## Component E — Inventory + Staff category-level tags (build)

Optional whole-sheet tags, applied after creation via manage-form pickers, each an `entity_references`
edge. NO schema change — the edges ARE the storage.

- **Picker routes** (gated `spreadsheets.manage.rooftop`), guarded → empty list when the seam is
  unavailable:
  - `GET api/v1/spreadsheets/link-targets/inventory?q=` → `{vehicles:[{vin,label}]}` via
    `InventoryDirectory::search` (label = trimmed `"{year} {make} {model} {trim}"`).
  - `GET api/v1/spreadsheets/link-targets/staff?q=` → `{employees:[{id,display_name}]}` via
    `StaffDirectory::listAssignable`.
- **Assign / unassign** (gated `spreadsheets.manage.rooftop`, record `id` constrained `[0-9a-f-]{36}`):
  - `POST api/v1/spreadsheets/records/{id}/links` body `{targetType, targetId}` —
    `targetType ∈ {inventory.vehicle, staff.employee}`; inventory `targetId` = a VIN string
    (uppercased), staff `targetId` = a uuid. Relation derived from targetType
    (`inventory.vehicle→about`, `staff.employee→stewarded_by`). Verifies the record is active,
    then `link(...)` in one txn.
  - `DELETE api/v1/spreadsheets/records/{id}/links` body `{targetType, targetId}` → `unlink(...)`.
- The relation for a given targetType is fixed server-side (client never picks the relation).

## Component B — Read exposure

`RecordController::index()` (`activeRecords()`, `:169-176`) attaches a resolved `links` array to
each record:
1. One batched `resolveManyForSources($tt,$tid, SOURCE_TYPE, $allRecordIds)` — no N+1 on edges.
2. Resolve each distinct edge target to a display label (dedupe targets so each is resolved once):
   - `vault.document` → `VaultDirectory::lookup` `.title` (guarded; null when vault unavailable).
   - `inventory.vehicle` → `InventoryDirectory::lookupByVin` (guarded; label from PICKER_FIELDS).
   - `staff.employee` → `StaffDirectory::lookup` `.display_name` (guarded).
3. Each record gains `links: [{targetType, targetId, relation, label|null}]`. Unavailable seam →
   `label` null, never a crash. (`index()` currently returns raw models; it will map each model to
   an array + the `links` key — preserving all existing fields the UI reads.)

## Component D — Widget drill-through

The `spreadsheets.connectedCount` widget (`SpreadsheetsServiceProvider.php:34-42`) is a dead-end
count. Add a drill-through link to the plugin view page **iff** the host widget contract supports a
link/route field (implementer verifies against a sibling plugin's widget definition). If the widget
schema has no link affordance, DEFER D to the backlog and note it — do NOT invent a core contract.

## UI (client-fetch ESM `ui/entry.tsx`, `R.createElement`, no JSX)

- **`RecordForm`** (`entry.tsx:331-468`): below the existing source fields, add two OPTIONAL,
  independent tag sections — Inventory and Staff — each: a search box → picker list (from the new
  link-target routes via `useQuery`), current tags shown as removable chips. Selecting adds
  (`POST …/links`); removing deletes (`DELETE …/links`); after either, invalidate the records query
  so the `links` refresh. Each section HIDES when its picker returns empty (seam unavailable).
- **`Viewer` active panel + connected table** (`:259-326`): render the resolved `links` as small
  badges (`📄 {vaultTitle}`, `🚗 {vehicleLabel}`, `👤 {steward}`), read from each record's `links`.
- Match the file's existing `apiGet`/axios/`R.createElement` idiom; no new deps. `dist/entry.js`
  rebuilt via `npm run build`, NOT committed (gitignored).

## Testing

Harness `bash scripts/test-in-app.sh [path]` (private DB `vctrs_test_spreadsheets`, throwaway
worktree on core `dda744c`, bootstrap `tests/sh_bootstrap.php` — `shRunMigrations`/`shBindTenant`/
`shInstallSignedAndBoot`/`shVaultAvailable`/`shZip`). The standalone harness installs vb-spreadsheets
ALONE — vault/inventory/staff siblings are NOT enabled — so tests bind FAKE directory seams via
`app()->instance(VaultDirectory::class|InventoryDirectory::class|StaffDirectory::class, new class extends …)`
(same technique vendor-manager used). Feed assertions use `Event::fake([FeedEventRequested::class])`.
**Pre-flight the `entity_references` core table exists in the restored test DB** (it is a core
migration present at `dda744c`); if a write fails with `relation "entity_references" does not exist`,
surface it as a harness/dump gap (analogous to vendor-manager's bootstrap enable fix) rather than
working around it. Re-run signing tests (`SignedInstallBootTest`, `SigningByteCompatTest`) after the
version bump. UI: `ui/__tests__/entry.test.tsx` + `npm test` + `npm run build`.

## Non-goals / deferred

- Vault seam-hygiene refactor (core-touching — backlog).
- Structured parsing / VIN-cell validation / snapshot-to-vault / governed category taxonomy (data
  engine — backlog).
- Row-level (per-cell) entity links — the plugin has no row model; category-level tags only.

## SDD shape (~4 tasks + final gate)

1. **T1** — `SpreadsheetsRelation` vocab + `LinksRecords` trait + vault-evidence edge (reconcile on
   store/update, unlinkAll on destroy) + `FeedEventRequested` on connect/update (A + C).
2. **T2** — Inventory + Staff pickers + assign/unassign edge endpoints (E).
3. **T3** — Read exposure: `links` resolution attached to `index()` (B) + widget drill-through (D,
   iff supported).
4. **T4** — UI: RecordForm inventory/staff tag sections + Viewer link badges (B/E UI) + vitest + build.

Final gate: manifest v1.1.0 + CHANGELOG (Added/Changed) + full suite + re-run signing tests +
whole-branch Opus review (`main..HEAD`) → stop for owner Touchpoint 5.
