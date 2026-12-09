<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Nium\DynamicConfirmation\DynamicProductionAdmission as Admission;
use Illuminate\Console\Command;
use Throwable;

/** Server-shell operator interface only. No routes, pricing input, consent or payout transport. */
final class ControlNiumDynamicLiveAdmission extends Command
{
    protected $signature = 'nium:dynamic-live-admission
        {action : prepare|authorize|disable|status}
        {--operator-reference= : Required non-personal audit reference}
        {--grant= : Existing grant UUID}
        {--user= : Owner database ID}
        {--account= : Provider account database ID}
        {--wallet= : USD balance database ID}
        {--beneficiary= : Registered beneficiary database ID}
        {--country= : Exact destination country}
        {--currency= : Exact destination currency}
        {--method= : LOCAL}
        {--mode= : SOURCE_AMOUNT|DESTINATION_AMOUNT}
        {--amount= : Exact requested decimal amount}
        {--max-usd-debit= : Maximum total USD debit}
        {--expires-at= : UTC timestamp, YYYY-MM-DDTHH:MM:SS.uuuuuuZ}
        {--authority= : Archived authority UUID}
        {--authority-fingerprint= : Exact authority SHA256}
        {--review-fingerprint= : Exact reviewed SHA256}';

    protected $description = 'Manage one scoped Dynamic Production admission; never submits a payout.';

    public function handle(): int
    {
        try {
            $action = $this->argument('action');
            $sets = [
                'prepare' => ['user','account','wallet','beneficiary','country','currency','method','mode','amount','max-usd-debit','expires-at'],
                'authorize' => ['grant','authority','authority-fingerprint','review-fingerprint'],
                'disable' => ['grant'], 'status' => ['grant'],
            ];
            if (! isset($sets[$action])) throw new \RuntimeException('dynamic_live_admission_parameters_invalid');
            $all = array_unique(array_merge(...array_values($sets)));
            foreach ([...$sets[$action], 'operator-reference'] as $option) {
                if (! is_string($this->option($option)) || $this->option($option) === '') {
                    throw new \RuntimeException('dynamic_live_admission_parameters_invalid');
                }
            }
            foreach (array_diff($all, $sets[$action]) as $option) {
                if ($this->option($option) !== null) throw new \RuntimeException('dynamic_live_admission_parameters_invalid');
            }
            $reference = $this->option('operator-reference');
            if ($action === 'prepare') {
                foreach (['user','account','wallet','beneficiary'] as $key) {
                    if (preg_match('/^[1-9][0-9]{0,17}$/D', $this->option($key)) !== 1) {
                        throw new \RuntimeException('dynamic_live_admission_parameters_invalid');
                    }
                }
                $result = Admission::prepare(User::query()->findOrFail($this->option('user')), [
                    'provider_account_id' => (int) $this->option('account'), 'balance_id' => (int) $this->option('wallet'),
                    'beneficiary_id' => (int) $this->option('beneficiary'), 'destination_country' => $this->option('country'),
                    'destination_currency' => $this->option('currency'), 'payout_rail' => $this->option('method'),
                ], $this->option('mode'), $this->option('amount'), $this->option('max-usd-debit'), $this->option('expires-at'), $reference);
            } else {
                $result = match ($action) {
                    'authorize' => Admission::authorize($this->option('grant'), $this->option('authority'),
                        $this->option('authority-fingerprint'), $this->option('review-fingerprint'), $reference),
                    'disable' => Admission::disable($this->option('grant'), $reference),
                    'status' => Admission::status($this->option('grant'), $reference),
                };
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (Throwable $e) {
            // Driver exceptions can contain raw persisted JSON: never print exception text/trace.
            $safe = preg_match('/^dynamic_[a-z0-9_]{1,85}$/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'dynamic_live_admission_refused';
            $this->error($safe);
            return self::FAILURE;
        }
    }
}
