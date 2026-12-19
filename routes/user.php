<?php

use App\Http\Controllers\Api\User\BalanceController;
use App\Http\Controllers\Api\User\BankAccountController;
use App\Http\Controllers\Api\User\BeneficiaryController;
use App\Http\Controllers\Api\User\BusinessRegistryVerificationController;
use App\Http\Controllers\Api\User\FxOrderController;
use App\Http\Controllers\Api\User\FxQuoteController;
use App\Http\Controllers\Api\User\IdentityVerificationController;
use App\Http\Controllers\Api\User\KycApplicantCorrectionController;
use App\Http\Controllers\Api\User\KycSubmissionController;
use App\Http\Controllers\Api\User\NiumCorporateConstantsController;
use App\Http\Controllers\Api\User\NiumDynamicPayoutController;
use App\Http\Controllers\Api\User\NiumDynamicFinancialPreparationController;
use App\Http\Controllers\Api\User\NiumPurposeCodeController;
use App\Http\Controllers\Api\User\NiumRfiCaseController;
use App\Http\Controllers\Api\User\OverviewController;
use App\Http\Controllers\Api\User\ProfileController;
use App\Http\Controllers\Api\User\ProviderAccountController;
use App\Http\Controllers\Api\User\ProviderDataSyncController;
use App\Http\Controllers\Api\User\TransactionController;
use App\Http\Controllers\Api\User\TransferController;
use Illuminate\Support\Facades\Route;

Route::get('users/{user}/overview', [OverviewController::class, 'show']);
Route::prefix('users/{user}/nium/dynamic-payouts')->whereNumber('user')->group(function (): void {
    Route::get('/', [NiumDynamicPayoutController::class, 'index']);
    Route::get('options', [NiumDynamicPayoutController::class, 'options']);
    Route::post('quotes', [NiumDynamicPayoutController::class, 'quote']);
    Route::post('reviews', [NiumDynamicPayoutController::class, 'review']);
    // Explicit server-issued verified protocol; default adapters and production remain closed.
    Route::post('quote-only', [\App\Http\Controllers\Api\User\NiumDynamicVerifiedPaymentController::class, 'quoteOnly']);
    Route::post('financial-v2/verified/quotes', [\App\Http\Controllers\Api\User\NiumDynamicVerifiedPaymentController::class, 'quote']);
    Route::post('financial-v2/verified/reviews', [\App\Http\Controllers\Api\User\NiumDynamicVerifiedPaymentController::class, 'review']);
    Route::post('financial-v2/verified/confirm', [\App\Http\Controllers\Api\User\NiumDynamicVerifiedPaymentController::class, 'confirm']);
    Route::get('financial-v2/verified/confirmation-outcome', [\App\Http\Controllers\Api\User\NiumDynamicVerifiedPaymentController::class, 'outcome']);
    // V2 candidate preparation only. No endpoint issues executable consent.
    Route::post('financial-v2/quotes', [NiumDynamicFinancialPreparationController::class, 'quote']);
    Route::post('financial-v2/reviews', [NiumDynamicFinancialPreparationController::class, 'review']);
    Route::post('financial-v2/confirm', [NiumDynamicFinancialPreparationController::class, 'confirm']);
    Route::post('/', [NiumDynamicPayoutController::class, 'submit']);
    Route::get('{intent}', [NiumDynamicPayoutController::class, 'show'])->whereUuid('intent');
});
Route::get('users/{user}/profile', [ProfileController::class, 'show']);
Route::put('users/{user}/profile', [ProfileController::class, 'update']);
Route::get('users/{user}/kyc-profile', [KycSubmissionController::class, 'show']);
Route::put('users/{user}/kyc-profile', [KycSubmissionController::class, 'submit']);
Route::get('users/{user}/kyc-profile/applicant-correction', [KycApplicantCorrectionController::class, 'show']);
Route::post('users/{user}/kyc-profile/applicant-correction', [KycApplicantCorrectionController::class, 'store']);
Route::post('users/{user}/kyc-profile/applicant-correction/{correction}/proof-of-address', [KycApplicantCorrectionController::class, 'uploadProofOfAddress']);
Route::post('users/{user}/kyc-profile/documents', [KycSubmissionController::class, 'uploadDocument']);
Route::get('users/{user}/nium-rfi-cases', [NiumRfiCaseController::class, 'index']);
Route::post('users/{user}/nium-rfi-documents', [NiumRfiCaseController::class, 'upload']);
Route::put('users/{user}/nium-rfi-cases/{niumRfiCase}/draft', [NiumRfiCaseController::class, 'draft']);
Route::post('users/{user}/nium-rfi-cases/{niumRfiCase}/submit', [NiumRfiCaseController::class, 'submit']);
Route::post('users/{user}/kyc-profile/requirements/{requirement}/resubmit', [KycSubmissionController::class, 'resubmitRequirement']);
Route::post('users/{user}/kyc-profile/business-registry/verify', BusinessRegistryVerificationController::class);
Route::get('users/{user}/kyc-profile/corporate-constants', NiumCorporateConstantsController::class);
Route::get('users/{user}/kyc-submission', [KycSubmissionController::class, 'show']);
Route::put('users/{user}/kyc-submission', [KycSubmissionController::class, 'submit']);
Route::post('users/{user}/identity-verification-sessions', [IdentityVerificationController::class, 'start']);
Route::post('users/{user}/identity-verification-sessions/{identityVerificationSession}/uploads', [IdentityVerificationController::class, 'upload']);
Route::post('users/{user}/identity-verification-sessions/{identityVerificationSession}/complete', [IdentityVerificationController::class, 'complete']);

