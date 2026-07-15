<?php

use App\Plugins\PluginManager;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

require_once __DIR__.'/sh_bootstrap.php';

// Install + boot the signed plugin so the /api/v1/spreadsheets/* routes are live and
// SpreadsheetRecord is registered for auditing. The former Inertia GET / + GET /manage
// pages are gone; the ESM UI reads via GET /records (+ /vault-documents) and mutates via
// the enveloped POST/PUT/DELETE surface (assertOk instead of assertRedirect).
beforeEach(function () {
    shInstallSignedAndBoot(shBindTenant(pluginTestUser('rooftop_owner')->id));
});

it('lists active records via the enveloped read route', function () {
    $u = pluginTestUser();
    SpreadsheetRecord::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'Pipeline', 'source_type' => 'google_sheet',
        'embed_url' => 'https://docs.google.com/spreadsheets/d/abc/preview',
        'external_url' => 'https://docs.google.com/spreadsheets/d/abc/edit',
        'display_order' => 0, 'created_by' => $u->id,
    ]);

    $this->actingAs($u)->getJson('/api/v1/spreadsheets/records')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.records.0.name', 'Pipeline');
});

it('denies the records read without the view permission', function () {
    $this->actingAs(pluginTestUser('vendor'))
        ->getJson('/api/v1/spreadsheets/records')
        ->assertForbidden();
});

it('creates, updates and soft-deletes a spreadsheet record', function () {
    $u = pluginTestUser();

    $this->actingAs($u)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Test Pipeline Sheet',
        'sourceType' => 'google_sheet',
        'url' => 'https://docs.google.com/spreadsheets/d/test-pipeline/edit',
        'category' => 'Sales',
        'displayOrder' => 0,
    ])->assertOk()->assertJsonPath('status', 'success');

    $record = SpreadsheetRecord::withoutTenantScope()
        ->where('tenant_id', PLUGIN_TEST_TENANT)
        ->where('name', 'Test Pipeline Sheet')
        ->firstOrFail();

    expect($record->source_type)->toBe('google_sheet')
        ->and($record->embed_url)->toBe('https://docs.google.com/spreadsheets/d/test-pipeline/preview')
        ->and($record->external_url)->toBe('https://docs.google.com/spreadsheets/d/test-pipeline/edit');

    $this->actingAs($u)->putJson("/api/v1/spreadsheets/records/{$record->id}", [
        'name' => 'Renamed Pipeline Sheet',
        'sourceType' => 'google_sheet',
        'url' => $record->external_url,
    ])->assertOk();

    $record->refresh();
    expect($record->name)->toBe('Renamed Pipeline Sheet')
        ->and($record->edit_count)->toBe(1);

    $this->actingAs($u)->deleteJson("/api/v1/spreadsheets/records/{$record->id}")
        ->assertOk();

    $record->refresh();
    expect($record->deleted_at)->not->toBeNull();
});

it('reorders records by setting display_order per id', function () {
    $u = pluginTestUser();

    foreach (['Alpha', 'Bravo'] as $i => $name) {
        $this->actingAs($u)->postJson('/api/v1/spreadsheets/records', [
            'name' => $name,
            'sourceType' => 'google_sheet',
            'url' => "https://docs.google.com/spreadsheets/d/{$name}/edit",
            'displayOrder' => $i,
        ])->assertOk();
    }

    $records = SpreadsheetRecord::withoutTenantScope()
        ->where('tenant_id', PLUGIN_TEST_TENANT)->orderBy('name')->get();
    $alpha = $records->firstWhere('name', 'Alpha');
    $bravo = $records->firstWhere('name', 'Bravo');

    // Swap their order: Bravo first (0), Alpha second (1).
    $this->actingAs($u)->postJson('/api/v1/spreadsheets/reorder', [
        'order' => [
            ['recordId' => $bravo->id, 'displayOrder' => 0],
            ['recordId' => $alpha->id, 'displayOrder' => 1],
        ],
    ])->assertOk();

    expect($bravo->fresh()->display_order)->toBe(0)
        ->and($alpha->fresh()->display_order)->toBe(1);
});

