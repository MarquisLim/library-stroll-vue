<?php

namespace App\Services;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CollectionMembership
{
    // Caller already holds the artwork lock. All paths then lock collections by ID.
    public static function sync(Artwork $work, User $owner, array $selected): void
    {
        $selected = array_map('intval', $selected);
        $owned = Collection::where('user_id', $owner->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();
        abort_if(array_diff($selected, $owned), 422);
        $before = DB::table('artwork_collection')->where('artwork_id', $work->id)
            ->whereIn('collection_id', $owned)->lockForUpdate()->pluck('collection_id')->all();
        $work->collections()->detach(array_diff($before, $selected));
        foreach (array_diff($selected, $before) as $id) {
            self::append($id, [$work->id]);
        }
    }

    public static function append(int $collection, array $ids): void
    {
        if (! $ids) {
            return;
        }
        $links = DB::table('artwork_collection')->where('collection_id', $collection);
        $last = (clone $links)->orderByDesc('position')->lockForUpdate()->value('position') ?? 0;
        // Imports made by older writers can still have NULL positions.
        foreach ((clone $links)->whereNull('position')->orderBy('artwork_id')->lockForUpdate()->pluck('artwork_id') as $id) {
            (clone $links)->where('artwork_id', $id)->update(['position' => ++$last]);
        }
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = ['collection_id' => $collection, 'artwork_id' => $id, 'position' => ++$last];
        }
        DB::table('artwork_collection')->insert($rows);
    }
}
