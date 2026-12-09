<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Nium\DynamicConfirmation\DynamicProductionAdmissionMode;
use Illuminate\Console\Command;
use Throwable;

final class ControlNiumDynamicAdmissionMode extends Command
{
    protected $signature = 'nium:dynamic-admission-mode {mode=status : status|DISABLED|CONTROLLED|GENERAL}
        {--operator-reference= : Non-personal global mode-change audit reference}';
    protected $description = 'Read or change the shared Dynamic admission mode; never calls Nium or submits a payment';

    public function handle(): int
    {
        try {
            $mode = $this->argument('mode');
            $result = $mode === 'status' ? DynamicProductionAdmissionMode::status()
                : DynamicProductionAdmissionMode::change($mode, (string) $this->option('operator-reference'));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('dynamic_admission_mode_refused');
            return self::FAILURE;
        }
    }
}
