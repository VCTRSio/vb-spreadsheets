# Changelog

All notable changes to Spreadsheets are documented here.

## [1.1.3] - 2026-08-19

Source-hygiene release. No behaviour change, no schema change, no stored-data change.

### Changed

- **Relation vocabulary now aliases core.** `SpreadsheetsRelation::EVIDENCE`, `::ABOUT` and `::STEWARDED_BY` reference
  `App\Support\EntityRelation`'s constants instead of redeclaring their string literals.
  As with the entity types, the values are byte-identical to what is already stored in
  `entity_references.relation`, so this is a no-op on disk. `ABOUT` / `STEWARDED_BY` were promoted into core on 2026-08-06 **from this plugin's own
  vocabulary** — core's `EntityRelation` docblocks name `vb-spreadsheets.record` as their
  origin, so this release is that promotion finally taking effect.

- **Entity-type constants now alias core.** `SpreadsheetsRelation::VAULT_TARGET_TYPE`, `::INVENTORY_TARGET_TYPE` and `::STAFF_TARGET_TYPE` reference `App\Support\EntityType`'s
  constants instead of redeclaring their string literals. The values are byte-identical to
  what is already stored in `entity_references`, so this is a no-op on disk — no migration
  required. `SOURCE_TYPE` remains a literal: plugin-owned source types are namespaced to this plugin and have no core registry entry, since `EntityType` catalogs the shared cross-plugin nouns rather than each plugin's own row types.

### Fixed

- **Corrects an inaccurate note shipped in earlier releases.** They justified leaving the
  entity-type constants plugin-local by stating core had no registry for them. That was
  wrong on both counts: `App\Support\EntityType` already existed and simply had no adopters
  anywhere in core or the plugin fleet, and `App\Support\EntityRelation` had already been
  given these very verbs. The notes are corrected in `SpreadsheetsRelation`'s docblock and both sets
  of constants are now aliased to their registries as they should have been. Documentation
  only — the prior code was correct and no stored data was ever affected.

### Added

- Vocabulary coverage pinning the literal on-disk strings for **both** the entity types and
  the relation verbs, asserting the `EntityType` and `EntityRelation` aliasing, asserting the
  verbs are `EntityRelation::isValid()`, and asserting the plugin-owned source type is
  correctly *absent* from the core registry. Pinning the literal alongside the alias is what
  proves the change is byte-identical on disk.

## [1.1.2] - 2026-08-06

### Changed
- `VaultDocumentResolver` now reads every vault document through the core
  `Vctrs\Plugins\Vault\VaultDirectory::resolveContent` seam and drops its direct
  `Vctrs\Plugins\Vault\Models\{Document, DocumentVersion}` imports — the plugin no
  longer touches vault's Eloquent models. Behavior, messages, and the spreadsheet
  MIME allowlist (incl. the T2B-12 QOL divergence) are unchanged. Note: the
  eligible-documents picker now does a bounded N+1 (one `resolveContent` per
  candidate, list capped at ≤100 by the seam) to recover each candidate's MIME,
  since the list seam omits it; a future batch-mime seam could remove it.

## [1.1.1] - 2026-08-05

### Fixed
- Restoring a soft-deleted record now re-creates its `vault.document` **evidence**
  edge from the retained `vault_document_id` column (soft-delete's `unlinkAllEdges`
  had removed it and the base restore only cleared `deleted_at`, so the record came
  back edge-less). `RecordAdminController::restore` re-links via the idempotent
  `reconcileVaultEdge` helper. Limitation: the **inventory** (`about`) and **staff**
  (`stewarded_by`) tag edges are NOT recoverable on restore — their only store was
  the edge rows themselves (no retained source column on the record), so once
  soft-delete removed them there is nothing to reconstruct from; re-tag via the link
  pickers.
- `DELETE /records/{id}/links` (detach) now validates the record exists
  (tenant-scoped) and returns **404** for an unknown id, matching `attach`'s behavior
  instead of silently no-op'ing.
- `POST /records/{id}/links` (attach) now returns **422** when the target's sibling
  directory seam is unavailable, rather than creating an edge whose label can never
  resolve (the picker UI already hides these, but a direct API call could reach it).

## [1.1.0] - 2026-08-05

