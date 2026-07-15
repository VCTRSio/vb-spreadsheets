<?php

use App\Plugins\PluginManager;
use App\Storage\ObjectStore;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;
use Vctrs\Plugins\VbSpreadsheets\Services\VaultDocumentResolver;

require_once __DIR__.'/sh_bootstrap.php';

const SH_XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

function shSheetBindTenant(string $userId): void
{
    app()->instance(TenantContext::class, new TenantContext($userId, 'rooftop', PLUGIN_TEST_TENANT, 't'));
}

// ── QOL divergence T2B-12: pure static allowlist — fully testable standalone ─────

it('drops text/plain from the mime allowlist (T2B-12)', function () {
    expect(VaultDocumentResolver::isSpreadsheetMime('text/plain'))->toBeFalse()
        ->and(VaultDocumentResolver::isSpreadsheetMime('text/csv'))->toBeTrue()
        ->and(VaultDocumentResolver::isSpreadsheetMime('application/csv'))->toBeTrue()
        ->and(VaultDocumentResolver::isSpreadsheetMime(SH_XLSX_MIME))->toBeTrue()
        ->and(VaultDocumentResolver::isSpreadsheetMime(null))->toBeFalse();
});

// ── Graceful degradation when vault is off — testable standalone (no vault models
//    are instantiated; available() short-circuits on the mocked isEnabled=false). ─

it('rejects vault_excel resolution when the vault plugin is unavailable', function () {
    $u = pluginTestUser();
    shSheetBindTenant($u->id);

    $pm = Mockery::mock(PluginManager::class);
    $pm->shouldReceive('isEnabled')->with('vault')->andReturn(false);
    app()->instance(PluginManager::class, $pm);

    app(VaultDocumentResolver::class)->resolve('rooftop', PLUGIN_TEST_TENANT, '00000000-0000-0000-0000-0000000000aa');
})->throws(ValidationException::class);

it('returns no eligible documents when the vault plugin is unavailable', function () {
    $u = pluginTestUser();
    shSheetBindTenant($u->id);

    $pm = Mockery::mock(PluginManager::class);
    $pm->shouldReceive('isEnabled')->with('vault')->andReturn(false);
    app()->instance(PluginManager::class, $pm);

    $eligible = app(VaultDocumentResolver::class)->eligibleDocuments('rooftop', PLUGIN_TEST_TENANT);

    expect($eligible)->toBe([]);
});

// ── Real vault-document paths — require the sibling vault plugin (Gotcha #10) ─────

it('resolves a tenant-scoped spreadsheet document', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    shSheetBindTenant($u->id);
    $doc = shMakeVaultDoc($u->id);

    $out = app(VaultDocumentResolver::class)->resolve('rooftop', PLUGIN_TEST_TENANT, $doc->id);

    expect($out['mimeType'])->toBe(SH_XLSX_MIME)
        ->and($out['title'])->toBe('Numbers')
        ->and($out['storageKey'])->toContain("/{$doc->id}/1/f.xlsx");
});

it('rejects a non-spreadsheet mime', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    shSheetBindTenant($u->id);
    $doc = shMakeVaultDoc($u->id, 'application/pdf');

    app(VaultDocumentResolver::class)->resolve('rooftop', PLUGIN_TEST_TENANT, $doc->id);
})->throws(ValidationException::class);

it('rejects a cross-tenant document as not found', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    shSheetBindTenant($u->id);
    $foreign = shMakeVaultDoc($u->id, SH_XLSX_MIME, '22222222-2222-2222-2222-222222222222');

    app(VaultDocumentResolver::class)->resolve('rooftop', PLUGIN_TEST_TENANT, $foreign->id);
})->throws(ValidationException::class);

it('lists only spreadsheet-mime documents as eligible', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    shSheetBindTenant($u->id);
    $sheet = shMakeVaultDoc($u->id, SH_XLSX_MIME);
    shMakeVaultDoc($u->id, 'application/pdf');

    $eligible = app(VaultDocumentResolver::class)->eligibleDocuments('rooftop', PLUGIN_TEST_TENANT);

    expect($eligible)->toHaveCount(1)->and($eligible[0]['id'])->toBe($sheet->id);
});

it('signs a download url from the record\'s latest version', function () {
    if (! shVaultAvailable()) {
        $this->markTestSkipped('vault sibling not enabled in the standalone harness (Gotcha #10)');
    }

    $u = pluginTestUser();
    shSheetBindTenant($u->id);
    app()->instance(ObjectStore::class, new \Tests\Support\FakeObjectStore);
    $doc = shMakeVaultDoc($u->id);

    $record = \Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => PLUGIN_TEST_TENANT,
        'name' => 'V', 'source_type' => 'vault_excel', 'vault_document_id' => $doc->id,
        'mime_type' => SH_XLSX_MIME, 'display_order' => 0, 'created_by' => $u->id,
    ]);

    $url = app(VaultDocumentResolver::class)->signedDownloadUrl($record, 300);

    expect($url)->toContain($doc->id);
});

/**
 * Vault document factory — referenced only inside vault-gated (skipped) tests, so the
 * absent-vault standalone harness never autoloads the vault models.
 */
function shMakeVaultDoc(string $userId, string $mime = SH_XLSX_MIME, string $tenantId = PLUGIN_TEST_TENANT)
{
    $doc = \Vctrs\Plugins\Vault\Models\Document::withoutTenantScope()->create([
        'tenant_type' => 'rooftop', 'tenant_id' => $tenantId,
        'title' => 'Numbers', 'document_class' => 'sop', 'current_state' => 'draft',
        'current_version' => 1, 'created_by' => $userId,
    ]);
    \Vctrs\Plugins\Vault\Models\DocumentVersion::create([
        'document_id' => $doc->id, 'version' => 1,
        'storage_key' => "vault/rooftop/{$tenantId}/{$doc->id}/1/f.xlsx",
        'mime_type' => $mime, 'file_size_bytes' => null,
        'uploaded_by' => $userId, 'extraction_status' => 'pending',
    ]);

    return $doc;
}
