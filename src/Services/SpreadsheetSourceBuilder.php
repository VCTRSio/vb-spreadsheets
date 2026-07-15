<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbSpreadsheets\Services;

use Illuminate\Validation\ValidationException;

/**
 * Ports validation.ts (normalizeSpreadsheetSourceUrls) + buildSourceValues:
 * given a source type + raw inputs, produce the persisted column values
 * {embed_url, external_url, vault_document_id, mime_type}. Google/Microsoft
 * URLs are normalized/allowlisted here; vault_excel is delegated to the
 * VaultDocumentResolver (the only vault-aware unit).
 */
class SpreadsheetSourceBuilder
{
    private const GOOGLE_SHEETS_RE = '#^https://docs\.google\.com/spreadsheets/d/([A-Za-z0-9\-_]+)#i';

    private const MICROSOFT_SPREADSHEET_RE =
        '#^https://(?:[^/]+\.)?(?:sharepoint\.com|office\.com|officeapps\.live\.com|onedrive\.live\.com|1drv\.ms)/#i';

    public function __construct(private readonly VaultDocumentResolver $vault) {}

    /**
     * @return array{embed_url: ?string, external_url: ?string, vault_document_id: ?string, mime_type: ?string}
     */
    public function build(
        string $sourceType,
        string $tenantType,
        string $tenantId,
        ?string $url,
        ?string $vaultDocumentId,
    ): array {
        if ($sourceType === 'vault_excel') {
            if ($vaultDocumentId === null || $vaultDocumentId === '') {
                throw ValidationException::withMessages([
                    'vaultDocumentId' => 'A Vault document is required for a Vault-backed spreadsheet.',
                ]);
            }

            $resolved = $this->vault->resolve($tenantType, $tenantId, $vaultDocumentId);

            return [
                'embed_url' => null,
                'external_url' => null,
                'vault_document_id' => $vaultDocumentId,
                'mime_type' => $resolved['mimeType'],
            ];
        }

        $normalized = $this->normalizeUrl($sourceType, (string) $url);

        return [
            'embed_url' => $normalized['embed_url'],
            'external_url' => $normalized['external_url'],
            'vault_document_id' => null,
            'mime_type' => null,
        ];
    }

    /**
     * @return array{embed_url: string, external_url: string}
     */
    private function normalizeUrl(string $sourceType, string $inputUrl): array
    {
        $trimmed = trim($inputUrl);

        if ($sourceType === 'google_sheet') {
            if (preg_match(self::GOOGLE_SHEETS_RE, $trimmed, $m) !== 1) {
                throw ValidationException::withMessages([
                    'url' => 'Invalid Google Sheets URL. Use a docs.google.com/spreadsheets link.',
                ]);
            }

            return [
                'embed_url' => "https://docs.google.com/spreadsheets/d/{$m[1]}/preview",
                'external_url' => $trimmed,
            ];
        }

        // microsoft_embed
        if (preg_match(self::MICROSOFT_SPREADSHEET_RE, $trimmed) !== 1) {
            throw ValidationException::withMessages([
                'url' => 'Invalid Microsoft workbook URL. Use a SharePoint, OneDrive, or Office workbook link.',
            ]);
        }

        return ['embed_url' => $trimmed, 'external_url' => $trimmed];
    }
}
