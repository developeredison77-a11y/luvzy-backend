<?php

/*
 * Legal documents members must accept. Literal values on purpose (not env): the accepted version is evidence.
 *
 * host_terms.sha256 is the sha256 of JSON.stringify(the rendered English host-terms section) of the Terms of Service
 * (resources/documents/terms-of-service.json). Changing
 * that English text needs a release that updates host_terms.version and host_terms.sha256 together (the Host Terms publish
 * guard blocks any English publish, sync or rollback that does not match). A new version makes every host accept again.
 */
return [
    'host_terms' => [
        'version' => '2026-11-24',
        'sha256' => '590e757aa775a2627dcb071c4f2e5cd4274c8dc3e2035356b25a953857e12366',
    ],
];
