// ESM single-bundle UI for the extracted vb-spreadsheets plugin.
//
// Runtime model: React / ReactDOM / the host UI kit are injected via `host` at mount —
// this file NEVER `import`s react. The only things bundled into dist/entry.js are this
// code, the vendored @vctrs/plugin-ui client kit, and axios (pulled in by the kit).
// All chrome (DashboardLayout / PageContainer / Head) is dropped; the host provides it.
//
// Data layer: the vendored kit at ./plugin-ui/client.ts. `apiGet` unwraps the canonical
// {traceId,data,status} envelope; mutations use the axios instance directly so axios
// auto-attaches X-XSRF-TOKEN from the session cookie. The download route is a same-origin
// GET that 302s to a signed URL — opened in a new tab so it never unmounts the SPA.
import { apiGet, createApiClient, ApiClientError } from './plugin-ui/client';

type Host = {
  React: typeof import('react');
  ReactDOM: typeof import('react-dom/client');
  ui: Record<string, any>;
};

type PluginModule = {
  mount(el: HTMLElement, host: Host, props: any): (() => void) | void;
};

interface SpreadsheetRecord {
  id: string;
  name: string;
  description: string | null;
  category: string | null;
  source_type: string;
  embed_url: string | null;
  external_url: string | null;
  vault_document_id: string | null;
  display_order: number;
  updated_at: string | null;
}

interface VaultDocument {
  id: string;
  title: string;
}

// Internal navigation state (no URL router — viewer ↔ manage is component state).
type View = { name: 'viewer' } | { name: 'manage' };

// One session-cookie-authed client for the whole plugin surface.
const api = createApiClient('/api/v1/spreadsheets');

const SOURCE_LABELS: Record<string, string> = {
  google_sheet: 'Google Sheets',
  microsoft_embed: 'Microsoft Excel',
  vault_excel: 'Vault File',
};

function sourceLabel(sourceType: string): string {
  return SOURCE_LABELS[sourceType] ?? 'Spreadsheet';
}

function fmtDate(v?: string | null): string {
  if (!v) return '—';
  const d = new Date(v);
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString();
}

