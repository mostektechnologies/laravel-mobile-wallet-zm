<?php

namespace Mak8Tech\MobileWalletZm\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * @property string $transaction_id
 * @property string|null $provider_transaction_id
 * @property string $provider
 * @property string $phone_number
 * @property string $amount
 * @property string $currency
 * @property string $status
 * @property string|null $message
 * @property string|null $reference
 * @property string|null $narration
 * @property string|null $collection_key
 * @property string|null $collection_fingerprint
 * @property array|null $raw_request
 * @property array|null $raw_response
 * @property string|null $payment_url
 * @property string|null $customer_name
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property \Illuminate\Support\Carbon|null $failed_at
 */
class WalletTransaction extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'mobile_wallet_transactions';

    /**
     * The attributes that aren't mass assignable.
     */
    protected $guarded = [];

    protected $hidden = ['raw_request', 'raw_response', 'collection_key', 'collection_fingerprint'];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'raw_request' => 'array',
        'raw_response' => 'array',
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    /**
     * The attributes that should be encrypted.
     *
     * @var array
     */
    protected $encrypted = [
        'phone_number',
        'raw_request',
        'raw_response',
    ];

    /**
     * Create a new Eloquent model instance.
     *
     * @return void
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('mobile_wallet.database.table', 'mobile_wallet_transactions'));
        $this->setConnection(config('mobile_wallet.database.connection', config('database.default')));
    }

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            // Generate a transaction_id if one wasn't set
            if (empty($model->transaction_id)) {
                $model->transaction_id = (string) Str::uuid();
            }
        });
    }

    /**
     * Set a given attribute on the model.
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    public function setAttribute($key, $value)
    {
        if (in_array($key, $this->encrypted) && ! empty($value)) {
            $value = Crypt::encrypt($value);
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Get an attribute from the model.
     *
     * @param  string  $key
     * @return mixed
     */
    public function getAttribute($key)
    {
        $value = parent::getAttribute($key);

        if (in_array($key, $this->encrypted) && ! empty($value)) {
            try {
                return Crypt::decrypt($value);
            } catch (\Exception $e) {
                return $value; // Return as is if decryption fails
            }
        }

        return $value;
    }

    /**
     * Convert the model's attributes to an array.
     *
     * @return array
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        foreach ($this->encrypted as $key) {
            if (isset($attributes[$key])) {
                try {
                    $attributes[$key] = Crypt::decrypt($attributes[$key]);
                } catch (\Exception $e) {
                    // Keep as is if decryption fails
                }
            }
        }

        return $attributes;
    }

    /**
     * Get the parent transactionable model.
     */
    public function transactionable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Mark the transaction as paid.
     */
    public function markAsPaid(?string $providerTransactionId = null): self
    {
        $this->newQuery()->whereKey($this->getKey())->where('status', 'pending')->update([
            'status' => 'paid',
            'paid_at' => now(),
            'provider_transaction_id' => $providerTransactionId ?? $this->provider_transaction_id,
        ]);

        return $this->refresh();
    }

    /**
     * Mark the transaction as failed.
     */
    public function markAsFailed(?string $message = null): self
    {
        $this->newQuery()->whereKey($this->getKey())->where('status', 'pending')->update([
            'status' => 'failed',
            'failed_at' => now(),
            'message' => $message ?? $this->message,
        ]);

        return $this->refresh();
    }

    /**
     * Check if the transaction was successful.
     */
    public function isSuccessful(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * Check if the transaction has failed.
     */
    public function hasFailed(): bool
    {
        return $this->status === 'failed';
    }

    /**
     * Check if the transaction is pending.
     */
    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
