<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CollectionProposal extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'criteria' => 'array', 'pool' => 'array', 'selection' => 'array',
        'metrics' => 'array', 'editor' => 'array', 'expires_at' => 'datetime',
    ];

    public static function owned(User $user, string $id, bool $lock = false): self
    {
        $proposal = self::where('user_id', $user->id)->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
        abort_if($proposal->expires_at->isPast(), 410);

        return $proposal;
    }
}
