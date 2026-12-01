<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dispute extends Model
{
    protected $fillable = [
        'type',
        'booking_id',
        'raised_by',
        'reported_worker_id',
        'reported_client_id',
        'status',
        'reason',
        'resolution_notes',
        'resolved_at',
        'resolved_by',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function raisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function reportedWorker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_worker_id');
    }

    public function reportedClient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_client_id');
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(DisputeEvidence::class);
    }

    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    public function scopeUnderReview($query)
    {
        return $query->where('status', 'under_review');
    }

    public function scopeResolved($query)
    {
        return $query->where('status', 'resolved');
    }

    public function scopeBookingDisputes($query)
    {
        return $query->where('type', 'booking_dispute');
    }

    public function scopeWorkerReports($query)
    {
        return $query->where('type', 'worker_report');
    }
}
