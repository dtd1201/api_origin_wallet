<?php

namespace App\Jobs\Nium;

use App\Models\WebhookEvent;
use App\Services\Nium\NiumHkSubmitKycService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class SubmitNiumHkEntityKycJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 86400;

    public function __construct(public readonly int $webhookEventId) {}

    public function uniqueId(): string
    {
        return (string) $this->webhookEventId;
    }

    public function handle(NiumHkSubmitKycService $service): void
    {
        $event = WebhookEvent::query()->findOrFail($this->webhookEventId);
        if ($event->event_type === 'CUSTOMER_STATUS_WEBHOOK') {
            $service->submitAwaitingKyc($event);
            app(\App\Services\Nium\NiumHkApprovedKycWorkflow::class)->continueAfterWebhook($event);
            return;
        }
        if (data_get($event->payload, 'entityType') === 'applicant') {
            $account = \App\Models\UserProviderAccount::query()->where('provider_id', $event->provider_id)
                ->where('external_customer_id', data_get($event->payload, 'customerHashId', $event->external_resource_id))->first();
            if ($account !== null && app(\App\Services\Nium\NiumHkApprovedKycMethod::class)->forUser((int) $account->user_id, (int) $account->provider_id) === 'manual_kyc') {
                app(\App\Services\Nium\NiumHkApprovedKycWorkflow::class)->continueAfterWebhook($event);
                return;
            }
        }
        $service->submit($event);
    }
}
