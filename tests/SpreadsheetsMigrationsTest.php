<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/sh_bootstrap.php';

it('creates the spreadsheets_records table with the expected columns', function () {
    shRunMigrations();
    expect(Schema::hasTable('spreadsheets_records'))->toBeTrue();
    expect(Schema::hasColumns('spreadsheets_records', [
        'id', 'tenant_type', 'tenant_id', 'name', 'description', 'category', 'source_type',
        'embed_url', 'external_url', 'vault_document_id', 'mime_type', 'display_order',
        'created_by', 'created_at', 'updated_at', 'deleted_at', 'deleted_by_id',
        'delete_reason', 'edited_at', 'edited_by_id', 'edit_count',
    ]))->toBeTrue();
});

it('applies the fail-closed tenant_isolation policy + FORCE on spreadsheets_records', function () {
    shRunMigrations();

    $pol = DB::selectOne('SELECT polname FROM pg_policy WHERE polrelid = ?::regclass', ['public.spreadsheets_records']);
    expect($pol?->polname)->toBe('spreadsheets_records_tenant_isolation');

    $forced = DB::selectOne('SELECT relforcerowsecurity FROM pg_class WHERE oid = ?::regclass', ['public.spreadsheets_records']);
    expect($forced?->relforcerowsecurity)->toBeTrue();

    // The policy predicate must be the fail-CLOSED shape (bypass GUC branch), not
    // the baseline fail-open (`app.tenant_type = ''`) predicate.
    $expr = DB::selectOne(
        'SELECT pg_get_expr(polqual, polrelid) AS q FROM pg_policy WHERE polrelid = ?::regclass',
        ['public.spreadsheets_records']
    );
    expect($expr?->q)->toContain('app.bypass_rls');
});
