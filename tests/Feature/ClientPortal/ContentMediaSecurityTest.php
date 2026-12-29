<?php

namespace Tests\Feature\ClientPortal;

use Laravel\Sanctum\Sanctum;
use App\Models\ContentMedia;
use Illuminate\Support\Facades\Storage;

class ContentMediaSecurityTest extends ClientPortalTestCase
{
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z5ZkAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_staff_media_delivery_checks_post_relationship_and_private_headers(): void
    {
        $customer = $this->customer();
        $post = $this->contentPost($customer);
        $otherPost = $this->contentPost($customer);
        $media = $this->media($post);
        Storage::disk('local')->put($media->file_path, base64_decode(self::PNG_BASE64));

        $preview = $this->actingAs($this->staff)->get(route('content.posts.media.show', [$post, $media]));
        $preview->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertPrivateHeader();
        $this->assertStringContainsString('inline;', $preview->headers->get('Content-Disposition'));

        $download = $this->actingAs($this->staff)->get(route('content.posts.media.download', [$post, $media]));
        $download->assertOk()->assertPrivateHeader();
        $this->assertStringContainsString('attachment;', $download->headers->get('Content-Disposition'));

        $this->actingAs($this->staff)
            ->get(route('content.posts.media.show', [$otherPost, $media]))
            ->assertNotFound();
        $this->actingAs($this->userWithPermissions([]))
            ->get(route('content.posts.media.show', [$post, $media]))
            ->assertForbidden();
    }

    public function test_portal_media_delivery_preserves_customer_visibility_and_status_restrictions(): void
    {
        $customer = $this->customer();
        $otherCustomer = $this->customer();
        $user = $this->portalUser([$customer]);
        $post = $this->contentPost($customer);
        $media = $this->media($post);
        Storage::disk('local')->put($media->file_path, base64_decode(self::PNG_BASE64));

        $this->actingAs($user)->get(route('portal.media.show', $media))
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertPrivateHeader();
        $this->actingAs($user)->get(route('portal.media.download', $media))
            ->assertOk()->assertPrivateHeader();

        $otherMedia = $this->media($this->contentPost($otherCustomer));
        $hiddenMedia = $this->media($this->contentPost($customer, ['client_visible' => false]));
        $draftMedia = $this->media($this->contentPost($customer, ['status' => 'idea']));
        $deletedMedia = $this->media($this->contentPost($customer));
        $deletedMedia->post->delete();

        foreach ([$otherMedia, $hiddenMedia, $draftMedia, $deletedMedia] as $inaccessible) {
            Storage::disk('local')->put($inaccessible->file_path, base64_decode(self::PNG_BASE64));
            $this->actingAs($user)->get(route('portal.media.show', $inaccessible))
                ->assertNotFound()->assertPrivateHeader();
            $this->actingAs($user)->get(route('portal.media.download', $inaccessible))
                ->assertNotFound()->assertPrivateHeader();
        }
    }