### Added
- Cross-plugin linking via the host `App\Support\EntityReferenceService` edge
  primitive, using a plugin-local relation vocabulary (`SpreadsheetsRelation`):
  - A `vault.document` **evidence** edge mirrored from a record's
    `vault_document_id` — reconciled on connect/update and cleared on
    soft-delete (`LinksRecords` trait).
  - **inventory-vehicle** (`about`) and **staff-steward** (`stewarded_by`)
    category-level tags through guarded, optional sibling directory seams
    (`InventoryDirectory` keyed on VIN, `StaffDirectory` keyed on employee id):
    picker endpoints `GET /link-targets/inventory|staff` and assign/unassign
    `POST`/`DELETE /records/{id}/links` (`LinkTargetController`). Endpoints
    degrade to an empty list when the sibling plugin is disabled.
- Resolved `links` on the records read: `GET /records` rows now each carry a
  `links: [{targetType, targetId, relation, label}]` array, resolved live at
  read time via a single batched `resolveManyForSources` lookup plus guarded
  per-seam label resolution (`label` is null when the resolving sibling is
  unavailable — no name-cache drift).
- `FeedEventRequested` emission on record connect and update (best-effort; the
  feed plugin's listener is the sole consumer, a no-op when absent).
- Widget drill-through: the "Connected spreadsheets" dashboard widget links to
  the plugin view via a manifest `route`.
- UI (`ui/entry.tsx`): RecordForm inventory/staff tag sections with removable
  chips (shown only when editing an existing record; hidden when a picker is
  empty) and Viewer link badges.

### Changed
- The `GET /records` response now carries a `links` array on each record (purely
  additive — all existing fields are unchanged). The denormalized
  `vault_document_id` column is retained as the source of truth; the evidence
  edge is written alongside it.

## [1.0.0] - 2026-07-15

### Added
- First-party PHP-native plugin scaffold extracted from the VCTRbase monorepo
  (`plugins/spreadsheets`), reshaped as a standalone signed release repo in the
  `Vctrs\Plugins\VbSpreadsheets` namespace (kebab-cases to the install slug
  `vb-spreadsheets`, which the host's `RuntimeAutoloader` maps for autoloading).
- Viewer + manage for connected spreadsheets: connect/edit/reorder/remove
  (`RecordController`) plus an audited admin lifecycle soft-delete/restore
  (`RecordAdminController`).
- Source engine (`SpreadsheetSourceBuilder`): `google_sheet` (docs.google.com →
  `/preview` embed) and `microsoft_embed` (SharePoint / OneDrive / Office /
  officeapps.live.com / 1drv.ms host allowlist), delegating `vault_excel` to
  `VaultDocumentResolver`.
- Vault integration (`VaultDocumentResolver`): the single seam to the sibling vault
  plugin — reads `Document`/`DocumentVersion`, re-signs a short-lived `ObjectStore`
  download URL, and degrades gracefully when vault is disabled.
- A "Connected spreadsheets" dashboard widget.
- Release tooling copied from the vb-prana-buzz skeleton: signed release artifact
  via `tools/sign.php` + `tools/verify.php`.

### Divergences from the in-monorepo plugin
- The migration reproduces the platform's fail-closed tenant row-level-security
  posture on `spreadsheets_records` (`tenant_type`/`tenant_id`, `FORCE ROW LEVEL
  SECURITY`, fail-closed policy). `tenant_type` native pg enum → `string` (the RLS
  predicate casts `(tenant_type)::text`, so it is enum/string agnostic).
- The former Inertia `Spreadsheets/Index` + `Spreadsheets/Manage` pages are replaced
  by one client-fetch ESM bundle (`ui/entry.tsx`) reading/writing the canonical
  `ApiResponse` envelope on the session-authed `/api/v1/spreadsheets/*` surface.
- Admin lifecycle routes return the `ApiResponse` envelope via the plugin's own
  `Http\Controllers\Admin\AdminController` (JSON copy of core's redirect-based
  `PluginAdminController`).
- The vault coupling stays in-process (vault remains in-tree); `vault_excel`-path
  tests skip in the standalone harness (no vault) and are recorded as a coverage gap.
- MIME allowlist (QOL T2B-12): `text/plain` is intentionally dropped from the
  spreadsheet MIME allowlist.
