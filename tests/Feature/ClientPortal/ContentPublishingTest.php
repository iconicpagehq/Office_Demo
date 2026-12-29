<?php

namespace Tests\Feature\ClientPortal;

use App\Models\ContentPost;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class ContentPublishingTest extends ClientPortalTestCase
{
    private function marketer(): User
    {
        $user = User::factory()->create(['department' => 'marketing']);
        $user->assignRbacRole('marketing');

        return $user->fresh();
    }

    private function postOnTwoPlatforms(array $attributes = []): ContentPost
    {
        $post = $this->contentPost($this->customer(), array_merge(['scheduled_at' => now()], $attributes));
        $post->platformSchedules()->create(['platform' => 'instagram', 'status' => 'scheduled']);
        $post->platformSchedules()->create(['platform' => 'facebook', 'status' => 'scheduled']);

        return $post;
    }

    public function test_each_platform_keeps_its_own_live_link(): void
    {
        $post = $this->postOnTwoPlatforms();
        [$instagram, $facebook] = $post->platformSchedules()->orderBy('id')->get();
        Sanctum::actingAs($this->marketer());

        // Every platform needs its link, so one on its own publishes nothing.
        $this->postJson("/api/content/posts/{$post->id}/publish", [
            'platform_urls' => [$instagram->id => 'https://instagram.com/p/1'],
        ])->assertUnprocessable()->assertJsonValidationErrors("platform_urls.{$facebook->id}");
        $this->assertNull($instagram->refresh()->published_url);
        $this->assertNull($post->refresh()->published_at);

        $links = [
            $instagram->id => 'https://instagram.com/p/1',
            $facebook->id => 'https://facebook.com/p/2',
        ];
        $this->postJson("/api/content/posts/{$post->id}/publish", ['platform_urls' => $links])->assertOk();
        $this->assertSame('https://instagram.com/p/1', $instagram->refresh()->published_url);
        $this->assertSame('https://facebook.com/p/2', $facebook->refresh()->published_url);
        $first = $post->refresh()->published_at;

        // Saving the links again keeps the publish time.
        $this->travel(1)->hours();
        $this->postJson("/api/content/posts/{$post->id}/publish", [
            'published_at' => '',
            'platform_urls' => $links,
        ])->assertOk();
        $this->assertEquals($first, $post->refresh()->published_at);
    }

    public function test_one_link_is_not_copied_to_several_platforms(): void
    {
        $post = $this->postOnTwoPlatforms();
        Sanctum::actingAs($this->marketer());

        $this->postJson("/api/content/posts/{$post->id}/publish", ['live_url' => 'https://example.com/a'])
            ->assertUnprocessable()->assertJsonValidationErrors('platform_urls');

        $this->assertNull($post->refresh()->published_url);
        $this->assertSame(0, $post->platformSchedules()->whereNotNull('published_url')->count());
    }

    public function test_script_links_are_refused(): void
    {
        $post = $this->postOnTwoPlatforms();
        Sanctum::actingAs($this->marketer());

        $this->postJson("/api/content/posts/{$post->id}/publish", ['live_url' => 'javascript://x'])->assertUnprocessable();
    }

    public function test_todays_queue_shows_publishers_every_due_post(): void
    {
        $due = $this->postOnTwoPlatforms();
        $overdue = $this->postOnTwoPlatforms(['scheduled_at' => now()->subDays(2)]);
        $later = $this->postOnTwoPlatforms(['scheduled_at' => now()->addDays(3)]);
        Sanctum::actingAs($this->marketer()); // assigned to none of them

        $ids = fn (string $query) => collect($this->getJson("/api/content/queue{$query}")->assertOk()->json('data.posts.data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$due->id, $overdue->id], $ids('?due=today'));
        $this->assertEqualsCanonicalizing([$due->id, $overdue->id, $later->id], $ids(''));
    }
}
