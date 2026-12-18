<?php

namespace App\Services\Integrations;

use App\Services\Wallet\Concurrency\OwnerFirst;
use App\Models\ApiRequestLog;
use App\Models\IntegrationProvider;
use App\Models\User;
use App\Services\Integrations\Contracts\ProviderClient;
use App\Services\Nium\NiumApiExchangeEvidenceStore;
use App\Services\Nium\NiumEvidencePersistenceException;
use App\Services\Nium\NiumRemittanceDispatchHeldException;
use App\Services\Nium\NiumSafeValueProjector;
use App\Services\Nium\NiumProviderAccountStateService;
use App\Services\Nium\DynamicConfirmation\DynamicPayoutEnvironment;
use App\Services\Nium\DynamicConfirmation\ExactProviderJson;
use App\Support\SensitiveDataSanitizer;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ProviderHttpClient implements ProviderClient
{
    public function __construct(
        private readonly IntegrationProvider $provider,
        private readonly string $serviceConfigKey,
        private readonly array $headers = [],
        private readonly SensitiveDataSanitizer $sensitiveDataSanitizer = new SensitiveDataSanitizer,
        private readonly ?NiumSafeValueProjector $niumSafeValueProjector = null,
        private readonly array $operationalContext = [],
        private readonly ?NiumApiExchangeEvidenceStore $niumEvidenceStore = null,
        private readonly bool $persistRawExchange = true,
        private readonly bool $singleDispatchAssignment = false,
        private readonly bool $readOnlyVirtualAccountReconciliation = false,
        private readonly ?\Closure $beforeDispatch = null,
        private readonly ?\App\Services\Nium\DynamicConfirmation\DynamicPayoutWireClaim $dynamicPayoutClaim = null,
        private readonly ?\App\Domain\Nium\DynamicMultiCurrency\Financial\PayoutQuoteRequest $dynamicReferenceQuote = null,
        private readonly ?\App\Services\Nium\DynamicConfirmation\DynamicProductionAdmission $dynamicProductionAdmission = null,
        private readonly ?\App\Services\Nium\DynamicConfirmation\DynamicPreparationGetAttempt $preparationAttempt = null,
    ) {}

    public function get(string $path, array $query = [], ?User $user = null, ?int $relatedTransferId = null): Response
    {
        return $this->send('GET', $path, $query, $user, $relatedTransferId);
    }

    public function post(string $path, array $payload, ?User $user = null, ?int $relatedTransferId = null): Response
    {
        return $this->send('POST', $path, $payload, $user, $relatedTransferId);
    }

    public function put(string $path, array $payload, ?User $user = null, ?int $relatedTransferId = null): Response
    {
        return $this->send('PUT', $path, $payload, $user, $relatedTransferId);
    }

    /** Dedicated non-financial quote path; the durable remittance claim guard stays separate. */
    public function postExactDynamicReferenceQuote(string $path, User $user): Response
    {
        if ($this->serviceConfigKey !== 'nium' || $this->dynamicReferenceQuote === null || $this->dynamicPayoutClaim !== null) {
            throw new RuntimeException('dynamic_quote_transport_binding_changed');
        }
        $json = $this->dynamicReferenceQuote->json();
        // Shape/fence input only. No decoded numeric value is used for the wire.
        $payload = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        return $this->send('POST', $path, $payload, $user, null, $json);
    }

    public function postExactJson(string $path, string $json, User $user): Response
    {
        if ($this->dynamicPayoutClaim === null || $this->serviceConfigKey !== 'nium') {
            throw new RuntimeException('Exact payout transport requires a durable dynamic claim.');
        }
        $payload = json_decode($json, true, 64, JSON_THROW_ON_ERROR); // Shape/fence only; wire uses original bytes.

        return $this->send('POST', $path, $payload, $user, null, $json);
    }

    public function patch(string $path, array $payload, ?User $user = null, ?int $relatedTransferId = null): Response
    {
        return $this->send('PATCH', $path, $payload, $user, $relatedTransferId);
    }

    public function delete(string $path, array $payload = [], ?User $user = null, ?int $relatedTransferId = null): Response
    {
        return $this->send('DELETE', $path, $payload, $user, $relatedTransferId);
    }

    private function baseRequest(): PendingRequest
    {
        return Http::timeout((int) config("services.{$this->serviceConfigKey}.timeout", 30))
            ->acceptJson()
            ->withHeaders($this->resolveHeaders());
    }

    private function buildUrl(string $path): string
    {
        if (preg_match('/^https?:\/\//i', $path) === 1) {
            return $path;
        }

        $baseUrl = rtrim((string) config("services.{$this->serviceConfigKey}.base_url"), '/');

        return $baseUrl.'/'.ltrim($path, '/');
    }

    /** A typed Dynamic reference quote cannot grant legacy locking or remittance authority. */
    private function assertDynamicReferenceQuote(string $method, string $url, string $json,
        ?User $user, ?int $relatedTransferId): void
    {
        OwnerFirst::outside();
        $quote = $this->dynamicReferenceQuote;
        $client = (string) config('services.nium.client_id');
        $environment = DynamicPayoutEnvironment::configured();
        if ($environment->identity === 'production') {
            if ($this->dynamicProductionAdmission === null || $quote === null || $user === null) {
                throw new RuntimeException('dynamic_live_admission_denied');
            }
            $this->dynamicProductionAdmission->assertQuote($quote, $user);
        }
        $path = '/api/v1/client/'.urlencode($client).'/quotes';
        $environment->assertQuoteReferenceEndpoint($path, $client);
        if ($this->serviceConfigKey !== 'nium' || $method !== 'POST' || $url !== $environment->origin.$path
            || $user === null || $relatedTransferId !== null || $this->dynamicPayoutClaim !== null
            || ($this->operationalContext['operation'] ?? null) !== 'dynamic_payout_reference_quote'
            || $this->beforeDispatch === null || $quote === null || $quote->sourceCurrency !== 'USD'
            || config('nium_dynamic_quotes.quote_contract_enabled', false) !== true
            || ! (bool) config('services.nium.payout_fx_enabled', false)
            || ExactProviderJson::decode($json) !== ExactProviderJson::decode($quote->json())
            || app(NiumProviderAccountStateService::class)->assertEligible($user)->external_customer_id !== $quote->customer) {
            throw new RuntimeException('dynamic_quote_transport_binding_changed');
        }
    }

    private function send(
        string $method,
        string $path,
        array $payload,
        ?User $user,
        ?int $relatedTransferId,
        ?string $exactJson = null,
    ): Response {
        OwnerFirst::outside();
        if ($this->preparationAttempt !== null) {
            // A GET-only capability cannot enter a financial POST or share a wire claim.
            if ($this->beforeDispatch === null || $this->dynamicPayoutClaim !== null || $this->dynamicReferenceQuote !== null
                || $this->dynamicProductionAdmission !== null || $this->readOnlyVirtualAccountReconciliation || $exactJson !== null) {
                throw new RuntimeException('dynamic_eligibility_scope_changed');
            }
            $this->preparationAttempt->claim($this->serviceConfigKey, $method, $path, $payload,
                $this->operationalContext['operation'] ?? null);
        }
        $capturedRequestBody = null;
        $capturedRequestHeaders = [];
        $assignmentTarget = null;
        $sgdLease = null;
        $sgdQuote = false;
        if ($this->dynamicReferenceQuote !== null) {
            $this->assertDynamicReferenceQuote($method, $this->buildUrl($path),
                $exactJson ?? json_encode($payload, JSON_THROW_ON_ERROR), $user, $relatedTransferId);
        }
        if ($this->serviceConfigKey === 'nium') {
            $fence = app(\App\Services\Nium\NiumSgdAdmissionFence::class);
            $kind = $fence->wireKind($method, $path, $payload, $relatedTransferId);
            if ($kind === 'remittance' && $this->dynamicPayoutClaim === null) {
                throw new NiumRemittanceDispatchHeldException(\App\Services\Nium\NiumSgdAdmissionFence::DISPATCH_HOLD);
            }
            if ($kind === 'quote' && $this->dynamicReferenceQuote === null) {
                $sgdLease = $fence->acquire();
                $fence->assertQuoteRequest($method, $path, $payload, $relatedTransferId, $this->headers['x-request-id'] ?? null, $this->provider->id);
                $sgdQuote = true;
            }
        }
        if ($this->dynamicPayoutClaim !== null) {
            if ($this->serviceConfigKey !== 'nium' || $exactJson === null || DB::transactionLevel() !== 0
                || DB::connection()->getPdo()->inTransaction()) {
                throw new RuntimeException('Dynamic payout requires exact JSON outside a transaction.');
            }
            $this->dynamicPayoutClaim->authorize($method, $path, $exactJson, $this->headers, false);
        }
        if ($this->readOnlyVirtualAccountReconciliation
            && ($this->serviceConfigKey !== 'nium' || $method !== 'GET'
                || DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()
                || ! in_array(config('services.nium.auth.mode'), ['header', 'bearer_token', 'basic_auth', 'static_headers'], true))) {
            throw new RuntimeException('VA reconciliation requires read-only transport and authentication outside transactions.');
        }
        $request = $this->baseRequest();
        if ($this->serviceConfigKey === 'nium' && $method === 'POST'
            && in_array($this->operationalContext['operation'] ?? null, ['beneficiary_create', 'beneficiary_account_verification'], true)) {
            $request = $request->withoutRedirecting()->retry(1, 0);
        }
        if ($this->preparationAttempt !== null) {
            $timeout = $this->preparationAttempt->timeoutSeconds();
            $request = $request->timeout($timeout)->connectTimeout($timeout)->withoutRedirecting()->retry(1, 0);
        }
        if ($this->dynamicPayoutClaim !== null) {
            $request = $request->withoutRedirecting()->retry(1, 0)
                ->beforeSending(function (Request $outgoing): void {
                    $this->dynamicPayoutClaim->authorize($outgoing->method(), $outgoing->url(),
                        $outgoing->body(), $outgoing->headers(), true);
                });
        }
        if ($this->singleDispatchAssignment) {
            if ($this->serviceConfigKey !== 'nium' || $method !== 'POST'
                || ($this->operationalContext['operation'] ?? null) !== 'assign_payment_id'
                || DB::transactionLevel() !== 0 || DB::connection()->getPdo()->inTransaction()) {
                throw new RuntimeException('Single-dispatch assignment requires a committed authorization outside transactions.');
            }
            $request = $request->withoutRedirecting()->retry(1, 0);
        }
        if ($this->readOnlyVirtualAccountReconciliation) {
            // Authentication must not perform a token-acquisition POST; redirects cannot change target.
            $request = $request->withoutRedirecting()->retry(1, 0);
        }
        if ($this->beforeDispatch !== null && $this->preparationAttempt === null) {
            // Payout authorization is checked after authentication preparation,
            // immediately before transport. Never redirect or automatically retry it.
            $request = $request->withoutRedirecting()->retry(1, 0)
                ->beforeSending($this->beforeDispatch);
        }
        if ($this->preparationAttempt !== null) {
            // Only this typed GET path clamps options after its current authorization.
            // Defaults and financial POST single-dispatch callbacks are unchanged.
            $request = $request->withMiddleware(function (callable $handler): \Closure {
                return function (\Psr\Http\Message\RequestInterface $outgoing, array $options) use ($handler) {
                    $bound = (new Request($outgoing))->withData($options['laravel_data'] ?? []);
                    ($this->beforeDispatch)($bound);
                    $this->preparationAttempt->beforeSending($bound);
                    $timeout = $this->preparationAttempt->timeoutSeconds();
                    $options['timeout'] = $timeout;
                    $options['connect_timeout'] = $timeout;
                    $options['allow_redirects'] = false;
                    return $handler($outgoing, $options);
                };
            });
        }
        if ($this->dynamicReferenceQuote !== null) {
            $request = $request->withoutRedirecting()->retry(1, 0)
                ->beforeSending(function (Request $outgoing) use ($user, $relatedTransferId): void {
                    $this->assertDynamicReferenceQuote($outgoing->method(), $outgoing->url(),
                        $outgoing->body(), $user, $relatedTransferId);
                });
        }
        if ($sgdQuote) {
            $request = $request->withoutRedirecting()->retry(1, 0)
                ->beforeSending(function (Request $outgoing) use ($fence, $relatedTransferId): void {
                    $fence->assertOpen();
                    $fence->assertQuoteRequest($outgoing->method(), $outgoing->url(), $outgoing->data(),
                        $relatedTransferId, $this->headers['x-request-id'] ?? null, $this->provider->id);
                });
        }
        if ($this->serviceConfigKey === 'nium') {
            $request = $request->beforeSending(function (Request $outgoing) use (&$capturedRequestBody, &$capturedRequestHeaders, &$assignmentTarget): void {
                $capturedRequestBody = $outgoing->body();
                $capturedRequestHeaders = $outgoing->headers();
                if ($this->singleDispatchAssignment) {
                    $assignmentTarget = $outgoing->url();
                }
            });
        }
        // Registered last: callbacks may take short local claims, but must return after commit.
        $request = $request->beforeSending(static function (Request $outgoing): void {
            OwnerFirst::outside();
        });
        OwnerFirst::outside();
        $url = $this->buildUrl($path);
        $startedAt = microtime(true);
        $startedAtUtc = CarbonImmutable::now('UTC');

        try {
            $response = match ($method) {
                'GET' => $request->get($url, $payload),
                'POST' => $exactJson === null ? $request->asJson()->post($url, $payload)
                    : $request->withBody($exactJson, 'application/json')->send('POST', $url),
                'PUT' => $request->asJson()->put($url, $payload),
                'PATCH' => $request->asJson()->patch($url, $payload),
                'DELETE' => empty($payload) ? $request->delete($url) : $request->asJson()->delete($url, $payload),
                default => throw new \InvalidArgumentException("Unsupported HTTP method [{$method}]."),
            };
        } catch (ConnectionException $exception) {
            if ($this->serviceConfigKey === 'nium') {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->logNiumRequest(
                    $user,
                    $relatedTransferId,
                    $method,
                    $url,
                    $payload,
                    null,
                    [],
                    $durationMs,
                    $startedAtUtc,
                    CarbonImmutable::now('UTC'),
                    $this->connectionOutcome($exception),
                    $capturedRequestBody,
                    $capturedRequestHeaders,
                    assignmentTarget: $assignmentTarget,
                );
            }

            throw $exception;
        } catch (Throwable $exception) {
            if ($this->singleDispatchAssignment) {
                $this->logNiumRequest(
                    $user, $relatedTransferId, $method, $url, $payload, null, [],
                    (int) round((microtime(true) - $startedAt) * 1000), $startedAtUtc,
                    CarbonImmutable::now('UTC'), 'connection_failure', $capturedRequestBody,
                    $capturedRequestHeaders, assignmentTarget: $assignmentTarget,
                );
            }

            throw $exception;
        }

        $rawResponseBody = $this->serviceConfigKey === 'nium' ? $response->body() : null;
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $this->logRequest(
            $user,
            $relatedTransferId,
            $method,
            $url,
            $payload,
            $response,
            $durationMs,
            $startedAtUtc,
            CarbonImmutable::now('UTC'),
            $capturedRequestBody,
            $capturedRequestHeaders,
            $rawResponseBody,
            $assignmentTarget,
        );

        return $response;
    }

    private function resolveHeaders(): array
    {
        $customAuthorizationHeader = collect($this->headers)
            ->keys()
            ->contains(static fn ($header) => strtolower((string) $header) === 'authorization');

        return array_filter([
            ...($customAuthorizationHeader ? [] : $this->resolveAuthHeaders()),
            ...$this->headers,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    private function resolveAuthHeaders(): array
    {
        OwnerFirst::outside();
        $authConfig = (array) config("services.{$this->serviceConfigKey}.auth", []);
        $mode = strtolower((string) ($authConfig['mode'] ?? 'none'));

        return match ($mode) {
            '', 'none', 'static_headers' => [],
            'basic_auth' => $this->getBasicAuthHeaders($authConfig),
            'bearer_token' => filled($authConfig['token'] ?? null)
                ? ['Authorization' => 'Bearer '.$authConfig['token']]
                : [],
            'airwallex_access_token' => ['Authorization' => 'Bearer '.$this->getAirwallexAccessToken($authConfig)],
            'header' => filled($authConfig['header_name'] ?? null) && array_key_exists('header_value', $authConfig)
                ? [(string) $authConfig['header_name'] => $authConfig['header_value']]
                : [],
            'client_credentials' => ['Authorization' => 'Bearer '.$this->getClientCredentialsAccessToken($authConfig)],
            'unlimit_access_token' => ['Authorization' => 'Bearer '.$this->getUnlimitAccessToken($authConfig)],
            'pingpong_access_token' => ['Authorization' => $this->getPingPongAccessToken($authConfig)],
            default => throw new RuntimeException("Unsupported auth mode [{$mode}] for provider [{$this->serviceConfigKey}]."),
        };
    }

    private function getBasicAuthHeaders(array $authConfig): array
    {
        $username = (string) ($authConfig['username'] ?? '');
        $password = (string) ($authConfig['password'] ?? '');

        if ($username === '' || $password === '') {
            throw new RuntimeException("Basic auth credentials are not configured for provider [{$this->serviceConfigKey}].");
        }

        return [
            'Authorization' => 'Basic '.base64_encode($username.':'.$password),
        ];
    }

    private function getAirwallexAccessToken(array $authConfig): string
    {
        $cacheKey = (string) ($authConfig['cache_key'] ?? "provider_http_client:{$this->serviceConfigKey}:access_token");
        $cachedToken = Cache::get($cacheKey);

        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $clientId = (string) ($authConfig['client_id'] ?? '');
        $apiKey = (string) config("services.{$this->serviceConfigKey}.x_api_key", '');

        if ($clientId === '' || $apiKey === '') {
            throw new RuntimeException("Airwallex credentials are not configured for provider [{$this->serviceConfigKey}].");
        }

        $tokenEndpoint = (string) ($authConfig['token_endpoint'] ?? '/api/v1/authentication/login');
        $tokenUrl = (string) ($authConfig['token_url'] ?? '');
        $request = Http::timeout((int) config("services.{$this->serviceConfigKey}.timeout", 30))
            ->acceptJson()
            ->beforeSending(static function (Request $outgoing): void {
                OwnerFirst::outside();
            })
            ->asJson()
            ->withHeaders([
                'x-api-key' => $apiKey,
                'x-client-id' => $clientId,
            ]);

        foreach ((array) ($authConfig['headers'] ?? []) as $headerName => $headerValue) {
            $request = $request->withHeader((string) $headerName, $headerValue);
        }

        $payload = array_filter([
            'client_secret' => $authConfig['client_secret'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');

        $response = $request->post(
            $tokenUrl !== '' ? $this->buildUrl($tokenUrl) : $this->buildUrl($tokenEndpoint),
            $payload,
        );
        $responseData = $response->json() ?? [];
        $token = $responseData['token'] ?? $responseData['access_token'] ?? null;

        if (! $response->successful() || ! filled($token)) {
            throw new RuntimeException("Failed to obtain access token for provider [{$this->serviceConfigKey}].");
        }

        $expiresAt = $responseData['expires_at'] ?? null;
        $bufferSeconds = (int) ($authConfig['cache_buffer_seconds'] ?? 30);
        $ttl = 300;

        if (is_string($expiresAt) && $expiresAt !== '') {
            try {
                $ttl = max(60, now()->diffInSeconds(Carbon::parse($expiresAt), false) - $bufferSeconds);
            } catch (Throwable) {
                $ttl = 300;
            }
        }

        Cache::put($cacheKey, (string) $token, now()->addSeconds($ttl));

        return (string) $token;
    }

    private function getClientCredentialsAccessToken(array $authConfig): string
    {
        $cacheKey = (string) ($authConfig['cache_key'] ?? "provider_http_client:{$this->serviceConfigKey}:access_token");
        $cachedToken = Cache::get($cacheKey);

        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $clientId = (string) ($authConfig['client_id'] ?? '');
        $clientSecret = (string) ($authConfig['client_secret'] ?? '');

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException("Client credentials are not configured for provider [{$this->serviceConfigKey}].");
        }

        $tokenEndpoint = (string) ($authConfig['token_endpoint'] ?? '');
        $tokenUrl = (string) ($authConfig['token_url'] ?? '');
        $credentialsIn = strtolower((string) ($authConfig['credentials_in'] ?? 'body'));

        if ($tokenUrl === '' && $tokenEndpoint === '') {
            throw new RuntimeException("Token endpoint is not configured for provider [{$this->serviceConfigKey}].");
        }

        $request = Http::timeout((int) config("services.{$this->serviceConfigKey}.timeout", 30))
            ->acceptJson()
            ->beforeSending(static function (Request $outgoing): void {
                OwnerFirst::outside();
            })
            ->asForm();

        foreach ((array) ($authConfig['headers'] ?? []) as $headerName => $headerValue) {
            $request = $request->withHeader((string) $headerName, $headerValue);
        }

        $payload = array_filter([
            'grant_type' => (string) ($authConfig['grant_type'] ?? 'client_credentials'),
            'scope' => $authConfig['scope'] ?? null,
            'audience' => $authConfig['audience'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');

        if ($credentialsIn === 'basic') {
            $request = $request->withBasicAuth($clientId, $clientSecret);
        } else {
            $payload['client_id'] = $clientId;
            $payload['client_secret'] = $clientSecret;
        }

        $response = $request->post(
            $tokenUrl !== '' ? $this->buildUrl($tokenUrl) : $this->buildUrl($tokenEndpoint),
            $payload,
        );

        $responseData = $response->json() ?? [];

        if (! $response->successful() || ! filled($responseData['access_token'] ?? null)) {
            throw new RuntimeException("Failed to obtain access token for provider [{$this->serviceConfigKey}].");
        }

        $token = (string) $responseData['access_token'];
        $expiresIn = max(60, (int) ($responseData['expires_in'] ?? 300) - (int) ($authConfig['cache_buffer_seconds'] ?? 30));

        Cache::put($cacheKey, $token, now()->addSeconds($expiresIn));

        return $token;
    }

    private function getUnlimitAccessToken(array $authConfig): string
    {
        $cacheKey = (string) ($authConfig['cache_key'] ?? "provider_http_client:{$this->serviceConfigKey}:access_token");
        $cachedToken = Cache::get($cacheKey);

        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $terminalCode = (string) ($authConfig['terminal_code'] ?? '');
        $password = (string) ($authConfig['password'] ?? '');

        if ($terminalCode === '' || $password === '') {
            throw new RuntimeException("Unlimit terminal credentials are not configured for provider [{$this->serviceConfigKey}].");
        }

        $tokenEndpoint = (string) ($authConfig['token_endpoint'] ?? '/auth/token');
        $tokenUrl = (string) ($authConfig['token_url'] ?? '');

        $response = Http::timeout((int) config("services.{$this->serviceConfigKey}.timeout", 30))
            ->acceptJson()
            ->beforeSending(static function (Request $outgoing): void {
                OwnerFirst::outside();
            })
            ->asForm()
            ->post(
                $tokenUrl !== '' ? $this->buildUrl($tokenUrl) : $this->buildUrl($tokenEndpoint),
                [
                    'grant_type' => (string) ($authConfig['grant_type'] ?? 'password'),
                    'terminal_code' => $terminalCode,
                    'password' => $password,
                ],
            );

        $responseData = $response->json() ?? [];

        if (! $response->successful() || ! filled($responseData['access_token'] ?? null)) {
            throw new RuntimeException("Failed to obtain Unlimit access token for provider [{$this->serviceConfigKey}].");
        }

        $token = (string) $responseData['access_token'];
        $expiresIn = max(60, (int) ($responseData['expires_in'] ?? 300) - (int) ($authConfig['cache_buffer_seconds'] ?? 30));

        Cache::put($cacheKey, $token, now()->addSeconds($expiresIn));

        return $token;
    }

    private function getPingPongAccessToken(array $authConfig): string
    {
        $cacheKey = (string) ($authConfig['cache_key'] ?? "provider_http_client:{$this->serviceConfigKey}:access_token");
        $cachedToken = Cache::get($cacheKey);

        if (is_string($cachedToken) && $cachedToken !== '') {
            return $cachedToken;
        }

        $appId = (string) ($authConfig['app_id'] ?? '');
        $appSecret = (string) ($authConfig['app_secret'] ?? '');

        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException("PingPong credentials are not configured for provider [{$this->serviceConfigKey}].");
        }

        $tokenEndpoint = (string) ($authConfig['token_endpoint'] ?? '/v2/token/get');

        $response = Http::timeout((int) config("services.{$this->serviceConfigKey}.timeout", 30))
            ->acceptJson()
            ->beforeSending(static function (Request $outgoing): void {
                OwnerFirst::outside();
            })
            ->get($this->buildUrl($tokenEndpoint), [
                'app_id' => $appId,
                'app_secret' => $appSecret,
            ]);

        $responseData = $response->json() ?? [];

        if (! $response->successful() || ! filled($responseData['access_token'] ?? null)) {
            throw new RuntimeException("Failed to obtain PingPong access token for provider [{$this->serviceConfigKey}].");
        }

        $token = (string) $responseData['access_token'];
        $expiresIn = max(60, (int) ($responseData['expires_in'] ?? 7200) - (int) ($authConfig['cache_buffer_seconds'] ?? 300));

        Cache::put($cacheKey, $token, now()->addSeconds($expiresIn));

        return $token;
    }

    private function logRequest(
        ?User $user,
        ?int $relatedTransferId,
        string $method,
        string $url,
        array $payload,
        Response $response,
        int $durationMs,
        CarbonImmutable $startedAt,
        CarbonImmutable $finishedAt,
        ?string $capturedRequestBody,
        array $capturedRequestHeaders,
        ?string $rawResponseBody,
        ?string $assignmentTarget = null,
    ): void {
        if ($this->serviceConfigKey === 'nium') {
            [$responseBody, $malformedJson] = $this->decodedResponse($rawResponseBody ?? '');
            $this->logNiumRequest(
                $user,
                $relatedTransferId,
                $method,
                $url,
                $payload,
                $response,
                $responseBody,
                $durationMs,
                $startedAt,
                $finishedAt,
                $malformedJson ? 'malformed_response' : 'response_received',
                $capturedRequestBody,
                $capturedRequestHeaders,
                $rawResponseBody,
                $assignmentTarget,
            );

            return;
        }

        $responseBody = $response->json() ?? ['raw' => $response->body()];
        $responseData = is_array($responseBody) ? $responseBody : [];

        ApiRequestLog::create([
            'provider_id' => $this->provider->id,
            'user_id' => $user?->id,
            'related_transfer_id' => $relatedTransferId,
            'request_method' => $method,
            'request_url' => $this->sensitiveDataSanitizer->sanitize($url),
            'request_headers' => $this->sensitiveDataSanitizer->sanitize($this->resolveHeaders()),
            'request_body' => $this->sensitiveDataSanitizer->sanitize($payload),
            'response_status' => $response->status(),
            'response_headers' => $this->sensitiveDataSanitizer->sanitize(
                Arr::map($response->headers(), static fn ($value) => implode(', ', $value))
            ),
            'response_body' => $this->sensitiveDataSanitizer->sanitize($responseBody),
            'duration_ms' => $durationMs,
            'is_success' => $response->successful(),
        ]);
    }

    private function logNiumRequest(
        ?User $user,
        ?int $relatedTransferId,
        string $method,
        string $url,
        array $payload,
        ?Response $response,
        mixed $responseBody,
        int $durationMs,
        CarbonImmutable $startedAt,
        CarbonImmutable $finishedAt,
        string $transportOutcome,
        ?string $capturedRequestBody,
        array $capturedRequestHeaders,
        ?string $rawResponseBody = null,
        ?string $assignmentTarget = null,
    ): void {
        $requestId = collect($this->headers)
            ->first(fn ($value, $key) => strtolower((string) $key) === 'x-request-id');
        $responseData = is_array($responseBody) ? $responseBody : [];
        $projector = $this->niumSafeValueProjector
            ?? new NiumSafeValueProjector($this->sensitiveDataSanitizer);
        $operation = $projector->providerIdentifier($this->operationalContext['operation'] ?? $this->inferOperation($method, $url));
        $stagingTransferDiagnostics = app()->environment('staging') && $operation === 'transfer_money';
        $transferIdentifiers = $stagingTransferDiagnostics
            ? $projector->transferMoneyIdentifierDiagnostics($url)
            : [];
        $requestHeaders = $projector->apiRequestHeaders($requestId);
        $requestBody = $stagingTransferDiagnostics
            ? array_replace($projector->transferMoneyRequestBody($payload), $transferIdentifiers)
            : $projector->apiRequestBody($payload);
        $responseHeaders = $projector->apiResponseHeaders($response?->header('x-request-id'));
        $safeResponseBody = $projector->apiResponseBody($responseData, $response?->status());
        if ($stagingTransferDiagnostics) {
            $safeResponseBody = array_replace(
                $safeResponseBody,
                $projector->transferMoneyResponseBody($responseData),
                $transferIdentifiers,
            );
        }
        $safeResponseBody = array_filter([
            ...$safeResponseBody,
            'response_received' => $response !== null,
            'no_response_received' => $response === null,
            'external_outcome' => $response === null && $method !== 'GET' ? 'unknown_external_outcome' : null,
        ], static fn ($value): bool => $value !== null);
        $attributes = [
            'provider_id' => $this->provider->id,
            'user_id' => $user?->id,
            'related_transfer_id' => $relatedTransferId,
            'operation' => $operation,
            'client_hash_id' => $projector->clientHashId($this->operationalContext['client_hash_id'] ?? config('services.nium.client_id')),
            'external_reference' => $projector->providerIdentifier($this->operationalContext['external_reference'] ?? null),
            'request_method' => $method,
            'request_url' => $this->safeNiumUrl($url),
            'endpoint_path' => $this->safeNiumEndpointPath($url),
            'request_headers' => $requestHeaders,
            'request_body' => $requestBody,
            'response_status' => $projector->safeHttpStatus($response?->status()),
            'response_headers' => $responseHeaders,
            'response_body' => $safeResponseBody,
            'request_started_at' => $startedAt,
            'request_finished_at' => $finishedAt,
            'content_type' => $projector->contentType($response?->header('Content-Type')),
            'transport_outcome' => $transportOutcome,
            'duration_ms' => $durationMs,
            'is_success' => $response?->successful(),
        ];

        try {
            $persist = function () use (
                $attributes,
                $method,
                $url,
                $response,
                $capturedRequestBody,
                $capturedRequestHeaders,
                $rawResponseBody,
                $assignmentTarget,
            ): void {
                $log = ApiRequestLog::create($attributes);
                $store = $this->niumEvidenceStore ?? app(NiumApiExchangeEvidenceStore::class);
                $store->persist(
                    log: $log,
                    requestMethod: $method,
                    requestUrl: $this->safeNiumUrl($url),
                    requestContentType: $this->headerValue($capturedRequestHeaders, 'content-type'),
                    responseContentType: $response?->header('content-type'),
                    rawRequestBody: $this->persistRawExchange ? $capturedRequestBody : null,
                    rawResponseBody: $this->persistRawExchange ? $rawResponseBody : null,
                    requestHeaders: $capturedRequestHeaders,
                    responseHeaders: $response?->headers() ?? [],
                    responseReceived: $response !== null,
                    assignmentTarget: $assignmentTarget,
                );
            };
            $owners = array_values(array_filter([$attributes['user_id']]));
            $related = $attributes['related_transfer_id'] === null ? null
                : \App\Models\Transfer::query()->useWritePdo()->findOrFail($attributes['related_transfer_id']);
            if ($related !== null) $owners[] = $related->user_id;
            $persistBound = function () use ($persist, $related, $attributes): void {
                if ($related !== null) {
                    $locked = \App\Models\Transfer::query()->lockForUpdate()->findOrFail($related->id);
                    if ((string) $locked->user_id !== (string) $related->user_id
                        || (string) $locked->provider_id !== (string) $related->provider_id
                        || (string) $locked->provider_id !== (string) $attributes['provider_id']) {
                        throw new \App\Services\Wallet\Concurrency\OwnerBindingChanged('API evidence transfer binding changed.');
                    }
                }
                IntegrationProvider::query()->whereKey($attributes['provider_id'])->lock('for key share')->firstOrFail();
                $persist();
            };
            if ($owners === []) {
                DB::transaction($persistBound, 1);
            } else {
                OwnerFirst::users($owners, $persistBound, 3);
            }
        } catch (Throwable $exception) {
            throw new NiumEvidencePersistenceException([
                'client_hash_id' => $attributes['client_hash_id'],
                'operation' => $attributes['operation'],
                'endpoint' => $attributes['endpoint_path'],
                'external_reference' => $attributes['external_reference'],
                'x_request_id' => $requestHeaders['x-request-id'] ?? null,
                'request_started_at_utc' => $startedAt->toIso8601String(),
                'request_finished_at_utc' => $finishedAt->toIso8601String(),
                'http_status' => $attributes['response_status'],
                'transport_outcome' => 'persistence_failure',
            ], $exception);
        }
    }

    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $headerName => $values) {
            if (strtolower((string) $headerName) !== strtolower($name)) {
                continue;
            }

            $values = is_array($values) ? $values : [$values];

            return isset($values[0]) && is_scalar($values[0]) ? (string) $values[0] : null;
        }

        return null;
    }

    private function decodedResponse(string $body): array
    {
        if ($body === '') {
            return [[], false];
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

            return [is_array($decoded) ? $decoded : [], ! is_array($decoded)];
        } catch (\JsonException) {
            return [[], true];
        }
    }

    private function connectionOutcome(ConnectionException $exception): string
    {
        $message = strtolower($exception->getMessage());

        return str_contains($message, 'timed out') || str_contains($message, 'curl error 28')
            ? 'timeout_before_response'
            : 'connection_failure';
    }

    private function inferOperation(string $method, string $url): string
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return match (true) {
            $method === 'POST' && str_ends_with($path, '/customers') => 'customer_create',
            $method === 'POST' && str_ends_with($path, '/remittance') => 'transfer_money',
            $method === 'POST' && str_ends_with($path, '/paymentid') => 'assign_payment_id',
            $method === 'POST' && str_ends_with($path, '/beneficiaries') => 'beneficiary_create',
            default => strtolower($method).'_nium_api',
        };
    }

    private function safeNiumEndpointPath(string $url): string
    {
        $safeUrl = $this->safeNiumUrl($url);
        $path = (string) parse_url($safeUrl, PHP_URL_PATH);

        return $path !== '' ? $path : '/[REDACTED]';
    }

    private function safeNiumUrl(string $url): string
    {
        $fallback = 'https://configured-nium-host/[REDACTED]';
        $configuredParts = parse_url((string) config('services.nium.base_url'));

        if (! is_array($configuredParts)) {
            return $fallback;
        }

        $scheme = strtolower((string) ($configuredParts['scheme'] ?? ''));
        $host = strtolower((string) ($configuredParts['host'] ?? ''));
        $validHost = filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            || filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (! in_array($scheme, ['http', 'https'], true) || ! $validHost) {
            return $fallback;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return $fallback;
        }

        $segments = explode('/', (string) ($parts['path'] ?? '/'));
        $redactNext = false;

        foreach ($segments as $index => $segment) {
            $decoded = rawurldecode($segment);
            $normalized = strtolower($decoded);

            if (preg_match('/[[:cntrl:]]/', $decoded) === 1) {
                return $fallback;
            }

            if ($redactNext) {
                $segments[$index] = '[REDACTED]';
                $redactNext = false;

                continue;
            }

            if (in_array($normalized, ['client', 'clients', 'customer', 'customers', 'wallet', 'wallets'], true)) {
                $redactNext = true;

                continue;
            }

            if (in_array($normalized, ['api', 'v5'], true)) {
                continue;
            }

            if (
                preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $decoded) === 1
                || preg_match('/^[a-z0-9_-]{16,}$/i', $decoded) === 1
            ) {
                $segments[$index] = '[REDACTED]';
            }
        }

        $path = implode('/', $segments);
        $path = str_starts_with($path, '/') ? $path : '/'.$path;
        $candidate = $scheme.'://'.$host.($path !== '' ? $path : '/');

        if (strlen($candidate) > 512) {
            return $fallback;
        }

        $sanitized = $this->sensitiveDataSanitizer->sanitize($candidate);

        return is_string($sanitized) && $sanitized === $candidate
            ? $candidate
            : $fallback;
    }
}
