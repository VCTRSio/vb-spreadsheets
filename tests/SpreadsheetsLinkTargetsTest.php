<?php

declare(strict_types=1);

use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

require_once __DIR__.'/sh_bootstrap.php';

function shFakeInventory(): void
{
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $tenantType, string $tenantId, ?string $query = null, ?string $status = 'active', int $limit = 20): array
        {
            return [['vin' => '1HGCM82633A004352', 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']];
        }

        public function lookupByVin(string $tenantType, string $tenantId, string $vin): ?array
        {
            return ['vin' => strtoupper($vin), 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX'];
        }
    });
}

function shFakeStaff(): void
{
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $tenantType, string $tenantId, ?string $departmentId = null, ?string $search = null, int $limit = 100): array
        {
            return [['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'display_name' => 'Sam Steward', 'department_name' => 'Ops']];
        }

        public function lookup(string $tenantType, string $tenantId, string $id): ?array
        {
            return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops'];
        }
    });
}

function shMakeRecord($user): string
{
    // `test()` is Pest's accessor for the current TestCase — a free function has no
    // bound $this, so actingAs() must go through it.
    return (string) test()->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'google_sheet', 'url' => 'https://docs.google.com/spreadsheets/d/ABC123/edit',
    ])->json('data.id');
}

it('lists inventory + staff link targets (empty when the seam is unavailable)', function () {
    $user = shFeatureUser();

    // no fakes bound → seams unavailable → empty
    $this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/inventory')->assertOk()->assertJsonPath('data.vehicles', []);
    $this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/staff')->assertOk()->assertJsonPath('data.employees', []);

    shFakeInventory();
    shFakeStaff();
    expect($this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/inventory')->json('data.vehicles.0.vin'))->toBe('1HGCM82633A004352');
    expect($this->actingAs($user)->getJson('/api/v1/spreadsheets/link-targets/staff')->json('data.employees.0.display_name'))->toBe('Sam Steward');
});

it('assigns + removes an inventory (VIN) tag as an about edge', function () {
    $user = shFeatureUser();
    shFakeInventory();
    $recordId = shMakeRecord($user);

    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1hgcm82633a004352',
    ])->assertOk();

    $ctx = app(TenantContext::class);
    $edges = app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('inventory.vehicle')
        ->and($edges[0]['target_id'])->toBe('1HGCM82633A004352') // uppercased
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::ABOUT);

    $this->actingAs($user)->deleteJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352',
    ])->assertOk();
    expect(app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId))->toBe([]);
});

it('assigns a staff steward as a stewarded_by edge', function () {
    $user = shFeatureUser();
    shFakeStaff();
    $recordId = shMakeRecord($user);
    $empId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'staff.employee', 'targetId' => $empId,
    ])->assertOk();

    $ctx = app(TenantContext::class);
    $edges = app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('staff.employee')
        ->and($edges[0]['target_id'])->toBe($empId)
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::STEWARDED_BY);
});

it('rejects an unknown targetType', function () {
    $user = shFeatureUser();
    $recordId = shMakeRecord($user);

    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", [
        'targetType' => 'customer.person', 'targetId' => 'x',
    ])->assertStatus(422);
});
