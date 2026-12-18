<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Nium\DynamicConfirmation\DynamicConfirmationAttemptService;
use Illuminate\Console\Command;
use Throwable;

/** OS/operator access only: deliberately has no HTTP adapter. Never executes a payout. */
final class ResolveDynamicConfirmationRecovery extends Command
{
    protected $signature = 'nium:resolve-dynamic-confirmation
        {owner : Authenticated customer owner ID from retained evidence}
        {--request-file= : Exact retained confirmation request JSON, without a browser wrapper}
        {--dry-run : Read-only eligibility report (also the default)}
        {--apply : Persist a permanent closure after rechecking under OwnerFirst}
        {--approval= : Explicit Technical Lead approval reference}
        {--operator-reference= : Non-personal operator audit reference}';
    protected $description = 'Audit and fence an uncommitted Dynamic V2 confirmation; no provider calls or payout';

    public function handle(DynamicConfirmationAttemptService $attempts): int
    {
        try {
            $id = (string) $this->argument('owner');
            if (! preg_match('/^[1-9][0-9]*$/D', $id) || (string) (int) $id !== $id
                || ($this->option('apply') && $this->option('dry-run'))) throw new \RuntimeException('dynamic_confirmation_command_arguments_invalid');
            $path = $this->option('request-file');
            if (! is_string($path) || ! is_file($path) || ! is_readable($path) || filesize($path) > 65536) {
                throw new \RuntimeException('dynamic_confirmation_retained_request_required');
            }
            $input = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($input)) throw new \RuntimeException('dynamic_confirmation_retained_request_required');
            $owner = User::query()->useWritePdo()->findOrFail((int) $id);
            $result = $attempts->resolve($owner, $input, (bool) $this->option('apply'),
                $this->option('operator-reference'), $this->option('approval'));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch (Throwable $failure) {
            $safe = ['dynamic_confirmation_obligation_or_uncertainty','dynamic_confirmation_idempotency_conflict',
                'dynamic_confirmation_owned_archive_required','dynamic_confirmation_operator_approval_required',
                'dynamic_confirmation_identity_invalid','dynamic_confirmation_command_arguments_invalid','dynamic_confirmation_retained_request_required'];
            $this->error(in_array($failure->getMessage(), $safe, true) ? $failure->getMessage() : 'dynamic_confirmation_closure_refused');
            return self::FAILURE;
        }
    }
}