const plugin: PluginModule = {
  mount(el, host, _props) {
    const R = host.React;
    const { Card, CardHeader, CardContent, CardTitle, Badge, Button } = host.ui;
    const root = host.ReactDOM.createRoot(el);

    // ── Inline SVG icons (self-bundled; no icon package) ─────────────────────────
    function svg(children: any[], size = 16) {
      return R.createElement(
        'svg',
        { width: size, height: size, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' },
        ...children,
      );
    }
    const IconFileSpreadsheet = ({ size }: { size?: number }) =>
      svg([
        R.createElement('path', { key: 'a', d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z' }),
        R.createElement('path', { key: 'b', d: 'M14 2v6h6' }),
        R.createElement('path', { key: 'c', d: 'M8 13h8M8 17h8M8 9h2' }),
      ], size);
    const IconExternalLink = () =>
      svg([
        R.createElement('path', { key: 'a', d: 'M15 3h6v6M10 14 21 3M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6' }),
      ]);
    const IconDownload = () =>
      svg([
        R.createElement('path', { key: 'a', d: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3' }),
      ]);
    const IconSettings = () =>
      svg([
        R.createElement('circle', { key: 'a', cx: 12, cy: 12, r: 3 }),
        R.createElement('path', { key: 'b', d: 'M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z' }),
      ]);
    const IconArrowLeft = () =>
      svg([R.createElement('path', { key: 'a', d: 'M19 12H5M12 19l-7-7 7-7' })]);
    const IconPlus = () =>
      svg([R.createElement('path', { key: 'a', d: 'M12 5v14M5 12h14' })]);
    const IconPencil = () =>
      svg([R.createElement('path', { key: 'a', d: 'M12 20h9M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z' })]);
    const IconTrash = () =>
      svg([
        R.createElement('path', { key: 'a', d: 'M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m3 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6' }),
      ]);

    // ── Tiny query hook: apiGet over host.React (same shape as vb-hrizn). ─────────
    function useQuery<T>(path: string | null, deps: any[] = []) {
      const [data, setData] = R.useState<T | null>(null);
      const [error, setError] = R.useState<string | null>(null);
      const [loading, setLoading] = R.useState<boolean>(path !== null);

      R.useEffect(() => {
        if (path === null) {
          setLoading(false);
          return;
        }
        let alive = true;
        setLoading(true);
        apiGet<T>(path, api)
          .then((d) => {
            if (alive) {
              setData(d);
              setError(null);
            }
          })
          .catch((e) => alive && setError(e instanceof ApiClientError ? e.message : String(e)))
          .finally(() => alive && setLoading(false));
        return () => {
          alive = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
      }, [path, ...deps]);

      return { data, error, loading };
    }

    // ── Shared presentational bits ───────────────────────────────────────────────
    function PageHeader({ title, description, actions }: { title: string; description?: string; actions?: any }) {
      return R.createElement(
        'div',
        { style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 16, flexWrap: 'wrap' } },
        R.createElement(
          'div',
          null,
          R.createElement(
            'div',
            { style: { display: 'flex', alignItems: 'center', gap: 8 } },
            R.createElement(IconFileSpreadsheet, { size: 22 }),
            R.createElement('h1', { style: { fontSize: 24, fontWeight: 600, letterSpacing: '-0.01em' } }, title),
          ),
          description && R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginTop: 4 } }, description),
        ),
        actions && R.createElement('div', { style: { display: 'flex', gap: 8, flexWrap: 'wrap' } }, actions),
      );
    }

    function ErrorBanner({ error }: { error: string | null }) {
      if (!error) return null;
      return R.createElement('div', { 'data-testid': 'spreadsheets-error', style: { color: 'crimson', fontSize: 14, padding: '8px 0' } }, error);
    }

    function Loading() {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, 'Loading…');
    }

    function Empty({ text }: { text: string }) {
      return R.createElement('div', { style: { padding: 32, textAlign: 'center', fontSize: 14, opacity: 0.7 } }, text);
    }

    const inputStyle = { padding: '8px 10px', border: '1px solid rgba(128,128,128,0.4)', borderRadius: 6, fontSize: 14, width: '100%', boxSizing: 'border-box' as const };
    const labelStyle = { fontSize: 13, fontWeight: 500, display: 'block', marginBottom: 4 };

    function SourceBadge({ sourceType }: { sourceType: string }) {
      return R.createElement(Badge, { variant: 'outline' }, sourceLabel(sourceType));
    }

    // ── Viewer (was Spreadsheets/Index) ──────────────────────────────────────────
    function Viewer({ records, nav }: { records: SpreadsheetRecord[]; nav: (v: View) => void }) {
      const [activeId, setActiveId] = R.useState<string>('');
      const effectiveId = activeId || records[0]?.id || '';
      const active = records.find((r) => r.id === effectiveId) ?? null;

      if (records.length === 0) {
        return R.createElement(
          'div',
          { 'data-testid': 'spreadsheets-empty', style: { display: 'grid', gap: 16 } },
          R.createElement(PageHeader, {
            title: 'Spreadsheets',
            description: 'Connected spreadsheets for this rooftop.',
            actions: [R.createElement(Button, { key: 'manage', size: 'sm', onClick: () => nav({ name: 'manage' }) }, 'Add Spreadsheet')],
          }),
          R.createElement(
            Card,
            null,
            R.createElement(
              CardContent,
              null,
              R.createElement(
                'div',
                { style: { display: 'flex', flexDirection: 'column', alignItems: 'center', gap: 12, padding: 32, textAlign: 'center' } },
                R.createElement(IconFileSpreadsheet, { size: 40 }),
                R.createElement('p', { style: { fontSize: 16, fontWeight: 500 } }, 'No spreadsheets yet'),
                R.createElement('p', { style: { fontSize: 14, opacity: 0.7 } }, 'Add Google Sheets, Microsoft-hosted workbooks, or Vault-backed spreadsheet files.'),
              ),
            ),
          ),
        );
      }

      return R.createElement(
        'div',
        { 'data-testid': 'spreadsheets-viewer', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Spreadsheets',
          description: 'Connected spreadsheets for this rooftop.',
          actions: [
            active?.external_url &&
              R.createElement(
                Button,
                { key: 'ext', variant: 'ghost', size: 'sm', onClick: () => window.open(active.external_url as string, '_blank', 'noopener') },
                R.createElement('span', { style: { display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconExternalLink, null), 'Open Externally'),
              ),
            R.createElement(
              Button,
              { key: 'manage', variant: 'outline', size: 'sm', onClick: () => nav({ name: 'manage' }) },
              R.createElement('span', { style: { display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconSettings, null), 'Manage'),
            ),
          ],
        }),
        // Tabs (plain buttons — host exposes no Tabs component).
        R.createElement(
          'div',
          { style: { display: 'flex', gap: 4, overflowX: 'auto', borderBottom: '1px solid rgba(128,128,128,0.2)' } },
          records.map((r) =>
            R.createElement(
              'button',
              {
                key: r.id,
                'data-testid': 'spreadsheets-tab',
                onClick: () => setActiveId(r.id),
                style: {
                  padding: '8px 16px',
                  fontSize: 14,
                  background: 'transparent',
                  border: 'none',
                  borderBottom: r.id === effectiveId ? '2px solid currentColor' : '2px solid transparent',
                  cursor: 'pointer',
                  fontWeight: r.id === effectiveId ? 600 : 400,
                  whiteSpace: 'nowrap',
                },
              },
              r.name,
            ),
          ),
        ),
        // Active record view.
        active &&
          R.createElement(
            'div',
            { key: active.id, 'data-testid': 'spreadsheets-active' },
            active.description && R.createElement('p', { style: { fontSize: 14, opacity: 0.7, marginBottom: 8 } }, active.description),
            active.embed_url
              ? R.createElement('iframe', {
                  src: active.embed_url,
                  title: active.name,
                  sandbox: 'allow-scripts allow-popups allow-popups-to-escape-sandbox allow-forms',
                  referrerPolicy: 'no-referrer',
                  style: { width: '100%', height: '60vh', border: '1px solid rgba(128,128,128,0.3)', borderRadius: 8 },
                })
              : active.source_type === 'vault_excel'
                ? R.createElement(
                    'div',
                    { style: { display: 'flex', flexDirection: 'column', alignItems: 'center', gap: 12, height: 160, justifyContent: 'center', border: '1px solid rgba(128,128,128,0.3)', borderRadius: 8, textAlign: 'center' } },
                    R.createElement(IconFileSpreadsheet, { size: 32 }),
                    R.createElement('p', { style: { fontSize: 14, opacity: 0.7 } }, 'This spreadsheet is stored in Vault.'),
                    R.createElement(
                      Button,
                      { size: 'sm', onClick: () => window.open('/api/v1/spreadsheets/records/' + active.id + '/download', '_blank', 'noopener') },
                      R.createElement('span', { style: { display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconDownload, null), 'Download file'),
                    ),
                  )
                : R.createElement(
                    'div',
                    { style: { display: 'flex', alignItems: 'center', justifyContent: 'center', height: 160, border: '1px solid rgba(128,128,128,0.3)', borderRadius: 8, fontSize: 14, opacity: 0.7 } },
                    'No embeddable view for this spreadsheet.',
                  ),
          ),
        // Connected table.
        R.createElement(
          Card,
          null,
          R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 15, fontWeight: 600 } }, 'Connected spreadsheets')),
          R.createElement(
            CardContent,
            { style: { padding: 0 } },
            R.createElement(
              'table',
              { style: { width: '100%', borderCollapse: 'collapse', fontSize: 14 } },
              R.createElement(
                'thead',
                null,
                R.createElement(
                  'tr',
                  { style: { textAlign: 'left', opacity: 0.7 } },
                  ['Name', 'Source', 'Category', 'Updated'].map((h) => R.createElement('th', { key: h, style: { padding: 12, fontWeight: 500 } }, h)),
                ),
              ),
              R.createElement(
                'tbody',
                null,
                records.map((r) =>
                  R.createElement(
                    'tr',
                    { key: r.id, 'data-testid': 'spreadsheets-row', style: { borderTop: '1px solid rgba(128,128,128,0.2)' } },
                    R.createElement('td', { style: { padding: 12, fontWeight: 500 } }, r.name),
                    R.createElement('td', { style: { padding: 12 } }, R.createElement(SourceBadge, { sourceType: r.source_type })),
                    R.createElement('td', { style: { padding: 12, opacity: 0.7 } }, r.category ?? '—'),
                    R.createElement('td', { style: { padding: 12, opacity: 0.7, whiteSpace: 'nowrap' } }, fmtDate(r.updated_at)),
                  ),
                ),
              ),
            ),
          ),
        ),
      );
    }

    // ── Record form (add / edit) ─────────────────────────────────────────────────
    function RecordForm({
      initial,
      vaultDocuments,
      onSaved,
      onCancel,
    }: {
      initial?: SpreadsheetRecord;
      vaultDocuments: VaultDocument[];
      onSaved: () => void;
      onCancel?: () => void;
    }) {
      const [name, setName] = R.useState(initial?.name ?? '');
      const [sourceType, setSourceType] = R.useState(initial?.source_type ?? 'google_sheet');
      const [url, setUrl] = R.useState(initial?.external_url ?? initial?.embed_url ?? '');
      const [vaultDocumentId, setVaultDocumentId] = R.useState(initial?.vault_document_id ?? '');
      const [category, setCategory] = R.useState(initial?.category ?? '');
      const [displayOrder, setDisplayOrder] = R.useState<number>(initial?.display_order ?? 0);
      const [description, setDescription] = R.useState(initial?.description ?? '');

      const [busy, setBusy] = R.useState(false);
      const [fieldErrors, setFieldErrors] = R.useState<Record<string, string[]>>({});
      const [formError, setFormError] = R.useState<string | null>(null);

      const isVault = sourceType === 'vault_excel';
      const isEdit = !!initial;

      function submit(e: any) {
        e.preventDefault();
        if (busy) return;
        setBusy(true);
        setFieldErrors({});
        setFormError(null);

        const payload: Record<string, unknown> = {
          name,
          sourceType,
          url: isVault ? null : url,
          vaultDocumentId: isVault ? vaultDocumentId : null,
          description,
          category,
          displayOrder,
        };

        const req = isEdit ? api.put('/records/' + initial!.id, payload) : api.post('/records', payload);
        req
          .then(() => onSaved())
          .catch((err: any) => {
            const resp = err?.response;
            if (resp?.status === 422 && resp.data?.errors) {
              setFieldErrors(resp.data.errors);
            } else {
              setFormError(resp?.data?.error ?? String(err));
            }
          })
          .finally(() => setBusy(false));
      }

      function fieldError(key: string) {
        const e = fieldErrors[key];
        return e && e.length ? R.createElement('p', { style: { fontSize: 12, color: 'crimson', marginTop: 4 } }, e[0]) : null;
      }

      return R.createElement(
        'form',
        { onSubmit: submit, style: { display: 'grid', gap: 12 } },
        R.createElement(
          'div',
          null,
          R.createElement('label', { style: labelStyle }, 'Name *'),
          R.createElement('input', { value: name, onChange: (e: any) => setName(e.target.value), placeholder: 'e.g. Sales Pipeline', required: true, style: inputStyle }),
          fieldError('name'),
        ),
        R.createElement(
          'div',
          null,
          R.createElement('label', { style: labelStyle }, 'Source *'),
          R.createElement(
            'select',
            { value: sourceType, onChange: (e: any) => setSourceType(e.target.value), style: inputStyle },
            R.createElement('option', { value: 'google_sheet' }, 'Google Sheets'),
            R.createElement('option', { value: 'microsoft_embed' }, 'Microsoft Excel'),
            R.createElement('option', { value: 'vault_excel' }, 'Vault File'),
          ),
          fieldError('sourceType'),
        ),
        isVault
          ? R.createElement(
              'div',
              null,
              R.createElement('label', { style: labelStyle }, 'Vault document *'),
              vaultDocuments.length === 0
                ? R.createElement('p', { style: { fontSize: 12, opacity: 0.7, border: '1px solid rgba(128,128,128,0.3)', borderRadius: 6, padding: 8 } }, 'No Vault spreadsheets available. Upload an Excel or CSV file to Vault first.')
                : R.createElement(
                    'select',
                    { value: vaultDocumentId, onChange: (e: any) => setVaultDocumentId(e.target.value), style: inputStyle },
                    R.createElement('option', { value: '' }, 'Select a Vault spreadsheet'),
                    vaultDocuments.map((d) => R.createElement('option', { key: d.id, value: d.id }, d.title)),
                  ),
              fieldError('vaultDocumentId'),
            )
          : R.createElement(
              'div',
              null,
              R.createElement('label', { style: labelStyle }, 'Sheet URL *'),
              R.createElement('input', { value: url, onChange: (e: any) => setUrl(e.target.value), placeholder: 'https://docs.google.com/spreadsheets/d/…', style: inputStyle }),
              fieldError('url') ?? R.createElement('p', { style: { fontSize: 12, opacity: 0.7, marginTop: 4 } }, 'Paste the share or publish-to-web URL of the spreadsheet.'),
            ),
        R.createElement(
          'div',
          { style: { display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 12 } },
          R.createElement(
            'div',
            null,
            R.createElement('label', { style: labelStyle }, 'Category'),
            R.createElement('input', { value: category, onChange: (e: any) => setCategory(e.target.value), placeholder: 'e.g. Sales, Fixed Ops', style: inputStyle }),
          ),
          R.createElement(
            'div',
            null,
            R.createElement('label', { style: labelStyle }, 'Display Order'),
            R.createElement('input', { type: 'number', min: 0, value: displayOrder, onChange: (e: any) => setDisplayOrder(Number(e.target.value)), style: inputStyle }),
          ),
        ),
        R.createElement(
          'div',
          null,
          R.createElement('label', { style: labelStyle }, 'Description'),
          R.createElement('textarea', { rows: 3, value: description, onChange: (e: any) => setDescription(e.target.value), style: { ...inputStyle, resize: 'vertical' } }),
        ),
        formError && R.createElement('p', { style: { fontSize: 13, color: 'crimson' } }, formError),
        R.createElement(
          'div',
          { style: { display: 'flex', gap: 8 } },
          R.createElement(Button, { type: 'submit', size: 'sm', disabled: busy }, busy ? 'Saving…' : isEdit ? 'Save changes' : 'Add spreadsheet'),
          onCancel && R.createElement(Button, { type: 'button', variant: 'ghost', size: 'sm', onClick: onCancel }, 'Cancel'),
        ),
      );
    }

    // ── Manage (was Spreadsheets/Manage) ─────────────────────────────────────────
    function Manage({ nav }: { nav: (v: View) => void }) {
      const [reload, setReload] = R.useState(0);
      const { data: recData, error: recError, loading } = useQuery<{ records: SpreadsheetRecord[] }>('/records', [reload]);
      const { data: vaultData } = useQuery<{ vaultDocuments: VaultDocument[] }>('/vault-documents', [reload]);
      const records = recData?.records ?? [];
      const vaultDocuments = vaultData?.vaultDocuments ?? [];

      const [editing, setEditing] = R.useState<SpreadsheetRecord | null>(null);
      const [actionError, setActionError] = R.useState<string | null>(null);

      function afterSave() {
        setEditing(null);
        setReload((n) => n + 1);
      }

      function destroy(record: SpreadsheetRecord) {
        if (!window.confirm('Remove "' + record.name + '"?')) return;
        setActionError(null);
        api
          .delete('/records/' + record.id)
          .then(() => setReload((n) => n + 1))
          .catch((e: any) => setActionError(e?.response?.data?.error ?? String(e)));
      }

      return R.createElement(
        'div',
        { 'data-testid': 'spreadsheets-manage', style: { display: 'grid', gap: 16 } },
        R.createElement(PageHeader, {
          title: 'Manage spreadsheets',
          description: 'Connect, edit, and remove spreadsheets for this rooftop.',
          actions: [
            R.createElement(
              Button,
              { key: 'back', variant: 'outline', size: 'sm', onClick: () => nav({ name: 'viewer' }) },
              R.createElement('span', { style: { display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconArrowLeft, null), 'Back to spreadsheets'),
            ),
          ],
        }),
        R.createElement(ErrorBanner, { error: recError ?? actionError }),
        R.createElement(
          'div',
          { style: { display: 'grid', gap: 16, gridTemplateColumns: 'repeat(auto-fit,minmax(320px,1fr))' } },
          // Connected list.
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 15, fontWeight: 600, display: 'inline-flex', alignItems: 'center', gap: 6 } }, R.createElement(IconFileSpreadsheet, { size: 16 }), 'Connected (' + records.length + ')')),
            R.createElement(
              CardContent,
              { style: { display: 'grid', gap: 8 } },
              loading
                ? R.createElement(Loading, null)
                : records.length === 0
                  ? R.createElement(Empty, { text: 'No spreadsheets connected yet. Add one with the form.' })
                  : records.map((r) =>
                      R.createElement(
                        'div',
                        { key: r.id, 'data-testid': 'spreadsheets-manage-row', style: { display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 8, border: '1px solid rgba(128,128,128,0.3)', borderRadius: 8, padding: 12 } },
                        R.createElement(
                          'div',
                          { style: { minWidth: 0, flex: 1 } },
                          R.createElement(
                            'div',
                            { style: { display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' } },
                            R.createElement('span', { style: { fontSize: 14, fontWeight: 600 } }, r.name),
                            R.createElement(SourceBadge, { sourceType: r.source_type }),
                            r.category && R.createElement(Badge, { variant: 'secondary' }, r.category),
                          ),
                          r.description && R.createElement('p', { style: { fontSize: 12, opacity: 0.7, marginTop: 4 } }, r.description),
                          R.createElement('p', { style: { fontSize: 12, opacity: 0.6, marginTop: 4, fontFamily: 'monospace', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }, r.external_url ?? r.embed_url ?? '—'),
                        ),
                        R.createElement(
                          'div',
                          { style: { display: 'flex', gap: 4, flexShrink: 0 } },
                          R.createElement(Button, { variant: 'ghost', size: 'sm', 'aria-label': 'Edit', onClick: () => setEditing(r) }, R.createElement(IconPencil, null)),
                          R.createElement(Button, { variant: 'ghost', size: 'sm', 'aria-label': 'Remove', onClick: () => destroy(r) }, R.createElement(IconTrash, null)),
                        ),
                      ),
                    ),
            ),
          ),
          // Add / edit form.
          R.createElement(
            Card,
            null,
            R.createElement(CardHeader, null, R.createElement(CardTitle, { style: { fontSize: 15, fontWeight: 600, display: 'inline-flex', alignItems: 'center', gap: 6 } }, editing ? R.createElement(IconPencil, null) : R.createElement(IconPlus, null), editing ? 'Edit spreadsheet' : 'Add spreadsheet')),
            R.createElement(
              CardContent,
              null,
              R.createElement(RecordForm, {
                key: editing?.id ?? 'new',
                initial: editing ?? undefined,
                vaultDocuments,
                onSaved: afterSave,
                onCancel: editing ? () => setEditing(null) : undefined,
              }),
            ),
          ),
        ),
      );
    }

    // ── Root: fetch records once for the viewer; manage refetches its own. ────────
    function App() {
      const [view, setView] = R.useState<View>({ name: 'viewer' });
      const nav = (v: View) => setView(v);

      const { data, error, loading } = useQuery<{ records: SpreadsheetRecord[] }>(view.name === 'viewer' ? '/records' : null, [view.name]);

      if (view.name === 'manage') {
        return R.createElement(Manage, { nav });
      }

      if (loading) return R.createElement(Loading, null);
      return R.createElement(
        R.Fragment,
        null,
        R.createElement(ErrorBanner, { error }),
        R.createElement(Viewer, { records: data?.records ?? [], nav }),
      );
    }

    root.render(R.createElement(App));
    return () => root.unmount();
  },
};

export default plugin;
