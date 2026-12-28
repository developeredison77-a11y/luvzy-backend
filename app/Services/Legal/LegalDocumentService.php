<?php

declare(strict_types=1);

namespace App\Services\Legal;

use JsonException;
use LogicException;

/** Reads the published English legal and FAQ text without a translation database. */
final class LegalDocumentService
{
    public const DOCUMENTS = ['terms-of-service', 'privacy-policy', 'community-guidelines', 'child-safety-standards', 'faq'];

    public const HOST_TERMS_DOCUMENT = 'terms-of-service';

    /** Documents every member must accept (config `legal.member_terms`). */
    public const MEMBER_TERMS_DOCUMENTS = ['terms-of-service', 'community-guidelines'];

    public const PLACEHOLDER = 'To be provided by LUVZY before launch';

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
        $data = json_decode($this->read($document), true, 512, JSON_THROW_ON_ERROR);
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

    /** Hash of the raw file, before config and tokens resolve, so owner values never change it. */
    public function memberTermsHash(string $document): string
    {
        if (! in_array($document, self::MEMBER_TERMS_DOCUMENTS, true)) {
            throw new LogicException("No member terms for {$document}.");
        }

        // Line endings differ between checkouts and must not change the hash.
        return hash('sha256', str_replace("\r\n", "\n", $this->read($document)));
    }

    private function read(string $document): string
    {
        $path = resource_path('documents/'.$document.'.json');
        $json = is_file($path) ? file_get_contents($path) : false;
        if ($json === false) {
            throw new LogicException("Document missing: {$document}");
        }

        return $json;
    }

    private function resolveTokens(string $text): string
    {
        return (string) preg_replace_callback('/\{\{\s*(legal\.[a-z0-9_.]+)\s*\}\}/', static function (array $match): string {
            $key = $match[1];
            if (! preg_match('/^legal\.(owner|retention)\.[a-z_]+$/', $key) || ! config()->has($key)) {
                throw new LogicException('Invalid document config reference.');
            }
            $value = trim((string) config($key));

            return $value === '' ? self::PLACEHOLDER : $value;
        }, $text);
    }

    private function resolveConfig(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->resolveTokens($value);
        }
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
