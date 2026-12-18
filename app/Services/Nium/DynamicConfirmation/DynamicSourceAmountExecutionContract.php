<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\{FinancialAuthorityV2Contract as C, PayoutAmountMode};

/** Candidate classification only. Current exact authenticated validation is independently mandatory. */
final class DynamicSourceAmountExecutionContract
{
    public const OMITTED_SOURCE = 'NIUM_QUOTE_BACKED_OMITTED_SOURCE_V1';
    public const DECLARED = 'NIUM_SCHEMA_DECLARED_AMOUNT_V1';

    public static function check(array $schema, string $currency, PayoutAmountMode $mode, array $amounts): string
    {
        if (in_array($mode->value, $schema['supported_amount_modes'], true)) {
            DynamicPayoutEligibility::assertAmounts($schema, $currency, $mode, $amounts);
            return self::DECLARED;
        }
        if ($mode === PayoutAmountMode::Destination) C::refuse('dynamic_payout_destination_amount_contract_unverified');
        if ($schema['supported_amount_modes'] !== [PayoutAmountMode::Destination->value]
            || $mode !== PayoutAmountMode::Source || $schema['source_amount_present'] !== false
            || $schema['allOf'] !== []
            || ! in_array('payout.destinationAmount', $schema['required'], true)
            || ! in_array('payout.sourceCurrency', $schema['required'], true)) {
            C::refuse('dynamic_payout_source_amount_contract_unverified');
        }
        $root = json_decode($schema['schema_json'], false, 64, JSON_THROW_ON_ERROR);
        // No composition, reference, boolean prohibition or unknown constraint can
        // be interpreted as omission. Restrict this resolution to flat scalar nodes;
        // Nium still evaluates their actual predicates against the exact instruction.
        foreach ($root->properties as $name => $node) {
            if ($name === 'payout.destinationAmount') continue; // Strictly parsed by schemaObservation.
            if ((! str_starts_with($name, 'beneficiary.') && ! str_starts_with($name, 'remitter.')
                    && ! in_array($name, ['payout.sourceCurrency', 'payout.quoteId', 'purposeCode', 'sourceOfFunds', 'customerComments'], true))
                || ! ($node instanceof \stdClass)
                || ! in_array($node->type ?? null, ['string', 'number', 'integer', 'boolean'], true)
                || array_diff(array_keys(get_object_vars($node)), ['$id', 'title', 'description', 'type',
                    'enum', 'const', 'pattern', 'minLength', 'maxLength']) !== []
                || (str_starts_with($name, 'payout.') && ! in_array($name, ['payout.sourceCurrency', 'payout.quoteId'], true))) {
                C::refuse('dynamic_payout_source_amount_contract_unverified');
            }
            foreach (['$id', 'title', 'description', 'pattern'] as $keyword) {
                if (property_exists($node, $keyword) && ! is_string($node->{$keyword})) {
                    C::refuse('dynamic_payout_source_amount_contract_unverified');
                }
            }
            foreach (['minLength', 'maxLength'] as $keyword) {
                if (property_exists($node, $keyword) && (! is_int($node->{$keyword}) || $node->{$keyword} < 0)) {
                    C::refuse('dynamic_payout_source_amount_contract_unverified');
                }
            }
            if ((isset($node->minLength, $node->maxLength) && $node->minLength > $node->maxLength)
                || (property_exists($node, 'const') && ! is_scalar($node->const))
                || (property_exists($node, 'enum') && (! is_array($node->enum) || $node->enum === []
                    || count(array_filter($node->enum, 'is_scalar')) !== count($node->enum)))) {
                C::refuse('dynamic_payout_source_amount_contract_unverified');
            }
        }
        // The omitted-field exception does not support undeclared payout requirements.
        foreach ($schema['required'] as $name) {
            if (str_starts_with($name, 'payout.') && ! in_array($name,
                ['payout.destinationAmount', 'payout.sourceCurrency', 'payout.quoteId'], true)) {
                C::refuse('dynamic_payout_source_amount_contract_unverified');
            }
        }
        $source = $root->properties->{'payout.sourceCurrency'} ?? null;
        if (! ($source instanceof \stdClass) || ($source->type ?? null) !== 'string'
            || array_diff(array_keys(get_object_vars($source)), ['$id', 'title', 'description', 'type', 'enum', 'const']) !== []
            || (property_exists($source, 'const') && $source->const !== 'USD')
            || (property_exists($source, 'enum') && (! is_array($source->enum) || ! in_array('USD', $source->enum, true)))) {
            C::refuse('dynamic_payout_source_amount_contract_unverified');
        }
        // No invented source bounds. The retained remittance contract caps USD
        // at two decimals. Conservatively retain the observed payout bounds on
        // the provider-returned destination, without changing the transmitted mode.
        DynamicPayoutEligibility::assertAmounts($schema, $currency, PayoutAmountMode::Destination, $amounts);
        return self::OMITTED_SOURCE;
    }
}
