// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1/spreadsheets') returns a
// stub whose .get resolves enveloped payloads — no real network, session-authed shape preserved.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

const RECORDS = [
  {
    id: 'r1', name: 'Sales Pipeline', description: 'Q3 pipeline', category: 'Sales', source_type: 'google_sheet', embed_url: 'https://docs.google.com/spreadsheets/d/abc/preview', external_url: 'https://docs.google.com/spreadsheets/d/abc/edit', vault_document_id: null, display_order: 0, updated_at: '2026-07-14T00:00:00Z',
    // A resolvable vault-evidence link + an unresolvable (null-label) inventory link.
    links: [
      { targetType: 'vault.document', targetId: 'doc-9', relation: 'evidence', label: 'Backing Workbook.xlsx' },
      { targetType: 'inventory.vehicle', targetId: 'UNRESOLVED-VIN', relation: 'about', label: null },
    ],
  },
  { id: 'r2', name: 'Inventory Vault', description: null, category: null, source_type: 'vault_excel', embed_url: null, external_url: null, vault_document_id: 'doc-1', display_order: 1, updated_at: '2026-07-13T00:00:00Z', links: [] },
];

// Central route→envelope map so beforeEach can restore a clean implementation and
// individual tests can override a single route (e.g. an empty picker list).
function routeGet(path: string) {
  if (path === '/records') return envelope({ records: RECORDS });
  if (path === '/vault-documents') return envelope({ vaultDocuments: [{ id: 'doc-1', title: 'Numbers.xlsx' }] });
  if (path === '/link-targets/inventory') return envelope({ vehicles: [{ vin: '1HGCIVIC', label: '2021 Honda Civic' }] });
  if (path === '/link-targets/staff') return envelope({ employees: [{ id: 'emp-7', display_name: 'Dana Steward' }] });
  return envelope({});
}

const get = vi.fn(async (path: string) => routeGet(path));
const post = vi.fn(async () => envelope({ linked: true }));
const put = vi.fn(async () => envelope({ id: 'r1' }));
const del = vi.fn(async () => envelope({ unlinked: true }));

vi.mock('axios', () => {
  const client = { get, post, put, delete: del };
  return { default: { create: () => client } };
});

// Import AFTER the mock is registered so the vendored kit picks up the stub.
const plugin = (await import('../entry')).default;

const host = {
  React,
  ReactDOM: ReactDOMClient,
  ui: {
    Card: ({ children }: any) => React.createElement('div', null, children),
    CardHeader: ({ children }: any) => React.createElement('div', null, children),
    CardContent: ({ children }: any) => React.createElement('div', null, children),
    CardTitle: ({ children }: any) => React.createElement('div', null, children),
    Badge: ({ children }: any) => React.createElement('span', null, children),
    // Drop styling-only props (variant/size); forward the rest (onClick, disabled, type,
    // aria-label, data-testid) so tests can locate buttons by their accessibility label.
    Button: ({ children, variant, size, ...rest }: any) => React.createElement('button', rest, children),
  },
};

const flush = () => new Promise((r) => setTimeout(r, 0));

const clickBtn = (b: Element) => b.dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

// React tracks controlled-<select> values; bypass the tracker with the native setter so
// dispatching a change event actually fires the React onChange handler.
function setSelect(node: HTMLSelectElement, value: string) {
  const setter = Object.getOwnPropertyDescriptor(window.HTMLSelectElement.prototype, 'value')!.set!;
  setter.call(node, value);
  node.dispatchEvent(new window.Event('change', { bubbles: true }));
}

async function waitFor<T>(check: () => T | null | undefined, tries = 50): Promise<T> {
  for (let i = 0; i < tries; i++) {
    const v = check();
    if (v) return v;
    await flush();
  }
  throw new Error('waitFor: condition never met');
}

beforeEach(() => {
  get.mockClear();
  get.mockImplementation(async (path: string) => routeGet(path));
  post.mockClear();
  del.mockClear();
});

