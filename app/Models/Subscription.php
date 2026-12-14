<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Subscription extends Model
{
    use HasFactory;

    protected $table = 'subscriptions';
    protected $primaryKey = 'id';
    public $incrementing = true;
    public $timestamps = true;

    protected $fillable = [
        'client_id',
        'application_id',
        'type_app',
        'license_key',
        'max_devices',
        'duration',
        'start_date',
        'expiry_date',
        'is_active',
        'note',
    ];

    // is_active stays an integer (0/1): the desktop and mobile apps parse it as int.
    protected $casts = [
        'client_id' => 'integer',
        'application_id' => 'integer',
        'type_app' => 'integer',
        'is_active' => 'integer',
        'duration' => 'integer',
        'max_devices' => 'integer',
        'licenses_count' => 'integer',
        'start_date' => 'date',
        'expiry_date' => 'date',
    ];

    protected $attributes = [
        'type_app' => 0,
        'is_active' => 1,
    ];

    protected static function booted(): void
    {
        // Renewal: when the duration (or start) of a started subscription
        // changes and no explicit expiry was given, recompute the expiry.
        static::saving(function (Subscription $subscription) {
            if ($subscription->start_date
                && $subscription->duration > 0
                && ($subscription->isDirty('duration') || $subscription->isDirty('start_date'))
                && ! $subscription->isDirty('expiry_date')) {
                $subscription->expiry_date = self::expiryFrom($subscription->start_date, $subscription->duration);
            }
        });

        // Keep every activated device on the subscription's expiry date.
        static::saved(function (Subscription $subscription) {
            if ($subscription->wasChanged('expiry_date') && $subscription->expiry_date) {
                $subscription->licenses()->update([
                    'expiry_date' => $subscription->expiry_date->format('Y-m-d'),
                ]);
            }
        });
    }

    public static function expiryFrom(Carbon|string $start, int $months): Carbon
    {
        return Carbon::parse($start)->startOfDay()->addMonthsNoOverflow($months);
    }

    public function hasStarted(): bool
    {
        return $this->start_date !== null;
    }

    public function isExpired(): bool
    {
        // Same rule production has always used: expired from 00:00 (UTC) on the expiry date.
        return $this->expiry_date !== null && $this->expiry_date->isPast();
    }

    public function isUsable(): bool
    {
        return (bool) $this->is_active && ! $this->isExpired();
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function application()
    {
        return $this->belongsTo(Application::class);
    }

    public function licenses()
    {
        return $this->hasMany(License::class);
    }
}
