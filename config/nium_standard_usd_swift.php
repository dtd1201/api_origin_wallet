<?php

$authorization = null;
$authorizationJson = env('NIUM_STANDARD_HK_BH_USD_SWIFT_AUTHORIZATION_JSON');
if (is_string($authorizationJson) && trim($authorizationJson) !== '') {
    try {
        // Reuse the existing pure JSON validator to refuse duplicate object keys.
        \App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode($authorizationJson);
        $decoded = json_decode($authorizationJson, true, 64, JSON_THROW_ON_ERROR);
        if (is_array($decoded) && ! array_is_list($decoded)) $authorization = $decoded;
    } catch (\JsonException | \RuntimeException) {
        // Invalid private input never enables admission or falls back to an approval.
    }
}

// Separate opt-in: an existing exact HK/BH approval never becomes generic.
$populationAuthorization = null;
$populationJson = env('NIUM_STANDARD_USD_SWIFT_POPULATION_AUTHORIZATION_JSON');
if (is_string($populationJson) && trim($populationJson) !== '') {
    try {
        \App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode($populationJson);
        $decodedPopulation = json_decode($populationJson, true, 64, JSON_THROW_ON_ERROR);
        if (is_array($decodedPopulation) && ! array_is_list($decodedPopulation)) $populationAuthorization = $decodedPopulation;
    } catch (\JsonException | \RuntimeException) {}
}

return [
    // Emergency disable. No request-controlled override; propagate config to every process.
    'enabled' => env('NIUM_STANDARD_HK_BH_USD_SWIFT_ENABLED', false),
    // Private JSON only; never commit live approval, identifiers or reviewed evidence.
    // V2 PERMANENT_CORRIDOR uses businessScope(), not the per-transfer runtime scope().
    // Keep evidence_source/evidence_sha256 and the NIUM ticket in evidence_reference.
    // BUSINESS_OWNER_APPROVED is policy authority, not verified customer fee assignment.
    // Legacy unversioned authorization retains its exact scope and validity window.
    'authorization' => $authorization,
    // V3 PERMANENT_POPULATION requires explicit approval of genericBusinessScope().
    // Keep these disabled/unset until operator review, including the principal-only fee policy.
    'population_enabled' => env('NIUM_STANDARD_USD_SWIFT_POPULATION_ENABLED', false),
    'population_authorization' => $populationAuthorization,
    // Runtime evidence lifetime, independent of permanent business authorization.
    'corridor_valid_seconds' => 3600,
];
