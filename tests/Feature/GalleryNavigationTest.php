<?php

namespace Tests\Feature;

use App\Models\Artwork;
use App\Models\Collection;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GalleryNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_and_later_pages_apply_the_same_conditions_including_zero(): void
    {
        $owner = User::factory()->create();
        $topic = Tag::create(['name' => 'лес']);
        $works = Artwork::factory()->count(21)->for($owner)->create(['title' => 'Study 0', 'views_count' => 2]);
        $topic->artworks()->attach($works);
        foreach ([['type' => 'video'], ['has_ai' => true], ['is_private' => true], ['title' => 'Other']] as $override) {
            $topic->artworks()->attach(Artwork::factory()->for($owner)->create($override + ['title' => 'Study 0']));
        }
        Artwork::factory()->for($owner)->create(['title' => 'Study 0']);
        $query = '?category=images&ai=0&sort=views&tag='.urlencode('лес').'&q=0&tab=tags';
        $this->get('/gallery'.$query)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.ai', '0')->where('filters.q', '0')->where('filters.tab', 'tags')
            ->where('filters.category', 'images')->where('filters.tag', 'лес')
            ->where('topics.0.artworks_count', 24)
            ->has('artworks', 20)->where('hasMore', true)
            ->where('artworks.0.id', $works->last()->id));
        $this->getJson('/gallery/load-more'.$query.'&page=2')->assertOk()
            ->assertJsonCount(1, 'artworks')->assertJsonPath('artworks.0.id', $works->first()->id)
            ->assertJsonPath('hasMore', false);
    }

    public function test_no_foreign_memberships_or_private_topics_on_browse_surfaces(): void
    {
        $creator = User::factory()->create();
        $viewer = User::factory()->create();
        $other = User::factory()->create();
        $public = Artwork::factory()->for($creator)->create(['title' => 'Bird']);
        $secret = Artwork::factory()->private()->for($creator)->create(['title' => 'HiddenWork']);
        $secret->tags()->attach(Tag::create(['name' => 'HiddenTopic']));
        $private = Collection::factory()->for($other)->create(['name' => 'SecretShelf', 'is_private' => true]);
        $public->collections()->attach($private);
        $shelf = Collection::factory()->for($viewer)->create(['is_private' => false]);
        $shelf->artworks()->attach([$public->id, $secret->id]);

        foreach ([null, $viewer, $creator] as $user) {
            if ($user) {
                $this->actingAs($user);
            }
            foreach (['/', '/gallery', '/gallery/load-more', '/search?q=Bird&type=tag', '/search/suggestions?q=Hidden', "/artworks/$public->id"] as $url) {
                $this->get($url)->assertOk()->assertDontSee('SecretShelf')->assertDontSee('HiddenTopic')->assertDontSee('HiddenWork');
            }
            $this->getJson('/gallery/load-more')
                ->assertJsonMissingPath('artworks.0.collections')->assertJsonMissingPath('artworks.0.likes')
                ->assertJsonPath('artworks.0.in_collections', $user === $viewer ? [$shelf->id] : []);
            if ($user !== $creator) {
                $this->get("/collections/$shelf->id")->assertOk()->assertDontSee('HiddenWork')
                    ->assertInertia(fn (Assert $page) => $page->where('collection.artworks_count', 1));
                $this->get("/profile/$viewer->id")->assertOk()->assertDontSee('HiddenWork')
                    ->assertInertia(fn (Assert $page) => $page->where('collections.0.artworks_count', 1));
            }
        }
    }

    public function test_missing_selection_is_rejected_and_explicit_replacement_is_idempotent(): void
    {
        $user = User::factory()->create();
        $art = Artwork::factory()->create();
        $ids = Collection::factory()->for($user)->count(3)->create()->modelKeys();
        $art->collections()->attach(array_slice($ids, 0, 2));
        $url = "/artworks/$art->id/add-to-collection";
        $this->getJson("/artworks/$art->id/collections")->assertUnauthorized();
        $this->actingAs($user)->postJson($url, [])->assertUnprocessable();
        $this->assertSame(2, $art->collections()->count());
        $this->getJson("/artworks/$art->id/collections")->assertOk()
            ->assertJsonCount(2, 'in_collections')->assertJsonCount(3, 'collections');
        foreach ([1, 2] as $attempt) {
            $this->postJson($url, ['collections' => $ids])->assertOk()->assertJsonCount(3, 'in_collections');
            $this->assertSame(3, $art->collections()->count());
        }
        $this->postJson($url, ['collections' => []])->assertOk()->assertJsonPath('in_collections', []);
        $this->assertSame(0, $art->collections()->count());
    }
}