it('does not reorder records belonging to another tenant', function () {
    $u = pluginTestUser();

    $foreign = SpreadsheetRecord::withoutTenantScope()->create([
        'tenant_type' => 'rooftop',
        'tenant_id' => '22222222-2222-2222-2222-222222222222',
        'name' => 'Foreign Sheet',
        'source_type' => 'google_sheet',
        'embed_url' => 'https://docs.google.com/spreadsheets/d/foreign/edit',
        'external_url' => 'https://docs.google.com/spreadsheets/d/foreign/edit',
        'display_order' => 5,
        'created_by' => $u->id,
    ]);

    $this->actingAs($u)->postJson('/api/v1/spreadsheets/reorder', [
        'order' => [['recordId' => $foreign->id, 'displayOrder' => 0]],
    ])->assertOk();

    expect($foreign->fresh()->display_order)->toBe(5);
});

it('denies reorder without the manage permission', function () {
    $this->actingAs(pluginTestUser('vendor'))
        ->postJson('/api/v1/spreadsheets/reorder', ['order' => []])
        ->assertForbidden();
});

it('rejects invalid source types with a 422', function () {
    $this->actingAs(pluginTestUser())->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Bad Sheet',
        'sourceType' => 'ftp_dump',
        'url' => 'https://example.com/sheet',
    ])->assertStatus(422);
});

it('rejects a google_sheet url that is not a docs.google.com spreadsheet link', function () {
    $this->actingAs(pluginTestUser())->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Bad', 'sourceType' => 'google_sheet',
        'url' => 'https://evil.example.com/spreadsheets/d/x',
    ])->assertStatus(422);
});

it('accepts an allowlisted microsoft workbook host', function () {
    $u = pluginTestUser();
    $url = 'https://vctrs.sharepoint.com/:x:/r/sites/x/Book.xlsx?web=1';
    $this->actingAs($u)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'MS', 'sourceType' => 'microsoft_embed', 'url' => $url,
    ])->assertOk();

    $rec = SpreadsheetRecord::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)
        ->where('name', 'MS')->firstOrFail();
    expect($rec->embed_url)->toBe($url)->and($rec->external_url)->toBe($url);
});

it('rejects a non-allowlisted microsoft host', function () {
    $this->actingAs(pluginTestUser())->postJson('/api/v1/spreadsheets/records', [
        'name' => 'BadMS', 'sourceType' => 'microsoft_embed',
        'url' => 'https://not-microsoft.example.com/Book.xlsx',
    ])->assertStatus(422);
});

it('exposes the spreadsheets nav item + connectedCount widget after boot', function () {
    $mgr = app(PluginManager::class);

    expect(array_column($mgr->navItems(), 'key'))->toContain('spreadsheets')
        ->and($mgr->widgets())->toHaveKey('spreadsheets.connectedCount');
});

// ── vault_excel record creation requires the sibling vault plugin (Gotcha #10) ───

it('creates a vault_excel record from a tenant-scoped document', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $doc = \Vctrs\Plugins\Vault\Models\Document::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'title' => 'Sales.xlsx', 'document_class' => 'sop', 'current_state' => 'draft',
        'current_version' => 1, 'created_by' => $u->id,
    ]);
    \Vctrs\Plugins\Vault\Models\DocumentVersion::create([
        'document_id' => $doc->id, 'version' => 1,
        'storage_key' => "vault/{$doc->id}/1/f.xlsx", 'mime_type' => $mime,
        'uploaded_by' => $u->id, 'extraction_status' => 'pending',
    ]);

    $this->actingAs($u)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Vault Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $doc->id,
    ])->assertOk();

    $rec = SpreadsheetRecord::withoutTenantScope()->where('tenant_id', PLUGIN_TEST_TENANT)
        ->where('name', 'Vault Sheet')->firstOrFail();
    expect($rec->vault_document_id)->toBe($doc->id)->and($rec->mime_type)->toBe($mime)
        ->and($rec->embed_url)->toBeNull()->and($rec->external_url)->toBeNull();
});
