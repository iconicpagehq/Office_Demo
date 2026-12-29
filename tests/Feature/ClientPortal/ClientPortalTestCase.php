<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Brand;
use App\Models\ClientProfile;
use App\Models\ContentMedia;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Rbac\RbacTestCase;

abstract class ClientPortalTestCase extends RbacTestCase
{
    protected User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        $this->staff = $this->admin();

        TestResponse::macro('assertPrivateHeader', function () {
            $directives = collect(explode(',', (string) $this->headers->get('Cache-Control')))
                ->map(fn ($directive) => trim($directive))
                ->sort()
                ->values()
                ->all();

            \PHPUnit\Framework\Assert::assertSame(['max-age=0', 'must-revalidate', 'no-store', 'private'], $directives);
            \PHPUnit\Framework\Assert::assertSame('no-cache', $this->headers->get('Pragma'));
            \PHPUnit\Framework\Assert::assertSame('0', $this->headers->get('Expires'));
            \PHPUnit\Framework\Assert::assertSame('noindex, nofollow, noarchive', $this->headers->get('X-Robots-Tag'));
            \PHPUnit\Framework\Assert::assertSame('same-origin', $this->headers->get('Referrer-Policy'));

            return $this;
        });

        // The app API only marks responses private; it does not send the no-store
        // set that the web portal routes do.
        TestResponse::macro('assertCachedPrivately', function () {
            \PHPUnit\Framework\Assert::assertStringContainsString('private', (string) $this->headers->get('Cache-Control'));

            return $this;
        });
    }

    protected function customer(array $attributes = []): Customer
    {
        return Customer::factory()->create(array_merge([
            'portal_enabled' => true,
            'created_by' => $this->staff->id,
        ], $attributes));
    }

    protected function portalUser(array $customers, array $attributes = [], bool $onboarded = true): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRbacRole(Rbac::CLIENT_REPORTING_ROLE);
        $user->portalCustomers()->attach(collect($customers)->pluck('id')->all());

        if ($onboarded) {
            $this->completeOnboarding($user);
        }

        return $user->fresh();
    }

    protected function completeOnboarding(User $user): ClientProfile
    {
        return ClientProfile::create([
            'user_id' => $user->id,
            'phone' => '+91 98765 43210',
            'designation' => 'Marketing Head',
            'company_name' => $user->name . ' Co',
            'billing_email' => $user->email,
            'preferred_contact' => 'email',
            'completed_at' => now(),
        ]);
    }

    protected function project(Customer $customer, array $attributes = []): Project
    {
        return Project::create(array_merge([
            'title' => 'Client Project ' . Str::random(8),
            'description' => 'Internal project description',
            'customer_id' => $customer->id,
            'client_visible' => true,
            'client_update' => 'Client-safe progress update',
            'client_updated_at' => now(),
            'status' => 'active',
            'created_by' => $this->staff->id,
        ], $attributes));
    }

    protected function task(Project $project, string $status = 'open', array $attributes = []): Task
    {
        return Task::create(array_merge([
            'project_id' => $project->id,
            'title' => 'Internal task ' . Str::random(8),
            'description' => 'Internal task description',
            'assigned_to' => $this->staff->id,
            'assigned_by' => $this->staff->id,
            'status' => $status,
        ], $attributes));
    }

    protected function contentPost(Customer $customer, array $attributes = []): ContentPost
    {
        $brand = Brand::create([
            'customer_id' => $customer->id,
            'name' => 'Client Brand ' . Str::random(8),
            'is_active' => true,
        ]);

        return ContentPost::create(array_merge([
            'client_id' => $customer->id,
            'brand_id' => $brand->id,
            'title' => 'Client Post ' . Str::random(8),
            'post_type' => 'single_image',
            'caption' => 'Client-facing caption',
            'hashtags' => '#ClientUpdate',
            'status' => 'scheduled',
            'scheduled_at' => now()->addDay(),
            'client_visible' => true,
            'internal_notes' => 'Confidential internal notes',
            'publishing_notes' => 'Confidential publishing notes',
            'created_by' => $this->staff->id,
            'assigned_to' => $this->staff->id,
        ], $attributes));
    }

    protected function media(ContentPost $post, array $attributes = []): ContentMedia
    {
        return ContentMedia::create(array_merge([
            'content_post_id' => $post->id,
            'file_name' => 'creative.png',
            'file_path' => 'content_media/' . $post->id . '/creative.png',
            'file_size' => 4,
            'mime_type' => 'image/png',
            'media_type' => 'image',
            'uploaded_by' => $this->staff->id,
        ], $attributes));
    }
}