Route::middleware('profile.complete')->group(function (): void {
    Route::get('users/{user}/nium/payment-flow', \App\Http\Controllers\Api\User\NiumPaymentFlowController::class)
        ->middleware(\App\Http\Middleware\AuthNoStore::class);
    Route::get('users/{user}/provider-accounts', [ProviderAccountController::class, 'index']);
    Route::get('users/{user}/provider-accounts/{provider}', [ProviderAccountController::class, 'show']);
    Route::get('users/{user}/provider-accounts/{provider}/virtual-accounts', [ProviderAccountController::class, 'virtualAccounts']);
    Route::post('users/{user}/provider-accounts/{provider}/link', [ProviderAccountController::class, 'link']);
    Route::post('users/{user}/provider-accounts/{provider}/complete', [ProviderAccountController::class, 'complete']);
    Route::post('users/{user}/provider-accounts/{provider}/request-connect', [ProviderAccountController::class, 'requestConnect']);
    Route::post('users/{user}/provider-accounts/{provider}/virtual-account', [ProviderAccountController::class, 'assignVirtualAccount']);
    Route::post('users/{user}/providers/{provider}/sync/accounts', [ProviderDataSyncController::class, 'syncAccounts']);
    Route::post('users/{user}/providers/{provider}/sync/balances', [ProviderDataSyncController::class, 'syncBalances']);
    Route::post('users/{user}/providers/{provider}/sync/transactions', [ProviderDataSyncController::class, 'syncTransactions']);

    Route::post('users/{user}/fx-quotes', [FxQuoteController::class, 'store']);
    Route::get('users/{user}/fx-quotes', [FxQuoteController::class, 'index']);
    Route::get('users/{user}/fx-quotes/{fxQuote}', [FxQuoteController::class, 'show']);
    Route::post('users/{user}/fx-orders', [FxOrderController::class, 'store']);
    Route::get('users/{user}/fx-orders', [FxOrderController::class, 'index']);
    Route::get('users/{user}/fx-orders/{fxOrder}', [FxOrderController::class, 'show']);

    Route::get('users/{user}/balances', [BalanceController::class, 'index']);
    Route::get('users/{user}/bank-accounts', [BankAccountController::class, 'index']);
    Route::get('users/{user}/bank-accounts/{bankAccount}', [BankAccountController::class, 'show']);

    Route::get('users/{user}/beneficiaries/dynamic-options', [BeneficiaryController::class, 'dynamicOptions'])
        ->middleware(\App\Http\Middleware\AuthNoStore::class);
    Route::get('users/{user}/beneficiaries/requirements', [BeneficiaryController::class, 'requirements']);
    Route::get('users/{user}/beneficiaries/payout-methods', [BeneficiaryController::class, 'payoutMethods']);
    Route::post('users/{user}/beneficiaries', [BeneficiaryController::class, 'store']);
    Route::get('users/{user}/beneficiaries', [BeneficiaryController::class, 'index']);
    Route::put('users/{user}/beneficiaries/{beneficiary}', [BeneficiaryController::class, 'update']);
    Route::delete('users/{user}/beneficiaries/{beneficiary}', [BeneficiaryController::class, 'destroy']);
    Route::get('users/{user}/beneficiaries/{beneficiary}', [BeneficiaryController::class, 'show']);

    Route::post('users/{user}/transfers/review', [TransferController::class, 'review']);
    Route::post('users/{user}/transfers', [TransferController::class, 'store']);
    Route::get('users/{user}/transfers', [TransferController::class, 'index']);
    Route::get('users/{user}/transfers/nium-purpose-codes', NiumPurposeCodeController::class);
    Route::post('users/{user}/transfers/{transfer}/submit', [TransferController::class, 'submit']);
    Route::post('users/{user}/transfers/{transfer}/sync-status', [TransferController::class, 'syncStatus']);
    Route::post('users/{user}/transfers/{transfer}/cancel', [TransferController::class, 'cancel']);
    Route::get('users/{user}/transfers/{transfer}', [TransferController::class, 'show']);

    Route::get('users/{user}/transaction-activity', [\App\Http\Controllers\Api\User\TransactionActivityController::class, 'index']);
    Route::get('users/{user}/transaction-activity/{activityId}', [\App\Http\Controllers\Api\User\TransactionActivityController::class, 'show']);
    Route::get('users/{user}/transactions', [TransactionController::class, 'index']);
    Route::get('users/{user}/transactions/{transaction}', [TransactionController::class, 'show']);
});
