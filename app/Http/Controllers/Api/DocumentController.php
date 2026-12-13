<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Legal\LegalDocumentService;
use Illuminate\Http\JsonResponse;

final class DocumentController extends Controller
{
    public function __invoke(string $document, LegalDocumentService $documents): JsonResponse
    {
        abort_unless(LegalDocumentService::isDocument($document), 404);
        $data = $documents->render($document);
        $response = response()->json(['data' => $data, 'meta' => [
            'document' => $document,
            'locale' => 'en',
            'host_terms' => $document === LegalDocumentService::HOST_TERMS_DOCUMENT ? [
                'version' => (string) config('legal.host_terms.version'),
                'sha256' => (string) config('legal.host_terms.sha256'),
            ] : null,
        ]]);
        $response->headers->set('Content-Language', 'en');

        return $response;
    }
}
