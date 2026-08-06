<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Vctrs\Plugins\InventoryHub\InventoryDirectory;
use Vctrs\Plugins\StaffHub\StaffDirectory;
use Vctrs\Plugins\Vault\VaultDirectory;
use Vctrs\Plugins\VbSpreadsheets\Services\VaultDocumentResolver;

require_once __DIR__.'/sh_bootstrap.php';

function shFakeVault(string $title = 'Q3 COI'): void
{
    app()->instance(VaultDirectory::class, new class($title) extends VaultDirectory {
        public function __construct(public string $t) {}

        public function lookup(string $tenantType, string $tenantId, string $id): ?array
        {
            return ['id' => $id, 'title' => $this->t, 'document_class' => 'spreadsheet', 'current_version' => 2];
        }
    });
}

/**
 * Bind a fake VaultDocumentResolver so vault_excel store() succeeds standalone (the
 * sibling vault plugin is NOT enabled here, so the real resolver's available() is
 * false and SpreadsheetSourceBuilder would 422 before any record/edge is created).
 * Uniquely named to avoid a redeclare collision with SpreadsheetsLinkingTest's
 * shFakeVaultResolver() when the full suite loads both files. Test-only.
 */
function shBindVaultResolver(): void
{
    app()->instance(VaultDocumentResolver::class, new class extends VaultDocumentResolver {
        public function available(): bool
        {
            return true;
        }

        public function resolve(string $tenantType, string $tenantId, string $documentId): array
        {
            return ['mimeType' => 'text/csv', 'storageKey' => 'test/key.csv', 'title' => 'Test Sheet'];
        }
    });
}

it('resolves links (vault + inventory + staff) on the records read', function () {
    $user = shFeatureUser();
    $vaultId = (string) Str::uuid();
    shBindVaultResolver();
    shFakeVault();
    app()->instance(InventoryDirectory::class, new class extends InventoryDirectory {
        public function search(string $t, string $i, ?string $q = null, ?string $s = 'active', int $l = 20): array { return [['vin' => '1HGCM82633A004352', 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']]; }
        public function lookupByVin(string $t, string $i, string $vin): ?array { return ['vin' => strtoupper($vin), 'year' => 2021, 'make' => 'Honda', 'model' => 'Accord', 'trim' => 'EX']; }
    });
    app()->instance(StaffDirectory::class, new class extends StaffDirectory {
        public function listAssignable(string $t, string $i, ?string $d = null, ?string $s = null, int $l = 100): array { return [['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'display_name' => 'Sam Steward', 'department_name' => 'Ops']]; }
        public function lookup(string $t, string $i, string $id, bool $includePii = false): ?array { return ['id' => $id, 'display_name' => 'Sam Steward', 'department_name' => 'Ops']; }
    });

    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Linked Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');
    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", ['targetType' => 'inventory.vehicle', 'targetId' => '1HGCM82633A004352'])->assertOk();
    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/links", ['targetType' => 'staff.employee', 'targetId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'])->assertOk();

    $rows = $this->actingAs($user)->getJson('/api/v1/spreadsheets/records')->assertOk()->json('data.records');
    $record = collect($rows)->firstWhere('id', $recordId);
    $links = collect($record['links']);

    expect($links)->toHaveCount(3);
    expect($links->firstWhere('targetType', 'vault.document')['label'])->toBe('Q3 COI');
    expect($links->firstWhere('targetType', 'inventory.vehicle')['label'])->toBe('2021 Honda Accord EX');
    expect($links->firstWhere('targetType', 'staff.employee')['label'])->toBe('Sam Steward');
});

it('returns records with an empty links array and null labels when seams are unavailable', function () {
    $user = shFeatureUser();
    $vaultId = (string) Str::uuid();
    shBindVaultResolver();
    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');

    // vault edge exists (written in store) but no directory bound → label null, no crash
    $rows = $this->actingAs($user)->getJson('/api/v1/spreadsheets/records')->assertOk()->json('data.records');
    $record = collect($rows)->firstWhere('id', $recordId);
    expect($record['links'])->toHaveCount(1)
        ->and($record['links'][0]['targetType'])->toBe('vault.document')
        ->and($record['links'][0]['label'])->toBeNull();
});
