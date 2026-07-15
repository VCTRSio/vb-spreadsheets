<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Services;

use App\Plugins\PluginManager;
use App\Storage\ObjectStore;
use Illuminate\Validation\ValidationException;
use Vctrs\Plugins\VbSpreadsheets\Models\SpreadsheetRecord;
use Vctrs\Plugins\Vault\Models\Document;
use Vctrs\Plugins\Vault\Models\DocumentVersion;

/**
 * The single seam between the spreadsheets plugin and the vault plugin: every
 * read of vault's Eloquent models + the ObjectStore lives here, so the vault
 * coupling and the graceful-degradation guard sit in exactly one place.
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
     * class_exists proves the plugin code is present; isEnabled is the
     * tenant-scoped, DB-backed signal that vault is on for this rooftop.
     */
    public function available(): bool
    {
        return class_exists(Document::class)
            && app(PluginManager::class)->isEnabled('vault');
    }

    /**
     * Resolve a tenant-scoped vault document + its latest version's mime and
     * storage key. Every failure surfaces as a ValidationException on the
     * `vaultDocumentId` field (the Inertia-form idiom), never a raw 404.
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

        /** @var Document|null $document */
        $document = Document::active()
            ->where('id', $documentId)
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($document === null) {
            throw ValidationException::withMessages([
                'vaultDocumentId' => 'Vault document not found for the active tenant.',
            ]);
        }

        /** @var DocumentVersion|null $version */
        $version = $document->latestVersion()->first();

        if ($version === null || ! self::isSpreadsheetMime($version->mime_type)) {
            throw ValidationException::withMessages([
                'vaultDocumentId' => 'Vault document must be an Excel or CSV spreadsheet file.',
            ]);
        }

        return [
            'mimeType' => $version->mime_type,
            'storageKey' => $version->storage_key,
            'title' => $document->title,
        ];
    }

    /**
     * Tenant-scoped vault documents whose latest version is a spreadsheet mime.
     * Feeds the manage picker. Empty list when vault is unavailable.
     *
     * @return list<array{id: string, title: string}>
     */
    public function eligibleDocuments(string $tenantType, string $tenantId): array
    {
        if (! $this->available()) {
            return [];
        }

        $documents = Document::active()
            ->where('tenant_type', $tenantType)
            ->where('tenant_id', $tenantId)
            ->with('latestVersion')
            ->orderBy('title')
            ->get();

        $eligible = [];
        foreach ($documents as $document) {
            /** @var DocumentVersion|null $version */
            $version = $document->latestVersion;
            if ($version !== null && self::isSpreadsheetMime($version->mime_type)) {
                $eligible[] = ['id' => $document->id, 'title' => $document->title];
            }
        }

        return $eligible;
    }

    /**
     * Re-sign a short-lived GET URL for the record's backing vault document
     * (latest version storage_key). Mirrors VaultApiController::download.
     */
    public function signedDownloadUrl(SpreadsheetRecord $record, int $ttlSeconds): string
    {
        /** @var DocumentVersion|null $version */
        $version = DocumentVersion::query()
            ->where('document_id', $record->vault_document_id)
            ->orderByDesc('version')
            ->first();

        abort_if($version === null, 404, 'Vault document version not found.');

        return app(ObjectStore::class)->signedDownloadUrl($version->storage_key, $ttlSeconds);
    }
}
