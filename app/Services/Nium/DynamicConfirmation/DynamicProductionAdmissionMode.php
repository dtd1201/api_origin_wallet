<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialAuthorityV2Contract as C;
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;

/** Configuration is a ceiling; the shared writer is the live, serialized admission decision. */
final class DynamicProductionAdmissionMode
{
    public static function current(?string $mode = null, ?int $revision = null): object
    {
        $configured = config('nium_dynamic_payouts.production_admission_mode', 'DISABLED');
        if (! in_array($configured, ['CONTROLLED', 'GENERAL'], true)
            || ($mode !== null && $configured !== $mode) || DB::getDriverName() !== 'pgsql') {
            C::refuse('dynamic_live_admission_denied');
        }
        // FOR SHARE is held until the financial/root transaction commits. A mode switch
        // takes FOR UPDATE, never an owner lock: no global-to-owner lock inversion.
        $row = DB::selectOne('SELECT nium_admission_assert(?, ?) AS revision', [$configured, $revision], false);
        return (object) ['mode' => $configured, 'revision' => (int) $row->revision];
    }

    public static function status(): array
    {
        if (DB::getDriverName() !== 'pgsql') C::refuse('dynamic_live_admission_denied');
        $row = DB::table('nium_dynamic_admission_control as c')->useWritePdo()
            ->join('nium_dynamic_admission_modes as m', 'm.id', '=', 'c.revision')->where('c.id', 1)
            ->select('m.mode', 'm.id')->first();
        if ($row === null) C::refuse('dynamic_live_admission_denied');
        return ['database_mode' => $row->mode, 'revision' => (int) $row->id,
            'configured_mode' => config('nium_dynamic_payouts.production_admission_mode', 'DISABLED')];
    }

    /** Operator-wide transition, never a customer/transaction grant. DISABLED ignores stale config. */
    public static function change(string $mode, string $reference): array
    {
        OwnerFirst::outside();
        if (! in_array($mode, ['DISABLED', 'CONTROLLED', 'GENERAL'], true) || DB::getDriverName() !== 'pgsql'
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,99}$/D', $reference) !== 1) {
            C::refuse('dynamic_admission_mode_parameters_invalid');
        }
        return DB::transaction(function () use ($mode, $reference): array {
            if (DB::table('nium_dynamic_admission_control')->where('id', 1)->lockForUpdate()->first() === null) {
                C::refuse('dynamic_live_admission_denied');
            }
            $revision = DB::table('nium_dynamic_admission_modes')->insertGetId([
                'mode' => $mode, 'operator_reference' => $reference,
            ]);
            DB::table('nium_dynamic_admission_control')->where('id', 1)->update(['revision' => $revision]);
            return self::status();
        }, 3);
    }
}
