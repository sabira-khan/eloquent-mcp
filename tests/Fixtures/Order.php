<?php

namespace SabiraKhan\EloquentMcp\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    protected $hidden = ['card_token'];

    protected $casts = ['total' => 'decimal:2', 'fee' => 'decimal:3', 'meta' => 'array'];

    public function scopePaid(Builder $query): void
    {
        $query->where('status', 'paid');
    }

    public function scopeTotalAbove(Builder $query, float $amount): void
    {
        $query->where('total', '>', $amount);
    }

    public function scopeRefunded(Builder $query): void
    {
        $query->where('status', 'refunded');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo('subject', 'status', 'customer_id');
    }
}
