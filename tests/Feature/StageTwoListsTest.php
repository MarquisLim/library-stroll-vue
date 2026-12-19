<?php

namespace Tests\Feature;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StageTwoListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sort_columns_and_page_boundaries_for_owner_and_admin(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $date = now()->subDay();
        $works = Artwork::factory()->for($user)->count(22)->sequence(
            ['type' => 'video'], ['type' => 'image']
        )->create(['created_at' => $date, 'updated_at' => $date, 'views_count' => 2]);
        foreach (['/studio/manager' => 'created', '/admin/artworks' => 'updated'] as $url => $default) {
            if ($default === 'updated') {
                $this->get($url)->assertForbidden();
                $user->assignRole(Role::findOrCreate('Admin', 'web'));
            }
            $this->get("$url?sort=invalid&dir=bad")->assertInertia(fn (Assert $page) => $page
                ->where('filters.sort', $default)->where('filters.dir', 'desc'));
            foreach (['asc', 'desc'] as $dir) {
                foreach (['type', 'views', 'likes', 'created', 'updated'] as $sort) {
                    $expected = $sort === 'type' ? $works->sortBy('type')->values() : $works;
                    if ($dir === 'desc') {
                        $expected = $expected->reverse()->values();
                    }
                    foreach ([1, 2] as $page) {
                        $this->get("$url?sort=$sort&dir=$dir&page=$page")->assertOk()->assertInertia(
                            fn (Assert $props) => $props->where('filters.sort', $sort)->where('filters.dir', $dir)
                                ->where('artworks.data', fn ($rows) => $rows->pluck('id')->all() === $expected->forPage($page, 20)->pluck('id')->all())
                        );
                    }
                }
            }
        }
    }

    public function test_collection_ties_and_search_for_zero(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $all = Collection::factory()->for($user)->count(12)->create(['name' => 'Shelf 0']);
        Collection::factory()->for($user)->create(['name' => 'Other']);
        $this->get('/studio/collections?sort=items&dir=desc&search=0&page=2')->assertInertia(
            fn (Assert $page) => $page->where('collections.total', 12)
                ->where('collections.data.0.id', $all[1]->id)
        );
    }

    public function test_admin_monitor_and_manager_never_return_raw_errors(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin);
        $this->getJson('/admin/ai/data')->assertForbidden();
        $admin->assignRole(Role::findOrCreate('Admin', 'web'));
        $work = Artwork::factory()->for($admin)->create(['title' => 'Zero 0']);
        $work->aiMetadata()->create(['status' => 'failed', 'last_error' => 'HTTP 503 Bearer private-test-value /srv/private.log']);
        Artwork::factory()->for($admin)->create(['title' => 'Other']);
        $this->getJson('/admin/ai/data?search=0')->assertOk()->assertJsonCount(1, 'artworks.data')
            ->assertDontSee('private-test-value');
        $this->get('/admin/artworks')->assertOk()->assertDontSee('private-test-value');
    }
}
