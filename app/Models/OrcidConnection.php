<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrcidConnection extends Model
{
    use HasUlids;

    protected $fillable = ['user_id', 'orcid_id', 'display_name', 'verified_at'];

    protected $casts = [
        'verified_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function url(): string
    {
        return 'https://orcid.org/'.$this->orcid_id;
    }
}
