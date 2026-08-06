<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Services;

use App\Plugins\PluginManager;
use App\Storage\ObjectStore;
use Illuminate\Validation\ValidationException;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;

/**
 * The single seam between the spreadsheets plugin and the vault plugin: every
 * read of vault content + the ObjectStore lives here, so the vault coupling and
 * the graceful-degradation guard sit in exactly one place. All vault reads route
 * through the core VaultDirectory seam (no direct Vault\Models\* imports).
 */
class VaultDocumentResolver
{
    /**
     * Spreadsheet MIME allowlist.
     *
     * QOL DIVERGENCE (T2B-12): the reference validation.ts allowlist includes
     * `text/plain`, which matches arbitrary text files masquerading as CSV. We
     * drop it and accept only real spreadsheet/CSV mimes. Registered in
     * docs/superpowers/qol-divergences.md.
     *
     * @var list<string>
     */
    private const SPREADSHEET_MIME_TYPES = [
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-excel',
        'text/csv',
        'application/csv',
    ];

    public static function isSpreadsheetMime(?string $mime): bool
    {
        return $mime !== null && in_array($mime, self::SPREADSHEET_MIME_TYPES, true);
    }

    /**
     * Whether vault-backed spreadsheets can be resolved for the active tenant.
     * class_exists + bound proves the VaultDirectory seam is present and wired;
     * isEnabled is the tenant-scoped, DB-backed signal that vault is on for this
     * rooftop. Mirrors the guard idiom in the LinksRecords trait.
     */
    public function available(): bool
    {
        return class_exists(\Vctrs\Plugins\Vault\VaultDirectory::class)
            && app()->bound(\Vctrs\Plugins\Vault\VaultDirectory::class)
            && app(PluginManager::class)->isEnabled('vault');
    }

    /**
     * Resolve a tenant-scoped vault document + its current version's mime and
     * storage key via the VaultDirectory seam. Every failure surfaces as a
     * ValidationException on the `vaultDocumentId` field (the Inertia-form
     * idiom), never a raw 404.
     *
     * @return array{mimeType: string, storageKey: string, title: string}
     */
    public function resolve(string $tenantType, string $tenantId, string $documentId): array
    {
        if (! $this->available()) {
            throw ValidationException::withMessages([
                'vaultDocumentId' => 'Vault is not available for this rooftop.',
            ]);
        }

        $resolved = app(\Vctrs\Plugins\Vault\VaultDirectory::class)
            ->resolveContent($tenantType, $tenantId, $documentId);

        if ($resolved === null) {
            throw ValidationException::withMessages([
                'vaultDocumentId' => 'Vault document not found for the active tenant.',
            ]);
        }

        if (! self::isSpreadsheetMime($resolved['mime_type'])) {
            throw ValidationException::withMessages([
                'vaultDocumentId' => 'Vault document must be an Excel or CSV spreadsheet file.',
            ]);
        }

        return [
            'mimeType' => $resolved['mime_type'],
            'storageKey' => $resolved['storage_key'],
            'title' => $resolved['title'],
        ];
    }

    /**
     * Tenant-scoped vault documents whose current version is a spreadsheet mime.
     * Feeds the manage picker. Empty list when vault is unavailable.
     *
     * @return list<array{id: string, title: string}>
     */
    public function eligibleDocuments(string $tenantType, string $tenantId): array
    {
        if (! $this->available()) {
            return [];
        }

        $directory = app(\Vctrs\Plugins\Vault\VaultDirectory::class);

        // The eligibleDocuments seam returns id/title/document_class/current_version
        // but no mime, so we re-resolve each candidate to filter by spreadsheet
        // mime. Bounded N+1: the candidate list is capped at ≤100 by the seam. A
        // future batch-mime seam (mimes for a set of ids in one call) could remove
        // the per-document resolveContent round-trips.
        $eligible = [];
        foreach ($directory->eligibleDocuments($tenantType, $tenantId) as $candidate) {
            $resolved = $directory->resolveContent($tenantType, $tenantId, (string) $candidate['id']);
            if ($resolved !== null && self::isSpreadsheetMime($resolved['mime_type'])) {
                $eligible[] = ['id' => (string) $candidate['id'], 'title' => (string) $candidate['title']];
            }
        }

        // The seam lists candidates by updated_at desc; the picker contract is
        // title-ordered, so re-sort here to preserve the original behavior.
        usort($eligible, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']));

        return $eligible;
    }

    /**
     * Re-sign a short-lived GET URL for the record's backing vault document
     * (current version storage_key). Mirrors VaultApiController::download.
     */
    public function signedDownloadUrl(SpreadsheetRecord $record, int $ttlSeconds): string
    {
        $resolved = app(\Vctrs\Plugins\Vault\VaultDirectory::class)
            ->resolveContent(
                (string) $record->tenant_type,
                (string) $record->tenant_id,
                (string) $record->vault_document_id,
            );

        abort_if(
            $resolved === null || ($resolved['storage_key'] ?? null) === null,
            404,
            'Vault document version not found.',
        );

        return app(ObjectStore::class)->signedDownloadUrl($resolved['storage_key'], $ttlSeconds);
    }
}
