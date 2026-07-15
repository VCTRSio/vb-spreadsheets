# Spreadsheets

**Connect and view spreadsheets in VCTRbase.** Embed Google Sheets and
Microsoft-hosted workbooks, or view Vault-backed Excel/CSV files — each
tenant-scoped, permission-gated, and rendered inside the dashboard.

**Verified · by Carmelo Santana.** First-party, signed, PHP-native plugin.
Slug `vb-spreadsheets` · namespace `Vctrs\Plugins\VbSpreadsheets`. Ships from
outside the monorepo and is autoloaded by `App\Plugins\RuntimeAutoloader`. Its
release ZIP is signed with the VCTRS Ed25519 key (`keyId vctrs-ed25519-2026`), so
it installs as **Verified** and its server code boots under the
`signed_first_party` trust tier. **Touches no core files.**

## What it does (v1.0)

- **Viewer** — a tabbed viewer of the rooftop's connected spreadsheets. Google
  Sheets and Microsoft workbooks render in a sandboxed iframe; Vault-backed files
  offer an authenticated download.
- **Manage** — connect, edit, reorder, and remove spreadsheets
  (`RecordController`), plus an audited admin lifecycle (soft-delete/restore) via
  `RecordAdminController`.
- **Source engine** — `SpreadsheetSourceBuilder` normalizes + allowlists
  `google_sheet` (docs.google.com → `/preview` embed) and `microsoft_embed`
  (SharePoint / OneDrive / Office / 1drv.ms hosts), and delegates `vault_excel` to
  `VaultDocumentResolver`.
- **Vault integration** — `VaultDocumentResolver` is the single seam to the
  sibling **vault** plugin: it reads vault's `Document`/`DocumentVersion` models and
  re-signs a short-lived `ObjectStore` download URL. It degrades gracefully when
  vault is disabled (empty picker + a field-level validation error, never a fatal).
- **Widget** — a "Connected spreadsheets" dashboard metric.

## Install

Spreadsheets is distributed through the VCTRbase marketplace as a **signed release
artifact**. Install it from **Dashboard → Marketplace** (or the plugin admin at
`/dashboard/plugins`): pick Spreadsheets, and the platform downloads the release
ZIP, verifies its Ed25519 signature against the trusted keyring, and boots the
server code under the `signed_first_party` trust tier.

Manual/offline install of a specific release:

```bash
# download the release assets for the tag you want, e.g. v1.0.0
gh release download v1.0.0 -R VCTRSio/vb-spreadsheets \
  -p 'vb-spreadsheets-1.0.0.zip' -p 'vb-spreadsheets-1.0.0.zip.sig'
# upload the .zip (+ .sig) at /dashboard/plugins — the installer verifies the
# signature against keyId "vctrs-ed25519-2026" before enabling server code.
```

## Usage

Once enabled, the dashboard UI lives at `/dashboard/plugins/vb-spreadsheets/view`
and is tenant-scoped and permission-gated. Its data path is the session-authed
`/api/v1/spreadsheets/*` API.

Permissions: `spreadsheets.view.rooftop`, `spreadsheets.manage.rooftop`,
`spreadsheets.admin.manage.rooftop`.

## Notable divergences from the in-monorepo plugin

Extracting Spreadsheets out of the monorepo forces deliberate divergences from the
in-tree `plugins/spreadsheets`. Each is faithful to the platform contract but must
be reproduced standalone.

1. **Migrations reproduce fail-closed tenant RLS.** As an extracted plugin,
   Spreadsheets owns its own schema. Its migration recreates the platform's
   row-level-security posture on `spreadsheets_records`: `tenant_type`/`tenant_id`
   columns and `FORCE ROW LEVEL SECURITY` with the fail-closed tenant-isolation
   policy, so a query without a tenant GUC set returns nothing rather than
   everything. (The baseline schema shipped a fail-OPEN policy with no FORCE; a
   clean external install is never swept by core's `enforce_real_rls`, so the
   migration reproduces the fail-closed posture itself.)

2. **Client-fetch ESM UI over the `session-api` group.** The former Inertia
   `Spreadsheets/Index` + `Spreadsheets/Manage` pages are replaced by one ESM
   bundle (`ui/entry.tsx`) that reads/writes exclusively through the canonical
   `ApiResponse` envelope on `/api/v1/spreadsheets/*` (Sanctum SPA cookie + tenant
   context + the RLS tenant GUC). Extracted plugins deliver their React via
   client-fetch only — they leave the core Vite build.

3. **Own JSON admin base.** The admin lifecycle routes moved to
   `/api/v1/spreadsheets/records/{id}/admin` and return the `ApiResponse` envelope
   via the plugin's own `Http\Controllers\Admin\AdminController` (a faithful JSON
   copy of core's redirect-based `PluginAdminController`), consumed by the ESM UI.

4. **Vault coupling stays in-process.** `VaultDocumentResolver` still reads the
   sibling vault plugin's Eloquent models directly — vault stays in-tree, so this
   resolves at runtime in the shared container. The coupling is guarded by
   `class_exists(Document::class) && PluginManager::isEnabled('vault')`, so a host
   without vault degrades gracefully. The `vault_excel`-path tests cannot run in the
   standalone harness (no vault) and are recorded as a coverage gap (Gotcha #10).

5. **MIME allowlist (QOL T2B-12).** `VaultDocumentResolver` intentionally drops
   `text/plain` from the spreadsheet MIME allowlist (the reference `validation.ts`
   admitted it), accepting only real spreadsheet/CSV mimes.

## Migrations & upgrades

The genesis migration opens with an adopt-existing guard
(`if (! Schema::hasTable('spreadsheets_records'))`) so first-install is idempotent
and a host that already owns the table (e.g. one that previously ran the
in-monorepo `plugins/spreadsheets`) **adopts** it — data preserved — rather than
dropping and recreating. The fail-closed RLS block re-applies unconditionally on
every substrate.

**Upgrade policy:** never mutate the genesis migration to evolve the schema. Ship
every future schema change as a **new, additive, dated migration**, each
independently idempotent.

## License

AGPLv3 with a plugin-API exception, mirroring the VCTRbase platform license — see
[`LICENSE`](LICENSE). Copyright (C) 2026 VCTRS LLC; author Carmelo Santana.
