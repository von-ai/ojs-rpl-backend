<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrossrefDeposit extends Model
{
    use HasUlids;

    protected $fillable = [
        'issue_id', 'batch_id', 'status', 'attempt', 'http_status', 'doi_count',
        'test_mode', 'response_excerpt', 'submitted_at',
    ];

    protected $casts = [
        'attempt' => 'integer',
        'http_status' => 'integer',
        'doi_count' => 'integer',
        'test_mode' => 'boolean',
        'submitted_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
