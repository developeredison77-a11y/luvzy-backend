<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Services\Legal\LegalDocumentService;
use Tests\TestCase;

final class LegalDocumentsTest extends TestCase
{
    public function test_child_safety_standards_are_public(): void
    {
        $response = $this->getJson('/api/v1/documents/child-safety-standards')
            ->assertOk()
            ->assertJsonPath('data.title', 'Child Safety Standards')
            ->assertJsonPath('meta.member_terms', null)
            ->assertJsonPath('meta.host_terms', null)
            ->assertJsonStructure(['data' => ['title', 'lastUpdated', 'sections' => [['id', 'title', 'tag', 'intro', 'bullets']]]]);

        $this->assertStringContainsString('LUVZY', (string) $response->getContent());
        $this->assertStringNotContainsString('[INSERT', (string) $response->getContent());
        $this->assertStringNotContainsString('[OWNER INFORMATION REQUIRED', (string) $response->getContent());
    }

    public function test_unset_owner_values_render_the_placeholder_and_set_values_render(): void
    {
        config(['legal.owner.child_safety_contact_email' => null]);
        $unset = (string) $this->getJson('/api/v1/documents/child-safety-standards')->getContent();
        $this->assertStringContainsString(LegalDocumentService::PLACEHOLDER, $unset);
        $this->assertStringNotContainsString('{{', $unset);

        // A new service instance, as on a new request.
        config(['legal.owner.child_safety_contact_email' => 'safety@example.test', 'legal.retention.moderation_days' => 200]);
        $set = json_encode((new LegalDocumentService)->render('child-safety-standards'));
        $this->assertStringContainsString('safety@example.test', (string) $set);
        $this->assertStringContainsString('kept for 200 days', (string) json_encode((new LegalDocumentService)->render('privacy-policy')));
    }

    public function test_no_document_leaves_an_unresolved_token_or_insert_placeholder(): void
    {
        foreach (LegalDocumentService::DOCUMENTS as $document) {
            $json = (string) json_encode((new LegalDocumentService)->render($document));
            $this->assertStringNotContainsString('{{', $json, $document);
            $this->assertStringNotContainsString('[INSERT', $json, $document);
        }
    }

    public function test_member_terms_meta_and_hashes_ignore_owner_values(): void
    {
        foreach (LegalDocumentService::MEMBER_TERMS_DOCUMENTS as $document) {
            $key = str_replace('-', '_', $document);
            $hash = (new LegalDocumentService)->memberTermsHash($document);

            $this->getJson("/api/v1/documents/{$document}")
                ->assertOk()
                ->assertJsonPath('meta.member_terms.version', config("legal.member_terms.{$key}"))
                ->assertJsonPath('meta.member_terms.sha256', $hash);

            config(['legal.owner.operator_name' => 'Synthetic Operator', 'legal.owner.support_email' => 'support@example.test']);
            $this->assertSame($hash, (new LegalDocumentService)->memberTermsHash($document));
        }
    }

    public function test_host_terms_text_has_no_tokens_so_owner_values_never_change_its_hash(): void
    {
        $raw = json_decode((string) file_get_contents(resource_path('documents/terms-of-service.json')), true, flags: JSON_THROW_ON_ERROR);
        $section = collect($raw['sections'])->firstWhere('id', 'host-terms');

        $this->assertStringNotContainsString('{{', (string) json_encode($section));
        $this->assertSame(config('legal.host_terms.sha256'), (new LegalDocumentService)->currentEnglishHostTermsHash());
    }
}
