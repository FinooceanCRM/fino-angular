<?php

namespace App\Models;

use App\Casts\EncryptedOrNull;
use App\Enums\ConnectorStatus;
use App\Exceptions\DomainException;
use App\Support\ConnectorTree;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Connector-specific profile data attached 1:1 to a user with the
 * `connector` role. Identity fields live on the User model.
 */
class Connector extends Model
{
    use HasFactory;

    protected $table = 'connectors';

    protected $fillable = [
        'user_id',
        'relationship_manager_id',
        'company_name',
        'contact_person',
        'alternate_phone',
        'address_line1',
        'address_line2',
        'city',
        'state',
        'pincode',
        'pan_number',
        'gst_number',
        'referral_code',
        'referred_by_connector_id',
        'network_depth',
        'network_size',
        'designation_level',
        'promoted_at',
        'commission_rate',
        'status',
        'otp_code',
        'otp_expires_at',
        'phone_verified_at',
        'joined_at',
        'payout_method',
        'payout_account_name',
        'payout_account_number',
        'payout_ifsc_or_upi',
    ];

    protected function casts(): array
    {
        return [
            'commission_rate' => 'decimal:2',
            'status' => ConnectorStatus::class,
            'otp_expires_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'joined_at' => 'datetime',
            'promoted_at' => 'datetime',
            'network_depth' => 'integer',
            'network_size' => 'integer',
            'designation_level' => 'integer',
            'payout_account_number' => EncryptedOrNull::class,
            'payout_ifsc_or_upi' => EncryptedOrNull::class,
        ];
    }

    /**
     * Referral-tree integrity: no self-referrals and no cycles, enforced for
     * every writer (registration, admin tools, future transfers) rather than
     * trusting callers.
     */
    protected static function booted(): void
    {
        static::saving(function (Connector $connector): void {
            $parentId = $connector->referred_by_connector_id;

            if ($parentId === null) {
                return;
            }

            if ((int) $parentId === (int) $connector->user_id) {
                throw new DomainException('A connector cannot refer themselves.', 422);
            }

            if ($connector->exists
                && $connector->isDirty('referred_by_connector_id')
                && in_array((int) $connector->user_id, ConnectorTree::chainFrom((int) $parentId), true)) {
                throw new DomainException('This referral would create a circular network.', 422);
            }
        });
    }

    public function designation(): \App\Enums\ConnectorDesignation
    {
        return \App\Enums\ConnectorDesignation::tryFrom((int) $this->designation_level)
            ?? \App\Enums\ConnectorDesignation::Connector;
    }

    public function statusEnum(): ConnectorStatus
    {
        return $this->status instanceof ConnectorStatus
            ? $this->status
            : ConnectorStatus::from((string) $this->status);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Optional point of contact. Connectors stay outside the hierarchy. */
    public function relationshipManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'relationship_manager_id');
    }

    /** The connector who invited this one, if any — referral network, not the reporting hierarchy. */
    public function referredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by_connector_id');
    }

    /** Connectors this one directly invited. */
    public function referrals(): HasMany
    {
        return $this->hasMany(self::class, 'referred_by_connector_id', 'user_id');
    }
}
