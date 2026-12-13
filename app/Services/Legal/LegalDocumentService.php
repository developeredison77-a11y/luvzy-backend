<?php

declare(strict_types=1);

namespace App\Services\Legal;

use JsonException;
use LogicException;

/** Reads the published English legal and FAQ text without a translation database. */
final class LegalDocumentService
{
    public const DOCUMENTS = ['terms-of-service', 'privacy-policy', 'community-guidelines', 'faq'];

    public const HOST_TERMS_DOCUMENT = 'terms-of-service';

    private const HASH_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR;

    /** @var array<string, array<string, mixed>> */
    private array $documents = [];

    public static function isDocument(string $document): bool
    {
        return in_array($document, self::DOCUMENTS, true);
    }

    /** @return array<string, mixed> */
    public function render(string $document): array
    {
        if (! self::isDocument($document)) {
            throw new LogicException("Unknown document {$document}.");
        }
        if (isset($this->documents[$document])) {
            return $this->documents[$document];
        }
        $path = resource_path('documents/'.$document.'.json');
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new LogicException("Document missing: {$document}");
        }
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new LogicException("Invalid document: {$document}");
        }

        return $this->documents[$document] = $this->resolveConfig($data);
    }

    public function currentEnglishHostTermsHash(): ?string
    {
        foreach ($this->render(self::HOST_TERMS_DOCUMENT)['sections'] ?? [] as $section) {
            if (($section['id'] ?? null) === 'host-terms') {
                try {
                    return hash('sha256', json_encode($section, self::HASH_FLAGS));
                } catch (JsonException) {
                    return null;
                }
            }
        }

        return null;
    }

    private function resolveConfig(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_keys($value) === ['$config']) {
            $key = $value['$config'];
            if (! in_array($key, ['legal.host_terms.version', 'legal.host_terms.sha256'], true)) {
                throw new LogicException('Invalid document config reference.');
            }

            return (string) config($key);
        }
        foreach ($value as $key => $child) {
            $value[$key] = $this->resolveConfig($child);
        }

        return $value;
    }
}
