<?php

namespace Tests\Feature\Push;

use App\Contracts\PushNotifier;
use App\Enums\ApprovalDecision;
use App\Enums\Role;
use App\Models\Client;
use App\Models\Organization;
use App\Models\Post;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\DailyDigestReady;
use App\Notifications\PostApprovalDecided;
use App\Notifications\PostPublishFailed;
use App\Notifications\PostWaitingForInternalReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakePushNotifier;
use Tests\TestCase;

/**
 * Every bell notification is also pushed to the recipient's opted-in devices, except the ones
 * that already send their own push or only summarise others.
 */
class PushBellNotificationTest extends TestCase
{
    use RefreshDatabase;

    private FakePushNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->notifier = new FakePushNotifier;
        $this->app->instance(PushNotifier::class, $this->notifier);
    }

    /**
     * @return array{User, Post}
     */
    private function memberWithPost(bool $business = false): array
    {
        $factory = Organization::factory();
        $org = ($business ? $factory->business() : $factory)->create();
        $client = Client::factory()->for($org, 'organization')->create();
        $user = User::factory()->for($org, 'organization')->role(Role::Owner)->create();
        $post = Post::factory()->for($org, 'organization')->for($client)->create();

        return [$user, $post];
    }

    public function test_an_approval_decision_is_pushed_to_a_browser_and_a_phone(): void
    {
        [$user, $post] = $this->memberWithPost();
        PushSubscription::factory()->for($user)->create();
        PushSubscription::factory()->for($user)->create(['platform' => 'android', 'public_key' => null, 'auth_token' => null]);

        $user->notify(new PostApprovalDecided($post, ApprovalDecision::Approved));

        $this->assertCount(2, $this->notifier->sent);
        $message = $this->notifier->sent[0]['message'];
        $this->assertSame('Post approved', $message->title);
        $this->assertSame(route('posts.edit', $post), $message->url);
        $this->assertStringStartsWith('bell-', (string) $message->tag);
    }

    public function test_a_review_request_is_pushed_and_a_gone_subscription_is_pruned(): void
    {
        [$user, $post] = $this->memberWithPost();
        $dead = PushSubscription::factory()->for($user)->create();
        $this->notifier->goneEndpoints = [$dead->endpoint];

        $user->notify(new PostWaitingForInternalReview($post));

        $this->assertCount(1, $this->notifier->sent);
        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_nothing_is_sent_without_a_subscription_or_when_push_is_off(): void
    {
        [$user, $post] = $this->memberWithPost();

        $user->notify(new PostWaitingForInternalReview($post));
        $this->assertSame([], $this->notifier->sent);

        PushSubscription::factory()->for($user)->create();
        $this->notifier->configured = false;

        $user->notify(new PostWaitingForInternalReview($post));
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_the_digest_is_not_pushed(): void
    {
        [$user] = $this->memberWithPost();
        PushSubscription::factory()->for($user)->create();

        $user->notify(new DailyDigestReady(3));

        $this->assertSame([], $this->notifier->sent);
    }

    public function test_a_publish_failure_is_pushed_for_an_agency_but_not_twice_for_a_business(): void
    {
        [$agencyUser, $agencyPost] = $this->memberWithPost();
        PushSubscription::factory()->for($agencyUser)->create();

        $agencyUser->notify(new PostPublishFailed($agencyPost));
        $this->assertCount(1, $this->notifier->sent);

        // A business workspace already gets `SendPublishFailurePushAction`'s push for this.
        [$businessUser, $businessPost] = $this->memberWithPost(business: true);
        PushSubscription::factory()->for($businessUser)->create();

        $businessUser->notify(new PostPublishFailed($businessPost));
        $this->assertCount(1, $this->notifier->sent);
    }
}
