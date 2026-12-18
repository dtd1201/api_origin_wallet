<?php

return [
    // Enable only after reviewing scoped Nium product/collection evidence. No runtime override.
    'enabled' => env('NIUM_STANDARD_HK_BH_USD_SWIFT_ENABLED', false),
    // Server-controlled approval: scope, approved_by, reference, evidence_sha256,
    // valid_from, valid_until, wallet_debit_model=PRINCIPAL_ONLY, evidence_source=NIUM.
    // Scope must match NiumStandardUsdSwiftAdmission::scope() exactly.
    'authorization' => null,
    'corridor_valid_seconds' => 3600,
];
