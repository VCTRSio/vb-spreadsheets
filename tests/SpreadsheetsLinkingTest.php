<?php

declare(strict_types=1);

use App\Events\FeedEventRequested;
use App\Support\EntityReferenceService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Vctrs\Plugins\VbSpreadsheets\Services\VaultDocumentResolver;
use Vctrs\Plugins\VbSpreadsheets\Support\SpreadsheetsRelation;

require_once __DIR__.'/sh_bootstrap.php';

function shRecordEdges(string $recordId): array
{
    $ctx = app(TenantContext::class);

    return app(EntityReferenceService::class)->forSource($ctx->activeTenantType(), $ctx->activeTenantId(), SpreadsheetsRelation::SOURCE_TYPE, $recordId);
}

/**
 * Bind a fake VaultDocumentResolver so vault_excel store()/update() succeed in the
 * standalone harness (the sibling vault plugin is NOT enabled here, so the real
 * resolver's available() is false and SpreadsheetSourceBuilder would 422 before any
 * record — and therefore any edge/feed — is created). RecordController and
 * SpreadsheetSourceBuilder are both transient, so this bound instance is what the
 * request-time build resolves against. Test-only; no src/ production code changes.
 */
function shFakeVaultResolver(): void
{
    app()->instance(VaultDocumentResolver::class, new class extends VaultDocumentResolver
    {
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

it('writes an evidence edge when a vault_excel record is connected, and fires a feed event', function () {
    $user = shFeatureUser();
    shFakeVaultResolver();
    Event::fake([FeedEventRequested::class]);
    $vaultId = (string) Str::uuid();

    $res = $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Q3 Numbers', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ]);
    $res->assertOk();
    $recordId = (string) $res->json('data.id');

    $edges = shRecordEdges($recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('vault.document')
        ->and($edges[0]['target_id'])->toBe($vaultId)
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::EVIDENCE);

    Event::assertDispatched(FeedEventRequested::class, fn ($e) => $e->sourceId === $recordId && $e->eventType === 'spreadsheets.record.connected');
});

it('re-points the evidence edge when the vault document changes on update', function () {
    $user = shFeatureUser();
    shFakeVaultResolver();
    $a = (string) Str::uuid();
    $b = (string) Str::uuid();

    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $a,
    ])->json('data.id');
    expect(array_column(shRecordEdges($recordId), 'target_id'))->toBe([$a]);

    $this->actingAs($user)->putJson("/api/v1/spreadsheets/records/{$recordId}", [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $b,
    ])->assertOk();
    expect(array_column(shRecordEdges($recordId), 'target_id'))->toBe([$b]);
});

it('unlinks all edges when a record is soft-deleted', function () {
    $user = shFeatureUser();
    shFakeVaultResolver();
    $vaultId = (string) Str::uuid();
    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');
    expect(shRecordEdges($recordId))->toHaveCount(1);

    $this->actingAs($user)->deleteJson("/api/v1/spreadsheets/records/{$recordId}")->assertOk();
    expect(shRecordEdges($recordId))->toBe([]);
});

it('re-creates the vault evidence edge when a soft-deleted record is restored', function () {
    $user = shFeatureUser();
    shFakeVaultResolver();
    $vaultId = (string) Str::uuid();
    $recordId = (string) $this->actingAs($user)->postJson('/api/v1/spreadsheets/records', [
        'name' => 'Sheet', 'sourceType' => 'vault_excel', 'vaultDocumentId' => $vaultId,
    ])->json('data.id');

    // Soft-delete drops every edge (unlinkAllEdges)…
    $this->actingAs($user)->deleteJson("/api/v1/spreadsheets/records/{$recordId}")->assertOk();
    expect(shRecordEdges($recordId))->toBe([]);

    // …and admin restore re-links the vault.document 'evidence' edge from the
    // retained vault_document_id column.
    $this->actingAs($user)->postJson("/api/v1/spreadsheets/records/{$recordId}/admin/restore")->assertOk();

    $edges = shRecordEdges($recordId);
    expect($edges)->toHaveCount(1)
        ->and($edges[0]['target_type'])->toBe('vault.document')
        ->and($edges[0]['target_id'])->toBe($vaultId)
        ->and($edges[0]['relation'])->toBe(SpreadsheetsRelation::EVIDENCE);
});
