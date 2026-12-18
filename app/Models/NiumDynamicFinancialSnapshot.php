<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Nium\DynamicMultiCurrency\Financial\FinancialSnapshotV2;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Candidate archive only; never a Transfer, intent or consent capability. */
final class NiumDynamicFinancialSnapshot extends Model
{
    public const UPDATED_AT = null;
    public $incrementing = false;
    protected $keyType = 'string';
    protected $dateFormat = 'Y-m-d H:i:s.uP';
    protected $guarded = ['*'];
    protected $hidden = ['snapshot', 'reference_sha256', 'fingerprint'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'financial_valid_until' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    public function financialSnapshot(): FinancialSnapshotV2
    {
        return FinancialSnapshotV2::restore($this->snapshot, $this->fingerprint);
    }

    protected static function booted(): void
    {
        static::updating(static fn () => throw new LogicException('Dynamic financial snapshots are immutable.'));
        static::deleting(static fn () => throw new LogicException('Dynamic financial snapshots are immutable.'));
    }
}