    public function test_server_detected_mime_type_forces_svg_and_mislabelled_content_to_attachment(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $post = $this->contentPost($customer);
        $svg = $this->media($post, [
            'file_name' => 'creative.svg',
            'file_path' => 'content_media/' . $post->id . '/creative.svg',
            'mime_type' => 'image/svg+xml',
        ]);
        $mislabelled = $this->media($post, [
            'file_name' => 'not-an-image.png',
            'file_path' => 'content_media/' . $post->id . '/not-an-image.png',
            'mime_type' => 'image/png',
        ]);
        Storage::disk('local')->put($svg->file_path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        Storage::disk('local')->put($mislabelled->file_path, '<html><script>alert(1)</script></html>');

        $svgResponse = $this->actingAs($user)->get(route('portal.media.show', $svg));
        $svgResponse->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertPrivateHeader();
        $this->assertStringContainsString('attachment;', $svgResponse->headers->get('Content-Disposition'));

        $htmlResponse = $this->actingAs($user)->get(route('portal.media.show', $mislabelled));
        $this->assertSame('text/html', strtolower(trim(explode(';', (string) $htmlResponse->headers->get('Content-Type'))[0])));
        $htmlResponse->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertPrivateHeader();
        $this->assertStringContainsString('attachment;', $htmlResponse->headers->get('Content-Disposition'));
    }

    public function test_portal_and_staff_views_use_authorized_media_routes_instead_of_public_storage_urls(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $post = $this->contentPost($customer);
        $media = $this->media($post);
        Storage::disk('local')->put($media->file_path, base64_decode(self::PNG_BASE64));
        $foreign = $this->media($this->contentPost($this->customer()));
        Storage::disk('local')->put($foreign->file_path, base64_decode(self::PNG_BASE64));

        $staff = $this->actingAs($this->staff)->getJson(route('content.posts.show', $post))->assertOk();
        $this->assertStringNotContainsString('storage/content_media', json_encode($staff->json(), JSON_UNESCAPED_SLASHES));

        Sanctum::actingAs($user);
        $show = $this->getJson("/api/v1/client/content/{$post->id}")->assertOk()
            ->assertJsonPath('data.media.0.preview_url', url("/api/v1/client/media/{$media->id}"))
            ->assertJsonPath('data.media.0.download_url', url("/api/v1/client/media/{$media->id}/download"));
        $this->assertStringNotContainsString('storage/content_media', json_encode($show->json(), JSON_UNESCAPED_SLASHES));

        $this->get("/api/v1/client/media/{$media->id}")->assertOk()->assertPrivateHeader();
        $this->get("/api/v1/client/media/{$media->id}/download")->assertOk()->assertPrivateHeader();
        $this->getJson("/api/v1/client/media/{$foreign->id}")->assertNotFound();
        $this->getJson("/api/v1/client/media/{$foreign->id}/download")->assertNotFound();
    }

    public function test_legacy_media_migration_dry_run_does_not_write_or_delete(): void
    {
        $post = $this->contentPost($this->customer());
        $media = $this->media($post);
        $contents = base64_decode(self::PNG_BASE64);
        Storage::disk('public')->put($media->file_path, $contents);

        $this->artisan('content:secure-media', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run complete')
            ->assertExitCode(0);

        Storage::disk('public')->assertExists($media->file_path);
        Storage::disk('local')->assertMissing($media->file_path);
        Storage::disk('local')->assertMissing('content_media_migration/manifest.jsonl');
    }

    public function test_legacy_media_migration_verifies_copies_is_idempotent_and_only_removes_verified_public_files(): void
    {
        $post = $this->contentPost($this->customer());
        $media = $this->media($post);
        $contents = base64_decode(self::PNG_BASE64);
        Storage::disk('public')->put($media->file_path, $contents);

        $this->artisan('content:secure-media')->assertExitCode(0);
        Storage::disk('local')->assertExists($media->file_path);
        Storage::disk('public')->assertExists($media->file_path);
        $this->assertSame($contents, Storage::disk('local')->get($media->file_path));
        $manifest = Storage::disk('local')->get('content_media_migration/manifest.jsonl');
        $this->assertSame(1, count(array_filter(explode(PHP_EOL, trim($manifest)))));
        $this->assertStringContainsString(hash('sha256', $contents), $manifest);

        $this->artisan('content:secure-media')->assertExitCode(0);
        $this->assertSame($manifest, Storage::disk('local')->get('content_media_migration/manifest.jsonl'));

        $this->artisan('content:secure-media', ['--remove-public' => true])->assertExitCode(0);
        Storage::disk('local')->assertExists($media->file_path);
        Storage::disk('public')->assertMissing($media->file_path);
        $this->assertStringContainsString('public_removed', Storage::disk('local')->get('content_media_migration/manifest.jsonl'));

        $this->artisan('content:secure-media', ['--remove-public' => true])->assertExitCode(0);
        Storage::disk('local')->assertExists($media->file_path);
    }

    public function test_legacy_media_migration_never_overwrites_or_deletes_a_conflicting_private_file(): void
    {
        $post = $this->contentPost($this->customer());
        $media = $this->media($post);
        Storage::disk('public')->put($media->file_path, 'public-version');
        Storage::disk('local')->put($media->file_path, 'different-private-version');

        $this->artisan('content:secure-media', ['--remove-public' => true])->assertExitCode(1);

        $this->assertSame('public-version', Storage::disk('public')->get($media->file_path));
        $this->assertSame('different-private-version', Storage::disk('local')->get($media->file_path));
        Storage::disk('local')->assertMissing('content_media_migration/manifest.jsonl');
    }

    public function test_legacy_media_migration_rejects_unsafe_paths_and_missing_files(): void
    {
        $post = $this->contentPost($this->customer());
        $unsafe = $this->media($post, ['file_path' => 'content_media/../outside.png']);
        $missing = $this->media($post, ['file_path' => 'content_media/' . $post->id . '/missing.png']);

        $this->artisan('content:secure-media', ['--remove-public' => true])->assertExitCode(1);

        $this->assertNull($unsafe->storagePath());
        Storage::disk('public')->assertMissing('content_media/../outside.png');
        Storage::disk('local')->assertMissing('content_media_migration/manifest.jsonl');
        $this->assertDatabaseHas('content_media', ['id' => $missing->id]);
    }
}
