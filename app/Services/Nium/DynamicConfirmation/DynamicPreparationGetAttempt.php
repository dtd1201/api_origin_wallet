<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Timeout capability for one exact GET. The transport rejects every POST. */
final class DynamicPreparationGetAttempt
{
    private bool $claimed = false;
    private bool $dispatched = false;

    public function __construct(private readonly string $operation, private readonly string $path,
        private readonly array $query, private readonly DynamicAcquisitionBudget $budget,
        private readonly \Closure $authorize)
    {
        DynamicPreparationGet::assertEndpoint($operation, $path, $query);
    }

    public function claim(string $service, string $method, string $path, array $query, ?string $operation): void
    {
        $this->budget->check();
        if ($this->claimed || $service !== 'nium' || $method !== 'GET' || $operation !== $this->operation
            || $path !== $this->path || $query !== $this->query) {
            throw new DynamicEvidenceFailure('integrity', 'dynamic_eligibility_scope_changed');
        }
        $this->claimed = true;
    }

    public function beforeSending(\Illuminate\Http\Client\Request $request): void
    {
        ($this->authorize)();
        $url = DynamicPayoutEnvironment::configured()->origin.$this->path
            .($this->query === [] ? '' : '?'.http_build_query($this->query, '', '&', PHP_QUERY_RFC3986));
        if (! $this->claimed || $this->dispatched || $request->method() !== 'GET' || $request->url() !== $url
            || $request->toPsrRequest()->getHeader('x-api-key') !== [config('services.nium.auth.header_value')]) {
            throw new DynamicEvidenceFailure('integrity', 'dynamic_eligibility_scope_changed');
        }
        $this->dispatched = true;
    }

    public function timeoutSeconds(): float
    {
        $this->budget->check();
        $configured = (float) config('services.nium.timeout', 30);
        if ($configured <= 0) throw new DynamicEvidenceFailure('integrity', 'dynamic_eligibility_scope_changed');
        return min($configured, $this->budget->remainingMs() / 1000);
    }
}
