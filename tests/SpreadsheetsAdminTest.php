<?php

use App\Models\AuditEvent;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

require_once __DIR__.'/sh_bootstrap.php';

// Install + boot so the admin routes are live and the model is registered for
// auditing. The admin routes moved from /dashboard/spreadsheets/.../admin to the
// session-authed /api/v1/spreadsheets/.../admin and now return the ApiResponse
// envelope (assertOk) instead of a back() redirect (Gotcha #17). DB-state
// assertions are unchanged — the AdminManageable trait behaviour is identical.
beforeEach(function () {
    shInstallSignedAndBoot(shBindTenant(pluginTestUser('rooftop_owner')->id));
});

function shSheetRecord(string $tenantId = PLUGIN_TEST_TENANT): SpreadsheetRecord
{
    return SpreadsheetRecord::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => $tenantId,
        'name' => 'Pipeline', 'source_type' => 'google_sheet',
        'embed_url' => 'https://docs.google.com/spreadsheets/d/abc/preview',
        'external_url' => 'https://docs.google.com/spreadsheets/d/abc/edit',
        'display_order' => 0, 'edit_count' => 0,
        'created_by' => '00000000-0000-0000-0000-000000000001',
    ]);
}

it('admin-updates a record: bumps edit_count and audits', function () {
    $u = pluginTestUser();
    $r = shSheetRecord();

    $this->actingAs($u)->putJson("/api/v1/spreadsheets/records/{$r->id}/admin", ['name' => 'Renamed'])
        ->assertOk()->assertJsonPath('status', 'success');

    expect($r->refresh()->name)->toBe('Renamed')->and($r->edit_count)->toBe(1);
    expect(AuditEvent::withoutGlobalScopes()->where('resource_type', 'spreadsheets_records')
        ->where('procedure', 'spreadsheets.admin.update')->exists())->toBeTrue();
});

it('admin-softDeletes then restores a record', function () {
    $u = pluginTestUser();
    $r = shSheetRecord();

    $this->actingAs($u)->deleteJson("/api/v1/spreadsheets/records/{$r->id}/admin", ['reason' => 'stale'])
        ->assertOk();
    expect($r->refresh()->deleted_at)->not->toBeNull()->and($r->delete_reason)->toBe('stale');

    $this->actingAs($u)->postJson("/api/v1/spreadsheets/records/{$r->id}/admin/restore")->assertOk();
    expect($r->refresh()->deleted_at)->toBeNull()->and($r->delete_reason)->toBeNull();
});

it('denies the admin surface without the admin permission', function () {
    $r = shSheetRecord();
    $this->actingAs(pluginTestUser('vendor'))
        ->putJson("/api/v1/spreadsheets/records/{$r->id}/admin", ['name' => 'x'])
        ->assertForbidden();
});

it('cannot admin another tenant\'s record', function () {
    $u = pluginTestUser();
    $other = shSheetRecord('22222222-2222-2222-2222-222222222222');
    $this->actingAs($u)->putJson("/api/v1/spreadsheets/records/{$other->id}/admin", ['name' => 'x'])
        ->assertNotFound();
});
