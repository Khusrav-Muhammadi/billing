<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Учебное демо кандидата из онбординга. */
class TrainingDemo extends Model
{
    protected $fillable = ['candidate_id', 'demo_request_id', 'client_id', 'closed_at', 'limits_raised_at'];

    protected $casts = ['closed_at' => 'datetime', 'limits_raised_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function demoRequest(): BelongsTo
    {
        return $this->belongsTo(DemoRequest::class);
    }
}
