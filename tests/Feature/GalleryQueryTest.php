<?php

namespace Tests\Feature;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GalleryQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_serialization_has_constant_query_count(): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer);
        $collection = Collection::factory()->for($viewer)->create();
        $works = Artwork::factory()->count(60)->for($viewer)->create(['title' => 'Landscape', 'description' => null, 'views_count' => 10]);
        $collection->artworks()->attach($works);
        $queries = [];
        foreach ([1, 20, 60] as $size) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $cards = Artwork::publiclyVisible()->withCardData()->with('tags:id,name')->limit($size)->get();
            $bytes = strlen($cards->toJson());
            $queries[] = count(DB::getQueryLog());
            DB::disableQueryLog();
            if (getenv('GALLERY_METRICS')) {
                fwrite(STDERR, "$size cards: ".end($queries)." queries, $bytes bytes\n");
            }
        }
        $this->assertCount(1, array_unique($queries));
    }
}