// Helper: mount → navigate to Manage → open the edit form on the first record.
async function openEditForm(el: HTMLElement) {
  const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });
  const manageBtn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.textContent?.includes('Manage')));
  clickBtn(manageBtn as Element);
  await waitFor(() => el.querySelector('[data-testid="spreadsheets-manage"]'));
  const editBtn = await waitFor(() => Array.from(el.querySelectorAll('button')).find((b) => b.getAttribute('aria-label') === 'Edit'));
  clickBtn(editBtn as Element);
  return cleanup;
}

describe('spreadsheets esm entry', () => {
  it('exports a mount function that renders and returns cleanup', async () => {
    const el = document.createElement('div');
    expect(typeof plugin.mount).toBe('function');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });
    await flush();
    expect(typeof cleanup).toBe('function');
    cleanup?.();
  });

  it('renders the viewer with records from the mocked /records envelope', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });

    await waitFor(() => (el.textContent?.includes('Sales Pipeline') ? true : null));
    expect(el.querySelector('[data-testid="spreadsheets-viewer"]')).not.toBeNull();
    expect(el.textContent).toContain('Spreadsheets');
    // The active (first) record is a google_sheet → an iframe embed renders.
    expect(el.querySelector('iframe')).not.toBeNull();
    cleanup?.();
  });

  it('navigates to Manage and renders the add form', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });

    const manageBtn = await waitFor(() =>
      Array.from(el.querySelectorAll('button')).find((b) => b.textContent?.includes('Manage')),
    );
    (manageBtn as HTMLButtonElement).dispatchEvent(new window.MouseEvent('click', { bubbles: true }));

    await waitFor(() => el.querySelector('[data-testid="spreadsheets-manage"]'));
    // The form's source <select> with the three source types is present.
    await waitFor(() => (el.textContent?.includes('Add spreadsheet') ? true : null));
    expect(el.querySelector('select')).not.toBeNull();
    expect(el.textContent).toContain('Vault File');
    cleanup?.();
  });

  it('(a) renders a badge showing the resolved label of a vault.document link, skipping null-label links', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });

    await waitFor(() => (el.textContent?.includes('Backing Workbook.xlsx') ? true : null));
    expect(el.querySelector('[data-testid="spreadsheets-link-badges"]')).not.toBeNull();
    // The null-label inventory link carries no display info → it is skipped, not shown as a raw id.
    expect(el.textContent).not.toContain('UNRESOLVED-VIN');
    cleanup?.();
  });

  it('(b) links an inventory vehicle via POST /records/{id}/links with the vin as targetId', async () => {
    const el = document.createElement('div');
    const cleanup = await openEditForm(el);

    const sel = (await waitFor(() => el.querySelector('[data-testid="link-select-inventory"]'))) as HTMLSelectElement;
    setSelect(sel, '1HGCIVIC');

    await waitFor(() => (post.mock.calls.length ? true : null));
    expect(post).toHaveBeenCalledWith('/records/r1/links', { targetType: 'inventory.vehicle', targetId: '1HGCIVIC' });
    cleanup?.();
  });

  it('(c) links a staff steward via POST /records/{id}/links with the employee id as targetId', async () => {
    const el = document.createElement('div');
    const cleanup = await openEditForm(el);

    const sel = (await waitFor(() => el.querySelector('[data-testid="link-select-staff"]'))) as HTMLSelectElement;
    setSelect(sel, 'emp-7');

    await waitFor(() => (post.mock.calls.length ? true : null));
    expect(post).toHaveBeenCalledWith('/records/r1/links', { targetType: 'staff.employee', targetId: 'emp-7' });
    cleanup?.();
  });

  it('(d) hides a tag section entirely when its picker endpoint returns an empty list', async () => {
    get.mockImplementation(async (path: string) => {
      if (path === '/link-targets/inventory') return envelope({ vehicles: [] });
      return routeGet(path);
    });
    const el = document.createElement('div');
    const cleanup = await openEditForm(el);

    // Staff picker is non-empty → its section renders; inventory picker is empty → hidden.
    await waitFor(() => el.querySelector('[data-testid="link-select-staff"]'));
    expect(el.querySelector('[data-testid="link-select-inventory"]')).toBeNull();
    cleanup?.();
  });

  it('cleanup unmounts the tree', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });
    await waitFor(() => (el.textContent?.includes('Spreadsheets') ? true : null));
    cleanup?.();
    await flush();
    expect(el.textContent).toBe('');
  });
});
