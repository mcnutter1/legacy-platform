<?php

use App\Http\Controllers\Api\AccessController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\AssetSpecsController;
use App\Http\Controllers\Api\AssetValueController;
use App\Http\Controllers\Api\MediaController;
use App\Http\Controllers\Api\EarningsController;
use App\Http\Controllers\Api\FamilyController;
use App\Http\Controllers\Api\InboxController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\PlanningController;
use App\Http\Controllers\Api\PropertyController;
use App\Http\Controllers\Api\ResourceController;
use App\Http\Controllers\Api\RiskController;
use App\Http\Controllers\Api\TaxController;
use App\Http\Controllers\Api\VaultController;
use App\Http\Controllers\Api\WealthController;
use App\Http\Controllers\Api\WorkflowController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\McpController;
use App\Http\Controllers\OAuthController;
use App\Http\Controllers\PublicController;
use Illuminate\Support\Facades\Route;

$ulid = '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}';

// ---------------- Health, auth and public token routes ----------------
Route::get('/health', [PublicController::class, 'health']);

Route::middleware('throttle:auth')->group(function () {
    Route::get('/auth/login', [AuthController::class, 'login']);
    Route::get('/auth/callback', [AuthController::class, 'callback']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/dev-login', [AuthController::class, 'devForm']);
    Route::post('/auth/dev-login', [AuthController::class, 'devLogin']);
    Route::get('/invite/{token}', [AuthController::class, 'invite'])->where('token', '[A-Za-z0-9]{48}');
});

Route::middleware('throttle:public')->group(function () {
    Route::get('/x/{token}', [PublicController::class, 'export'])->where('token', '[A-Za-z0-9]{48}');
    Route::post('/x/{token}', [PublicController::class, 'exportVerify'])->where('token', '[A-Za-z0-9]{48}');
});
Route::get('/d/{token}', [PublicController::class, 'download'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:api');

// ---------------- OAuth (MCP delegation) and MCP ----------------
Route::get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
Route::get('/.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);
Route::middleware('throttle:oauth')->group(function () {
    Route::post('/oauth/register', [OAuthController::class, 'register']);
    Route::post('/oauth/token', [OAuthController::class, 'token']);
    Route::post('/oauth/revoke', [OAuthController::class, 'revoke']);
});
Route::middleware('central')->group(function () {
    Route::get('/oauth/authorize', [OAuthController::class, 'authorize']);
    Route::post('/oauth/authorize', [OAuthController::class, 'approve']);
    Route::get('/u/{token}', [IntakeController::class, 'show'])->where('token', '[A-Za-z0-9]{40}');
    Route::post('/u/{token}', [IntakeController::class, 'store'])->where('token', '[A-Za-z0-9]{40}');
});
Route::post('/mcp', [McpController::class, 'handle'])->middleware('throttle:mcp');
Route::get('/mcp', [McpController::class, 'stream']);

// ---------------- JSON API (session principals) ----------------
Route::prefix('api/v1')->middleware(['central', 'throttle:api', 'idempotent'])->group(function () use ($ulid) {
    Route::get('/me', [MeController::class, 'me']);
    Route::get('/meta', [MeController::class, 'meta']);
    Route::post('/workspaces', [MeController::class, 'createWorkspace']);
    Route::post('/stepup/enroll', [MeController::class, 'stepupEnroll']);
    Route::post('/stepup/verify', [MeController::class, 'stepupConfirm']);

    Route::prefix('workspaces/{workspace}')->where(['workspace' => $ulid])->middleware('workspace')->group(function () use ($ulid) {
        // Generic resources
        Route::get('/r/{type}', [ResourceController::class, 'index'])->where('type', '[a-z_]+');
        Route::get('/r/{type}/count', [ResourceController::class, 'count'])->where('type', '[a-z_]+');
        Route::post('/r/{type}', [ResourceController::class, 'store'])->where('type', '[a-z_]+');
        Route::get('/r/{type}/{id}', [ResourceController::class, 'show'])->where(['type' => '[a-z_]+', 'id' => $ulid]);
        Route::patch('/r/{type}/{id}', [ResourceController::class, 'update'])->where(['type' => '[a-z_]+', 'id' => $ulid]);
        Route::delete('/r/{type}/{id}', [ResourceController::class, 'destroy'])->where(['type' => '[a-z_]+', 'id' => $ulid]);

        // Access & governance of access
        Route::get('/access', [AccessController::class, 'overview']);
        Route::post('/access/invitations', [AccessController::class, 'invite']);
        Route::post('/access/members/{membership}/status', [AccessController::class, 'setStatus']);
        Route::post('/access/members/{membership}/role', [AccessController::class, 'setRole']);
        Route::post('/access/members/{membership}/person', [AccessController::class, 'linkPerson']);
        Route::post('/access/scopes', [AccessController::class, 'createScope']);
        Route::post('/access/scopes/{scope}/stewards', [AccessController::class, 'addSteward']);
        Route::post('/access/grants', [AccessController::class, 'grant']);
        Route::post('/access/grants/{grant}/approve', [AccessController::class, 'approveGrant']);
        Route::post('/access/grants/{grant}/revoke', [AccessController::class, 'revokeGrant']);
        Route::get('/access/audit', [AccessController::class, 'audit']);
        Route::get('/access/consents', [AccessController::class, 'consents']);
        Route::post('/access/consents', [AccessController::class, 'grantConsent']);
        Route::post('/access/consents/{consent}/revoke', [AccessController::class, 'revokeConsent']);
        Route::get('/access/sessions', [AccessController::class, 'sessions']);
        Route::post('/access/sessions/revoke-others', [AccessController::class, 'revokeOtherSessions']);
        Route::get('/access/connected-apps', [AccessController::class, 'oauthClients']);
        Route::post('/access/connected-apps/{client}/revoke', [AccessController::class, 'revokeOauthClient']);

        // Home, wealth, portfolio, equity, ledger
        Route::get('/home', [WealthController::class, 'home']);
        Route::get('/action-items', [WealthController::class, 'actionItems']);
        Route::post('/action-items/snooze', [WealthController::class, 'snoozeActionItem']);
        Route::post('/action-items/unsnooze', [WealthController::class, 'unsnoozeActionItem']);
        Route::get('/net-worth', [WealthController::class, 'netWorth']);
        Route::get('/holdings/{type}', [WealthController::class, 'holdings'])->where('type', 'property|asset|liability');
        Route::get('/net-worth/history', [WealthController::class, 'netWorthHistory']);
        Route::get('/market/futures', [WealthController::class, 'futures']);
        Route::get('/market/quotes', [WealthController::class, 'quotes']);
        Route::get('/market/history', [WealthController::class, 'marketHistory']);
        Route::get('/market/news', [WealthController::class, 'marketNews']);
        Route::get('/family', [FamilyController::class, 'overview']);
        Route::post('/family/relatives', [FamilyController::class, 'addRelative']);
        Route::get('/family/contacts', [FamilyController::class, 'contacts']);
        Route::get('/family/people/{person}', [FamilyController::class, 'person'])->where('person', $ulid);
        Route::get('/family/entities/{entity}', [FamilyController::class, 'entity'])->where('entity', $ulid);
        Route::get('/family/entities/{entity}/filing-rules', [\App\Http\Controllers\Api\FilingController::class, 'rules'])->where('entity', $ulid);
        Route::post('/family/entities/{entity}/filings/sync', [\App\Http\Controllers\Api\FilingController::class, 'sync'])->where('entity', $ulid);
        Route::post('/filings/{filing}/check-inbox', [\App\Http\Controllers\Api\FilingController::class, 'checkInbox'])->where('filing', $ulid);
        Route::get('/filings/{filing}/packet', [\App\Http\Controllers\Api\FilingController::class, 'packet'])->where('filing', $ulid);
        Route::get('/print/filing/{filing}', [\App\Http\Controllers\Api\FilingController::class, 'worksheet'])->where('filing', $ulid);
        Route::get('/employment', [WealthController::class, 'employment']);
        Route::get('/employment/{employment}', [WealthController::class, 'employmentDetail'])->where('employment', $ulid);
        Route::post('/ownership/assign', [WealthController::class, 'assignOwnership']);
        Route::get('/ownership/items', [WealthController::class, 'ownershipItems']);
        Route::get('/portfolio', [WealthController::class, 'portfolio']);
        Route::get('/portfolio/dividends', [WealthController::class, 'dividends']);
        Route::get('/portfolio/securities/{key}', [WealthController::class, 'security'])->where('key', '[A-Za-z0-9.\-^=]{1,32}');
        Route::get('/portfolio/securities/{key}/chart', [WealthController::class, 'securityChart'])->where('key', '[A-Za-z0-9.\-^=]{1,32}');
        Route::get('/portfolio/securities/{key}/outlook', [WealthController::class, 'securityOutlook'])->where('key', '[A-Za-z0-9.\-^=]{1,32}');
        Route::get('/portfolio/dips', [WealthController::class, 'dips']);
        Route::get('/accounts/overview', [WealthController::class, 'accountsOverview']);
        Route::get('/portfolio/performance/{account}', [WealthController::class, 'performance']);
        Route::get('/ownership/validation', [WealthController::class, 'ownershipValidation']);
        Route::get('/search', [WealthController::class, 'search']);
        Route::get('/links', [WealthController::class, 'links']);
        Route::post('/links', [WealthController::class, 'createLink']);
        Route::post('/equity/grants/{grant}/tranches', [WealthController::class, 'tranches']);
        Route::post('/equity/grants/{grant}/events', [WealthController::class, 'equityEvent']);
        Route::post('/equity/reconcile', [WealthController::class, 'equityReconcile']);
        Route::post('/equity/model', [WealthController::class, 'equityModel']);
        Route::post('/year-close', [WealthController::class, 'yearClose']);
        Route::post('/year-close/{snapshot}/close', [WealthController::class, 'closeYear']);
        Route::post('/year-close/{snapshot}/reopen', [WealthController::class, 'reopenYear']);
        Route::post('/ledger/periods/close', [WealthController::class, 'closePeriod']);
        Route::post('/ledger/periods/{close}/reopen', [WealthController::class, 'reopenPeriod']);

        // Real property records, secured loans, valuation review
        Route::post('/real-estate/lookup', [PropertyController::class, 'lookup']);
        Route::post('/properties/{property}/public-records', [PropertyController::class, 'applyPublicRecords']);
        Route::get('/collateral/{type}/{id}', [PropertyController::class, 'financing'])->where(['type' => 'property|asset', 'id' => $ulid]);
        Route::post('/properties/{property}/county-records', [PropertyController::class, 'countyRecords'])->where('property', $ulid);
        Route::get('/properties/{property}/comps', [PropertyController::class, 'comps'])->where('property', $ulid);
        Route::post('/property-scenarios', [PropertyController::class, 'createScenario']);
        Route::post('/property-scenarios/{scenario}/public-records', [PropertyController::class, 'scenarioRecords'])->where('scenario', $ulid);
        Route::get('/property-scenarios/{scenario}/comps', [PropertyController::class, 'scenarioComps'])->where('scenario', $ulid);
        Route::post('/property-scenarios/{scenario}/purchase', [PropertyController::class, 'purchaseScenario'])->where('scenario', $ulid);
        Route::post('/estimates/{type}/{id}', [PropertyController::class, 'recordEstimate'])->where(['type' => 'property|asset', 'id' => $ulid]);
        Route::post('/valuations/{valuation}/decision', [PropertyController::class, 'decideValuation']);
        Route::post('/property-tax-installments/{installment}/pay', [PropertyController::class, 'payTaxInstallment'])->where('installment', $ulid);
        Route::post('/properties/{property}/tax-installments', [PropertyController::class, 'projectTaxes'])->where('property', $ulid);
        Route::get('/properties/{property}/depreciation', [PropertyController::class, 'depreciation'])->where('property', $ulid);
        Route::get('/properties/{property}/basis', [PropertyController::class, 'basis'])->where('property', $ulid);
        Route::get('/properties/{property}/systems', [PropertyController::class, 'systems'])->where('property', $ulid);
        Route::post('/properties/{property}/tax-portal/sync', [PropertyController::class, 'syncTaxPortal'])->where('property', $ulid);
        Route::get('/properties/{property}/tax-payments', [PropertyController::class, 'taxPayments'])->where('property', $ulid);
        Route::get('/properties/{property}/rental-use', [PropertyController::class, 'rentalUse'])->where('property', $ulid);
        Route::get('/title/{type}/{id}', [PropertyController::class, 'title'])->where(['type' => 'property|asset|account|liability', 'id' => $ulid]);
        Route::put('/title/{type}/{id}', [PropertyController::class, 'setTitle'])->where(['type' => 'property|asset|account|liability', 'id' => $ulid]);

        // Vault, extraction, payroll, imports
        Route::get('/inbox/addresses', [InboxController::class, 'addresses']);
        Route::patch('/inbox/addresses/{address}', [InboxController::class, 'updateAddress'])->where('address', $ulid);
        Route::get('/inbox/messages', [InboxController::class, 'index']);
        Route::get('/inbox/messages/{message}', [InboxController::class, 'show'])->where('message', $ulid);
        Route::post('/inbox/messages/{message}/file', [InboxController::class, 'file'])->where('message', $ulid);
        Route::post('/inbox/messages/{message}/dismiss', [InboxController::class, 'dismiss'])->where('message', $ulid);
        Route::post('/inbox/messages/{message}/release', [InboxController::class, 'release'])->where('message', $ulid);
        Route::post('/inbox/attachments/{attachment}/discard', [InboxController::class, 'discard'])->where('attachment', $ulid);
        Route::post('/vault/documents', [VaultController::class, 'upload']);
        Route::get('/vault/linked', [VaultController::class, 'linked']);
        Route::get('/vault/documents/{document}/versions', [VaultController::class, 'versions']);
        Route::get('/vault/documents/{document}/thumbnail', [VaultController::class, 'thumbnail'])->where('document', $ulid);
        Route::get('/assets/{asset}/specs', [AssetSpecsController::class, 'show'])->where('asset', $ulid);
        Route::put('/assets/{asset}/specs', [AssetSpecsController::class, 'update'])->where('asset', $ulid);
        Route::post('/assets/{asset}/decode-vin', [AssetSpecsController::class, 'decodeVin'])->where('asset', $ulid);
        Route::post('/assets/{asset}/catalog', [AssetSpecsController::class, 'catalog'])->where('asset', $ulid);
        Route::get('/assets/{asset}/value', [AssetValueController::class, 'show'])->where('asset', $ulid);
        Route::get('/value-equity/{type}/{id}', [AssetValueController::class, 'equity'])->where(['type' => 'property|asset', 'id' => $ulid]);
        Route::put('/properties/{property}/value-rate', [AssetValueController::class, 'propertyRate'])->where('property', $ulid);
        Route::post('/assets/{asset}/revalue', [AssetValueController::class, 'revalue'])->where('asset', $ulid);
        Route::put('/assets/{asset}/value-rate', [AssetValueController::class, 'rate'])->where('asset', $ulid);
        Route::post('/assets/{asset}/valuations/{valuation}/accept', [AssetValueController::class, 'accept'])->where(['asset' => $ulid, 'valuation' => $ulid]);
        Route::get('/media/providers', [MediaController::class, 'providers']);
        Route::put('/media/providers/{provider}', [MediaController::class, 'saveProvider'])->where('provider', '[a-z_]+');
        Route::post('/media/refresh', [MediaController::class, 'refresh']);
        Route::get('/media/map/{type}', [MediaController::class, 'map'])->where('type', '[a-z_]+');
        Route::get('/media/streetview/{property}', [MediaController::class, 'streetView'])->where('property', $ulid);
        Route::get('/media/subjects/{type}/{id}', [MediaController::class, 'detail'])->where(['type' => '[a-z_]+', 'id' => $ulid]);
        Route::patch('/media/subjects/{type}/{id}', [MediaController::class, 'update'])->where(['type' => '[a-z_]+', 'id' => $ulid]);
        Route::post('/media/subjects/{type}/{id}/link', [MediaController::class, 'link'])->where(['type' => '[a-z_]+', 'id' => $ulid]);
        Route::post('/media/subjects/{type}/{id}/upload', [MediaController::class, 'upload'])->where(['type' => '[a-z_]+', 'id' => $ulid]);
        Route::get('/media/{media}', [MediaController::class, 'show'])->where('media', $ulid);
        Route::post('/vault/documents/{document}/download', [VaultController::class, 'download']);
        Route::post('/vault/documents/{document}/extract', [VaultController::class, 'extract']);
        Route::post('/vault/documents/{document}/release', [VaultController::class, 'releaseQuarantine']);
        Route::post('/vault/documents/{document}/legal-hold', [VaultController::class, 'legalHold']);
        Route::post('/vault/documents/{document}/purge', [VaultController::class, 'purge']);
        Route::post('/vault/extractions/{extraction}/approve-paystub', [VaultController::class, 'approvePaystub']);
        Route::get('/payroll/pending', [VaultController::class, 'pendingPaychecks']);
        Route::post('/vault/extractions/{extraction}/reject', [VaultController::class, 'rejectExtraction']);
        Route::post('/vault/extractions/{extraction}/attach-copy', [VaultController::class, 'attachExtractionCopy'])->where('extraction', $ulid);
        Route::post('/imports', [VaultController::class, 'importUpload']);
        Route::get('/imports/{batch}', [VaultController::class, 'importShow']);
        Route::get('/imports/{batch}/rows', [VaultController::class, 'importRows']);
        Route::post('/imports/{batch}/rows/{row}', [VaultController::class, 'importResolve']);
        Route::post('/imports/{batch}/commit', [VaultController::class, 'importCommit']);
        Route::post('/imports/{batch}/reverse', [VaultController::class, 'importReverse']);
        Route::post('/import-profiles/{profile}/approve', [VaultController::class, 'approveProfile']);

        // MCP data-source integrations, provenance and source conflicts
        Route::get('/integrations', [IntegrationController::class, 'index']);
        Route::post('/integrations', [IntegrationController::class, 'store']);
        Route::get('/integrations/{connection}', [IntegrationController::class, 'show'])->where('connection', $ulid);
        Route::patch('/integrations/{connection}', [IntegrationController::class, 'update'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/key', [IntegrationController::class, 'key'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/oauth/start', [IntegrationController::class, 'oauthStart'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/oauth/complete', [IntegrationController::class, 'oauthComplete'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/test', [IntegrationController::class, 'test'])->where('connection', $ulid);
        Route::put('/integrations/{connection}/tools', [IntegrationController::class, 'tools'])->where('connection', $ulid);
        Route::put('/integrations/{connection}/account-map', [IntegrationController::class, 'accountMap'])->where('connection', $ulid);
        Route::get('/earnings/overview', [EarningsController::class, 'overview']);
        Route::get('/earnings/changes', [EarningsController::class, 'changes']);
        Route::get('/earnings/history', [EarningsController::class, 'history']);
        Route::get('/earnings/business-and-rentals', [IntegrationController::class, 'businessAndRentals']);
        Route::get('/businesses/{entity}', [BusinessController::class, 'show'])->where('entity', $ulid);
        Route::get('/rentals/{property}', [BusinessController::class, 'rental'])->where('property', $ulid);
        Route::get('/backups', [BackupController::class, 'index']);
        Route::get('/backups/snapshots/{snapshot}/tree', [BackupController::class, 'tree']);
        Route::get('/backups/snapshots/{snapshot}/records', [BackupController::class, 'records']);
        Route::post('/backups/restore/many', [BackupController::class, 'restoreMany']);
        Route::post('/backups/restore/preview', [BackupController::class, 'preview']);
        Route::post('/backups/restore', [BackupController::class, 'restore']);
        Route::post('/integrations/{connection}/preview', [IntegrationController::class, 'preview'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/approve', [IntegrationController::class, 'approve'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/sync', [IntegrationController::class, 'sync'])->where('connection', $ulid);
        Route::post('/integrations/{connection}/disconnect', [IntegrationController::class, 'disconnect'])->where('connection', $ulid);
        Route::get('/accounts/{account}/sources', [IntegrationController::class, 'accountSources'])->where('account', $ulid);
        Route::post('/accounts/{account}/merge', [IntegrationController::class, 'merge'])->where('account', $ulid);
        Route::post('/accounts/{account}/visibility', [IntegrationController::class, 'visibility'])->where('account', $ulid);
        Route::post('/accounts/{account}/not-duplicate', [IntegrationController::class, 'notDuplicate'])->where('account', $ulid);
        Route::get('/account-duplicates', [IntegrationController::class, 'duplicates']);
        Route::post('/accounts/{account}/authority', [IntegrationController::class, 'authority'])->where('account', $ulid);
        Route::post('/accounts/{account}/source-role', [IntegrationController::class, 'sourceRole'])->where('account', $ulid);
        Route::post('/source-conflicts/{conflict}/resolve', [IntegrationController::class, 'resolveConflict'])->where('conflict', $ulid);

        // Tax
        Route::post('/tax/units/{unit}/runs', [TaxController::class, 'run']);
        Route::put('/tax/units/{unit}/deduction-election', [TaxController::class, 'deductionElection']);
        Route::post('/tax/units/{unit}/strategies', [TaxController::class, 'strategies']);
        Route::get('/tax/units/{unit}/estimates', [TaxController::class, 'estimates']);
        Route::post('/tax/units/{unit}/estimates', [TaxController::class, 'estimates']);
        Route::get('/tax/runs/compare', [TaxController::class, 'compare']);
        Route::get('/tax/runs/{run}', [TaxController::class, 'show']);
        Route::get('/tax/runs/{run}/trace', [TaxController::class, 'trace']);
        Route::post('/tax/runs/{run}/review', [TaxController::class, 'review']);
        Route::post('/tax/runs/{run}/reconcile', [TaxController::class, 'reconcile']);
        Route::post('/tax/strategies/{strategy}/decision', [TaxController::class, 'decideStrategy']);
        Route::get('/tax/deductions', [TaxController::class, 'deductions']);
        Route::get('/tax/donations', [TaxController::class, 'donations']);
        Route::post('/tax/donations', [TaxController::class, 'saveDonation']);
        Route::put('/tax/donations/{donation}', [TaxController::class, 'saveDonation'])->where('donation', $ulid);
        Route::post('/tax/donations/{donation}/remove', [TaxController::class, 'removeDonation'])->where('donation', $ulid);
        Route::put('/tax/deductions/category-map', [TaxController::class, 'saveDeductionMap']);
        Route::put('/tax/income/qualified-share', [TaxController::class, 'saveQualifiedShare']);
        Route::post('/tax/deductions/items/{item}', [TaxController::class, 'updateDeductionItem'])->where('item', $ulid);
        Route::post('/tax/deductions/items', [TaxController::class, 'createDeductionItem']);
        Route::post('/tax/deductions/items/{item}/remove', [TaxController::class, 'removeDeductionItem'])->where('item', $ulid);
        Route::post('/tax/documents/{document}/approve', [TaxController::class, 'approveDocument']);
        Route::get('/tax/packs', [TaxController::class, 'packs']);
        Route::post('/tax/packs/{pack}/approve', [TaxController::class, 'approvePack']);

        // Planning & debt
        Route::post('/planning/scenarios/{scenario}/runs', [PlanningController::class, 'run']);
        Route::post('/planning/scenarios/{scenario}/branch', [PlanningController::class, 'branch']);
        Route::get('/planning/compare', [PlanningController::class, 'compare']);
        Route::get('/planning/runs/{run}', [PlanningController::class, 'show']);
        Route::get('/planning/spending-baseline', [PlanningController::class, 'spendingBaseline']);
        Route::get('/planning/retirement', [PlanningController::class, 'retirement']);
        Route::get('/planning/forecast/seed', [PlanningController::class, 'forecastSeed']);
        Route::post('/planning/retirement/setup', [PlanningController::class, 'setup']);
        Route::post('/planning/social-security/estimate', [PlanningController::class, 'socialSecurityEstimate']);
        Route::get('/debts/interest', [PlanningController::class, 'debtInterest']);
        Route::get('/debts/payments', [PlanningController::class, 'debtPayments']);
        Route::get('/debts/{liability}', [PlanningController::class, 'debtDetail'])->where('liability', $ulid);
        Route::post('/debts/compare', [PlanningController::class, 'debtCompare']);
        Route::post('/debts/{liability}/amortize', [PlanningController::class, 'amortize']);

        // Estate, insurance, governance
        Route::post('/estate/scenarios/{scenario}/runs', [RiskController::class, 'estateRun']);
        Route::get('/estate/runs/{run}', [RiskController::class, 'estateRunShow']);
        Route::get('/estate/outlook', [RiskController::class, 'estateOutlook']);
        Route::post('/estate/quick-setup', [RiskController::class, 'estateQuickSetup']);
        Route::get('/insurance/analysis', [RiskController::class, 'insuranceAnalysis']);
        Route::get('/insurance/matrix', [RiskController::class, 'insuranceMatrix']);
        Route::post('/key-documents/{type}/{id}/renew', [\App\Http\Controllers\Api\KeyDocumentController::class, 'renew'])->whereIn('type', ['person_documents', 'asset_documents', 'property_documents']);
        Route::post('/insurance/recommendations/exclude', [RiskController::class, 'excludeRecommendation']);
        Route::get('/insurance/schedule', [RiskController::class, 'insuranceSchedule']);
        Route::get('/insurance/policies/{policy}', [RiskController::class, 'insurancePolicy'])->where('policy', $ulid);
        Route::get('/insurance/claims/{claim}', [RiskController::class, 'insuranceClaim'])->where('claim', $ulid);
        Route::get('/insurance/policies/{policy}/protection', [RiskController::class, 'policyProtection'])->where('policy', $ulid);
        Route::get('/insurance/coverage/{type}/{id}', [RiskController::class, 'coverageFor'])->where(['type' => 'property|asset|entity', 'id' => $ulid]);
        Route::post('/insurance/policies/{policy}/covers', [RiskController::class, 'linkCoverage'])->where('policy', $ulid);
        Route::post('/insurance/policies/{policy}/covers/remove', [RiskController::class, 'unlinkCoverage'])->where('policy', $ulid);
        Route::post('/insurance/loss-summary', [RiskController::class, 'lossSummary']);
        Route::get('/insurance/cases/{case}/compare', [RiskController::class, 'compareQuotes']);
        Route::get('/governance/prompts', [RiskController::class, 'prompts']);
        Route::get('/governance/break-glass', [RiskController::class, 'breakGlassList']);
        Route::post('/governance/binders/{binder}/break-glass', [RiskController::class, 'breakGlassRequest']);
        Route::post('/governance/break-glass/{request}/approve', [RiskController::class, 'breakGlassApprove']);
        Route::post('/governance/break-glass/{request}/deny', [RiskController::class, 'breakGlassDeny']);

        // Reports, exports, review, jobs, notifications, operations
        Route::post('/reports', [WorkflowController::class, 'createReport']);
        Route::post('/reports/{manifest}/download', [WorkflowController::class, 'reportDownload']);
        Route::post('/reports/{manifest}/exports', [WorkflowController::class, 'createExport']);
        Route::get('/print/{subject}/{id}', [WorkflowController::class, 'printRecord'])->where(['subject' => 'property|asset|business|employment|policy|claim', 'id' => $ulid]);
        Route::get('/exports', [WorkflowController::class, 'exports']);
        Route::post('/exports/{grant}/send', [WorkflowController::class, 'sendExport']);
        Route::post('/exports/{grant}/revoke', [WorkflowController::class, 'revokeExport']);
        Route::post('/review/{item}/resolve', [WorkflowController::class, 'resolveReview']);
        Route::post('/review/{item}/apply', [WorkflowController::class, 'applyReview']);
        Route::get('/jobs', [WorkflowController::class, 'jobs']);
        Route::get('/jobs/{job}', [WorkflowController::class, 'job']);
        Route::post('/jobs/{job}/cancel', [WorkflowController::class, 'cancelJob']);
        Route::post('/jobs/{job}/retry', [WorkflowController::class, 'retryJob']);
        Route::get('/schedules', [ScheduleController::class, 'index']);
        Route::get('/schedules/runs/{job}', [ScheduleController::class, 'job'])->where('job', $ulid);
        Route::patch('/schedules/tax-portals/{property}', [ScheduleController::class, 'updateTaxPortal'])->where('property', $ulid);
        Route::post('/schedules/tax-portals/{property}/run', [ScheduleController::class, 'runTaxPortal'])->where('property', $ulid);
        Route::get('/notifications', [WorkflowController::class, 'notifications']);
        Route::post('/notifications/{notification}', [WorkflowController::class, 'markNotification']);
        Route::get('/notification-preferences', [WorkflowController::class, 'preferences']);
        Route::put('/notification-preferences', [WorkflowController::class, 'preferences']);
        Route::post('/deliveries/{delivery}/resend', [WorkflowController::class, 'resendDelivery']);
        Route::get('/operations', [WorkflowController::class, 'operations']);
    });

    Route::any('/{any}', fn () => response()->json(['error' => ['code' => 'not_found', 'message' => 'Not found.']], 404))->where('any', '.*');
});

// ---------------- Authenticated browser shell (React) ----------------
Route::get('/{any?}', [PublicController::class, 'shell'])->where('any', '^(?!api/|mcp|oauth/|auth/|health|build/|srvmgr/|upload/|\.well-known/).*$')->middleware('central');
