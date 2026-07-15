// @vitest-environment jsdom
import { describe, it, expect, vi, beforeEach } from 'vitest';
import * as React from 'react';
import * as ReactDOMClient from 'react-dom/client';

// The vendored kit builds its client with axios.create() and reads the {traceId,data,status}
// envelope off response.data. Mock axios so createApiClient('/api/v1/spreadsheets') returns a
// stub whose .get resolves enveloped payloads — no real network, session-authed shape preserved.
const envelope = (data: unknown) => ({ data: { traceId: 't-1', status: 'success', data } });

const RECORDS = [
  { id: 'r1', name: 'Sales Pipeline', description: 'Q3 pipeline', category: 'Sales', source_type: 'google_sheet', embed_url: 'https://docs.google.com/spreadsheets/d/abc/preview', external_url: 'https://docs.google.com/spreadsheets/d/abc/edit', vault_document_id: null, display_order: 0, updated_at: '2026-07-14T00:00:00Z' },
  { id: 'r2', name: 'Inventory Vault', description: null, category: null, source_type: 'vault_excel', embed_url: null, external_url: null, vault_document_id: 'doc-1', display_order: 1, updated_at: '2026-07-13T00:00:00Z' },
];

const get = vi.fn(async (path: string) => {
  if (path === '/records') return envelope({ records: RECORDS });
  if (path === '/vault-documents') return envelope({ vaultDocuments: [{ id: 'doc-1', title: 'Numbers.xlsx' }] });
  return envelope({});
});
const post = vi.fn(async () => envelope({ id: 'new' }));
const put = vi.fn(async () => envelope({ id: 'r1' }));
const del = vi.fn(async () => envelope({ id: 'r1' }));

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
    Button: ({ children, onClick, disabled, type }: any) => React.createElement('button', { onClick, disabled, type }, children),
  },
};

const flush = () => new Promise((r) => setTimeout(r, 0));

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
  post.mockClear();
});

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

  it('cleanup unmounts the tree', async () => {
    const el = document.createElement('div');
    const cleanup = plugin.mount(el, host as any, { slug: 'vb-spreadsheets', route: '' });
    await waitFor(() => (el.textContent?.includes('Spreadsheets') ? true : null));
    cleanup?.();
    await flush();
    expect(el.textContent).toBe('');
  });
});
