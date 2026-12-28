<?php

/*
 * Legal documents members must accept. Versions and hashes are literal values on purpose (not env): the accepted
 * version is evidence.
 *
 * host_terms.sha256 is the sha256 of JSON.stringify(the rendered English host-terms section) of the Terms of Service
 * (resources/documents/terms-of-service.json). Changing
 * that English text needs a release that updates host_terms.version and host_terms.sha256 together (the Host Terms publish
 * guard blocks any English publish, sync or rollback that does not match). A new version makes every host accept again.
 *
 * member_terms versions cover the whole Terms of Service and Community Guidelines. Bump them when a change to
 * either file must be accepted again. Their hashes are taken from the raw files, so owner values never change them.
 *
 * owner and retention fill the {{legal.owner.*}} and {{legal.retention.*}} document tokens. An unset owner value
 * renders as a visible placeholder. The retention periods need lawyer review.
 */
return [
    'host_terms' => [
        'version' => '2026-12-28',
        'sha256' => 'f7d46e6edb42b32e571010f9bcde187f42add7a16bec69ff7b3dfdafac3851c4',
    ],
    'member_terms' => [
        'enforce' => (bool) env('LEGAL_MEMBER_TERMS_ENFORCE', true),
        'terms_of_service' => '2026-12-28',
        'community_guidelines' => '2026-12-28',
    ],
    'retention' => [
        'moderation_days' => (int) env('LEGAL_RETENTION_MODERATION_DAYS', 180),
        'reregistration_block_days' => (int) env('LEGAL_REREGISTRATION_BLOCK_DAYS', 180),
    ],
    'owner' => [
        'operator_name' => env('LEGAL_OPERATOR_NAME'),
        'registered_address' => env('LEGAL_REGISTERED_ADDRESS'),
        'support_email' => env('LEGAL_SUPPORT_EMAIL'),
        'privacy_email' => env('LEGAL_PRIVACY_EMAIL'),
        'grievance_officer_name' => env('LEGAL_GRIEVANCE_OFFICER_NAME'),
        'grievance_officer_email' => env('LEGAL_GRIEVANCE_OFFICER_EMAIL'),
        'child_safety_contact_name' => env('LEGAL_CHILD_SAFETY_CONTACT_NAME'),
        'child_safety_contact_email' => env('LEGAL_CHILD_SAFETY_CONTACT_EMAIL'),
        'authority_reporting_procedure' => env('LEGAL_AUTHORITY_REPORTING_PROCEDURE'),
        'escalation_owner' => env('LEGAL_ESCALATION_OWNER'),
        'server_regions' => env('LEGAL_SERVER_REGIONS'),
    ],
];
