# Changelog

All notable changes to Spreadsheets are documented here.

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
