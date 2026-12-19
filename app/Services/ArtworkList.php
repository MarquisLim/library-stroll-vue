<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class ArtworkList
{
    private const COLUMNS = [
        'created' => 'created_at', 'updated' => 'updated_at',
        'type' => 'type', 'views' => 'views_count', 'likes' => 'likes_count',
    ];

    public static function apply(Builder $query, Request $request, string $default): array
    {
        $status = in_array($request->status, ['published', 'draft'], true) ? $request->status : 'all';
        $visibility = in_array($request->visibility, ['public', 'private'], true) ? $request->visibility : 'all';
        $type = in_array($request->type, ['image', 'video'], true) ? $request->type : 'all';
        $search = is_string($request->search) ? trim($request->search) : '';
        $sort = in_array($request->sort, array_keys(self::COLUMNS), true) ? $request->sort : $default;
        $dir = $request->dir === 'asc' ? 'asc' : 'desc';

        $query->when($status !== 'all', fn ($q) => $q->where('is_published', $status === 'published'))
            ->when($visibility !== 'all', fn ($q) => $q->where('is_private', $visibility === 'private'))
            ->when($type !== 'all', fn ($q) => $q->where('type', $type))
            ->when($search !== '', fn ($q) => $q->where('title', 'like', '%'.$search.'%'))
            ->orderBy(self::COLUMNS[$sort], $dir)
            ->orderBy('artworks.id', $dir);

        return compact('status', 'visibility', 'type', 'search', 'sort', 'dir');
    }
}
