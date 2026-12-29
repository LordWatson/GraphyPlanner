<?php

namespace Tests\Unit\Services\Publishing;

use App\Contracts\PublishAdapter;
use App\Enums\AssetType;
use App\Enums\ConnectionStatus;
use App\Enums\Platform;
use App\Enums\PlatformRolloutStage;
use App\Models\Asset;
use App\Models\Organization;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Services\Publishing\UploadPostAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use RuntimeException;
use Tests\TestCase;

class UploadPostAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_satisfies_the_publish_adapter_contract(): void
    {
        $this->assertInstanceOf(PublishAdapter::class, new UploadPostAdapter);
    }

    public function test_it_is_bound_as_the_default_publish_adapter(): void
    {
        $this->assertInstanceOf(UploadPostAdapter::class, app(PublishAdapter::class));
    }

    /**
     * Upload-Post's `/upload`/`/upload_photos` endpoints require multipart/form-data (spec §7
     * bugfix), so the faked request body is a list of `['name' => ..., 'contents' => ...]` parts
     * rather than a plain associative array — this collects them back into `name => [values]` so
     * assertions read naturally regardless of how many times a name (e.g. `photos[]`) repeats.
     *
     * @return array<string, array<int, string>>
     */
    private static function multipartFieldsByName($request): array
    {
        $fields = [];

        foreach ($request->data() as $part) {
            $fields[$part['name']][] = $part['contents'];
        }

        return $fields;
    }

    public function test_linkedin_publish_sends_only_caption_media_and_schedule(): void
    {
        Http::fake([
            '*/upload_photos' => Http::response(['request_id' => 'up-123'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::LinkedIn,
            'external_account_id' => 'ext-acct-1',
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'master_caption' => 'Hello world',
            // Post::booted() normalizes any leading "#" on save, so this is stored/sent as 'graphy'.
            'hashtags' => ['#graphy'],
        ]);
        $asset = Asset::factory()->create(['client_id' => $post->client_id, 'url' => 'https://cdn.test/media.jpg']);
        $post->assets()->attach($asset);
        PostTarget::factory()->create([
            'post_id' => $post->id,
            'social_account_id' => $account->id,
            'scheduled_at_utc' => '2030-10-01 12:00:00',
        ]);
        $post->load('targets', 'assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(function ($request) use ($account) {
            $fields = self::multipartFieldsByName($request);

            // `title` itself now carries the appended hashtag text (per
            // applyHashtagCaptionOverride()), so it's no longer just the bare caption.
            return $request->url() === 'https://api.upload-post.com/api/upload_photos'
                && $request->hasHeader('Authorization', 'Apikey org-secret-key')
                && $request->isMultipart()
                && $fields['user'] === [$account->fresh()->upload_post_profile]
                && $fields['title'] === ["Hello world\n\n#graphy"]
                && $fields['platform[]'] === [Platform::LinkedIn->value]
                && $fields['photos[]'] === ['https://cdn.test/media.jpg']
                && $fields['hashtags[]'] === ['graphy']
                && $fields['scheduled_date'] === ['2030-10-01T12:00:00+00:00']
                && ! array_key_exists('location_id', $fields)
                && ! array_key_exists('tiktok_music_id', $fields);
        });

        $result = $results->first();
        $this->assertTrue($result->ok);
        $this->assertSame($account->id, $result->accountId);
        $this->assertSame('up-123', $result->externalPostId);
        $this->assertContains('photos', $result->sentFields);
        $this->assertContains('scheduled_date', $result->sentFields);
    }

    /**
     * Regression: the real publish path (PublishPostTargetJob) hands the adapter a SocialAccount
     * pulled fresh from the DB without its `organization` relation loaded. With lazy loading
     * disabled, `baseRequest()` reading `$account->organization` for the API key threw a
     * LazyLoadingViolationException, which surfaced to the user as a per-channel publish error
     * ("… Attempted to lazy load [organization] on model [App\Models\SocialAccount] …"). The
     * adapter must load the relation itself and publish normally.
     */
    public function test_publish_loads_the_organization_when_the_account_relation_is_not_eager_loaded(): void
    {
        Http::fake([
            '*/upload_photos' => Http::response(['request_id' => 'up-reg'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::LinkedIn,
            'external_account_id' => 'ext-acct-1',
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'master_caption' => 'Hello world',
        ]);
        $asset = Asset::factory()->create(['client_id' => $post->client_id, 'url' => 'https://cdn.test/media.jpg']);
        $post->assets()->attach($asset);
        PostTarget::factory()->create([
            'post_id' => $post->id,
            'social_account_id' => $account->id,
            'scheduled_at_utc' => '2030-10-01 12:00:00',
        ]);
        $post->load('targets', 'assets');

        // Fetch the account fresh so `organization` is NOT loaded, exactly as the publish job does.
        $freshAccount = SocialAccount::findOrFail($account->id);
        $this->assertFalse($freshAccount->relationLoaded('organization'));

        $result = (new UploadPostAdapter)->publish($post, new Collection([$freshAccount]))->first();

        $this->assertTrue($result->ok);
        $this->assertSame('up-reg', $result->externalPostId);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Apikey org-secret-key'));
    }

    public function test_instagram_publish_maps_location_media_type_and_audio(): void
    {
        Http::fake([
            '*/upload' => Http::response(['request_id' => 'up-ig'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::Instagram,
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'location' => ['id' => 'loc-42', 'name' => 'Studio'],
            'music' => ['name' => 'Some Song'],
        ]);
        $asset = Asset::factory()->create([
            'client_id' => $post->client_id,
            'type' => AssetType::Video,
            'url' => 'https://cdn.test/reel.mp4',
        ]);
        $post->assets()->attach($asset);
        $post->load('assets');

        (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(function ($request) {
            $fields = self::multipartFieldsByName($request);

            return $request->isMultipart()
                && $fields['location_id'] === ['loc-42']
                && $fields['media_type'] === ['REELS']
                && $fields['audio_name'] === ['Some Song']
                && ! array_key_exists('instagram_audio_id', $fields);
        });
    }

    /**
     * Regression test: Upload-Post has no generic `hashtags` upload parameter for any platform, so
     * the plain `hashtags`/`hashtags[]` field sent for every platform was silently ignored by the
     * vendor and hashtags never appeared on the published Instagram post, even though the caption
     * and media worked as expected. Hashtags must instead be appended (as literal `#tag` text) to
     * the caption sent via the Instagram-specific `instagram_title` field.
     */
    public function test_instagram_publish_appends_hashtags_to_the_instagram_caption(): void
    {
        Http::fake([
            '*/upload' => Http::response(['request_id' => 'up-ig-hashtags'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::Instagram,
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'master_caption' => 'Hello world',
            // Post::booted() normalizes any leading "#" on save, so this is stored as 'graphy'/'launch'.
            'hashtags' => ['#graphy', 'launch'],
        ]);
        $asset = Asset::factory()->create([
            'client_id' => $post->client_id,
            'type' => AssetType::Video,
            'url' => 'https://cdn.test/reel.mp4',
        ]);
        $post->assets()->attach($asset);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(function ($request) {
            $fields = self::multipartFieldsByName($request);

            return $fields['title'] === ["Hello world\n\n#graphy #launch"]
                && $fields['instagram_title'] === ["Hello world\n\n#graphy #launch"]
                // Upload-Post's docs explicitly say the generic `description` field is ignored
                // for Instagram, so it must not be sent for this platform.
                && ! array_key_exists('description', $fields);
        });

        $this->assertContains('instagram_title', $results->first()->sentFields);
        $this->assertNotContains('description', $results->first()->sentFields);
    }

    /**
     * Regression test: the Instagram-only hashtag-append fix left TikTok/LinkedIn/Facebook with
     * no working hashtags at all, since Upload-Post has no generic `hashtags` upload parameter for
     * any platform — only Instagram's caption carried the appended `#tag` text. Per Upload-Post's
     * docs, TikTok/Facebook/LinkedIn actually render the generic `description` field (not
     * `[platform]_title`) as the post's visible body text, so both must carry the caption+hashtags.
     */
    public function test_tiktok_facebook_and_linkedin_publish_append_hashtags_to_their_own_title_override(): void
    {
        Http::fake([
            '*/upload_text' => Http::response(['request_id' => 'up-hashtags'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);

        foreach ([
            [Platform::TikTok, 'tiktok_title'],
            [Platform::Facebook, 'facebook_title'],
            [Platform::LinkedIn, 'linkedin_title'],
        ] as [$platform, $titleField]) {
            $account = SocialAccount::factory()->for($organization, 'organization')->create([
                'platform' => $platform,
            ]);
            $post = Post::factory()->create([
                'client_id' => $account->client_id,
                'master_caption' => 'Hello world',
                'hashtags' => ['#graphy', 'launch'],
            ]);
            $post->load('assets');

            $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

            Http::assertSent(function ($request) use ($titleField) {
                $data = $request->data();

                return ($data['title'] ?? null) === "Hello world\n\n#graphy #launch"
                    && ($data[$titleField] ?? null) === "Hello world\n\n#graphy #launch"
                    && ($data['description'] ?? null) === "Hello world\n\n#graphy #launch";
            });

            $this->assertContains($titleField, $results->first()->sentFields);
            $this->assertContains('description', $results->first()->sentFields);
        }
    }

    /**
     * Regression test: a photo asset stored on our own `public` disk previously had its `url`
     * sent to Upload-Post as a plain field, which is unreachable when APP_URL is a local-only dev
     * domain (e.g. `*.test`) — the vendor rejected the request with a generic "Photo files or
     * URLs are required" error. The file's actual bytes must be attached as a multipart file part
     * instead, and the (redundant/unreachable) `photos` URL field must not also be sent.
     */
    public function test_a_locally_stored_photo_asset_is_attached_as_a_file_instead_of_a_url(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('assets/photo.jpg', 'fake-image-bytes');

        Http::fake([
            '*/upload_photos' => Http::response(['request_id' => 'up-local'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::LinkedIn,
        ]);
        $post = Post::factory()->create(['client_id' => $account->client_id]);
        $asset = Asset::factory()->uploaded()->create([
            'client_id' => $post->client_id,
            'type' => AssetType::Image,
            'path' => 'assets/photo.jpg',
            'url' => 'http://graphy-planner.test/storage/assets/photo.jpg',
        ]);
        $post->assets()->attach($asset);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(function ($request) {
            $fields = self::multipartFieldsByName($request);

            return $request->isMultipart()
                && $fields['photos[]'] === ['fake-image-bytes']
                && ! array_key_exists('photos', $fields);
        });

        $this->assertTrue($results->first()->ok);
    }

    public function test_tiktok_publish_maps_music_id_and_location_and_skips_ai_flag(): void
    {
        Http::fake([
            '*/upload_text' => Http::response(['request_id' => 'up-tt'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::TikTok,
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'music' => ['id' => 'music-9'],
            'location' => ['name' => 'Berlin'],
        ]);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $data['tiktok_music_id'] === 'music-9'
                && $data['location'] === 'Berlin';
        });

        $this->assertContains('is_ai_generated', $results->first()->skippedFields);
    }

    public function test_connect_account_returns_the_vendor_access_url(): void
    {
        Http::fake([
            '*/uploadposts/oauth/*' => Http::response(['authorize_url' => 'https://upload-post.test/connect/abc']),
            '*/uploadposts/users' => Http::response(['success' => true], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'external_account_id' => 'ext-acct-1',
        ]);

        $url = (new UploadPostAdapter)->connectAccount($account);

        $this->assertSame('https://upload-post.test/connect/abc', $url);
        // The profile is the client's, not the vendor's own account id (which cost a plan
        // profile per network until `EnsurePublishProfileAction`).
        $profile = $account->fresh()->upload_post_profile;
        $this->assertSame("alima-client-{$account->client_id}", Str::beforeLast((string) $profile, '-'));

        Http::assertSent(function ($request) use ($profile) {
            return $request->url() === 'https://api.upload-post.com/api/uploadposts/users'
                && $request->hasHeader('Authorization', 'Apikey org-secret-key')
                && $request['username'] === $profile;
        });
        Http::assertSent(function ($request) use ($account, $profile) {
            return $request->url() === 'https://api.upload-post.com/api/uploadposts/oauth/'.str_replace('_', '-', $account->platform->spec()->vendor).'/start'
                && $request->hasHeader('Authorization', 'Apikey org-secret-key')
                && $request['profile'] === $profile
                && str_contains((string) $request['redirect_url'], (string) $account->id);
        });
    }

    public function test_connect_account_creates_the_profile_when_it_does_not_exist_yet(): void
    {
        Http::fake([
            '*/uploadposts/oauth/*' => Http::response(['authorize_url' => 'https://upload-post.test/connect/abc']),
            '*/uploadposts/users' => Http::response(['success' => true, 'message' => 'Profile created'], 201),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'external_account_id' => 'ext-acct-1',
        ]);

        $url = (new UploadPostAdapter)->connectAccount($account);

        $this->assertSame('https://upload-post.test/connect/abc', $url);
    }

    public function test_connect_account_treats_an_already_existing_profile_as_success(): void
    {
        Http::fake([
            '*/uploadposts/oauth/*' => Http::response(['authorize_url' => 'https://upload-post.test/connect/abc']),
            '*/uploadposts/users' => Http::response(['success' => false, 'error' => 'Profile already exists', 'error_code' => 'PROFILE_ALREADY_EXISTS'], 409),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'external_account_id' => 'ext-acct-1',
        ]);

        $url = (new UploadPostAdapter)->connectAccount($account);

        $this->assertSame('https://upload-post.test/connect/abc', $url);
    }

    /**
     * Regression: the vendor reports this as `{"success": false, "message": "Username already in
     * use"}`, which matched none of the fields we were checking — so the *second* account of a
     * client, the first one to reuse its shared profile, could never be connected.
     */
    public function test_connect_account_treats_a_username_already_in_use_as_success(): void
    {
        Http::fake([
            '*/uploadposts/oauth/*' => Http::response(['authorize_url' => 'https://upload-post.test/connect/abc']),
            '*/uploadposts/users' => Http::response(['success' => false, 'message' => 'Username already in use'], 400),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $instagram = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::Instagram,
        ]);
        $tiktok = SocialAccount::factory()->create([
            'client_id' => $instagram->client_id,
            'org_id' => $instagram->org_id,
            'platform' => Platform::TikTok,
        ]);

        $adapter = new UploadPostAdapter;

        $this->assertSame('https://upload-post.test/connect/abc', $adapter->connectAccount($instagram));
        $this->assertSame('https://upload-post.test/connect/abc', $adapter->connectAccount($tiktok));

        // Both linked into the one profile the first connect created.
        $this->assertSame($instagram->fresh()->upload_post_profile, $tiktok->fresh()->upload_post_profile);
    }

    public function test_connect_account_throws_when_profile_creation_fails_for_another_reason(): void
    {
        Http::fake([
            '*/uploadposts/users' => Http::response(['success' => false, 'error' => 'Profile limit reached', 'error_code' => 'PROFILE_LIMIT_REACHED'], 422),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create();

        $this->expectException(RuntimeException::class);

        (new UploadPostAdapter)->connectAccount($account);
    }

    public function test_connect_account_throws_when_the_vendor_rejects_the_request(): void
    {
        Http::fake([
            '*/uploadposts/users' => Http::response(['success' => true], 200),
            '*/uploadposts/oauth/*' => Http::response(['error' => 'Invalid key'], 401),
            '*/uploadposts/users/generate-jwt' => Http::response(['error' => 'Invalid key'], 401),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'bad-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create();

        $this->expectException(RuntimeException::class);

        (new UploadPostAdapter)->connectAccount($account);
    }

    public function test_connect_account_falls_back_to_the_branded_hosted_page_when_direct_connect_is_unavailable(): void
    {
        Http::fake([
            '*/uploadposts/oauth/*' => Http::response(['success' => false, 'message' => 'Not available'], 404),
            '*/uploadposts/users/generate-jwt' => Http::response(['access_url' => 'https://upload-post.test/connect/hosted'], 200),
            '*/uploadposts/users' => Http::response(['success' => true], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::Instagram]);

        $this->assertSame('https://upload-post.test/connect/hosted', (new UploadPostAdapter)->connectAccount($account));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/generate-jwt')
            && $request['platforms'] === ['instagram']
            && str_contains((string) $request['connect_title'], 'Instagram')
            && $request['show_calendar'] === false
            && str_contains((string) $request['redirect_url'], (string) $account->id));
    }

    public function test_handle_callback_leaves_the_account_alone_when_the_user_cancelled(): void
    {
        $account = SocialAccount::factory()->create(['connection_status' => ConnectionStatus::NotConnected]);

        $connected = (new UploadPostAdapter)->handleCallback([
            'social_account_id' => $account->id,
            'connect_status' => 'cancelled',
        ]);

        $this->assertFalse($connected);
        $this->assertSame(ConnectionStatus::NotConnected, $account->fresh()->connection_status);
    }

    public function test_handle_callback_persists_the_external_profile_id_and_connects_the_account(): void
    {
        $account = SocialAccount::factory()->create(['connection_status' => ConnectionStatus::NotConnected]);

        (new UploadPostAdapter)->handleCallback([
            'social_account_id' => $account->id,
            'profile' => 'vendor-profile-123',
        ]);

        $account->refresh();
        $this->assertSame('vendor-profile-123', $account->external_profile_id);
        $this->assertSame(ConnectionStatus::Connected, $account->connection_status);
        $this->assertNotNull($account->connected_at);
    }

    public function test_health_reads_the_accounts_platform_slot_on_its_profile(): void
    {
        Config::set('publishing.http.retries', 0);
        Http::fake(['*/uploadposts/users' => Http::response(['success' => true, 'profiles' => [
            ['username' => 'other', 'social_accounts' => ['instagram' => '']],
            ['username' => 'alima-client-1', 'social_accounts' => ['instagram' => ['username' => 'brand'], 'tiktok' => '']],
        ]])]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $linked = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::Instagram, 'upload_post_profile' => 'alima-client-1']);
        $unlinked = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::TikTok, 'upload_post_profile' => 'alima-client-1']);
        $unknownProfile = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::Instagram, 'upload_post_profile' => 'missing']);
        $noProfile = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::Instagram, 'upload_post_profile' => null]);

        $adapter = new UploadPostAdapter;
        $this->assertTrue($adapter->health($linked));
        $this->assertFalse($adapter->health($unlinked));
        $this->assertNull($adapter->health($unknownProfile));
        $this->assertNull($adapter->health($noProfile));
    }

    public function test_health_is_unknown_not_unhealthy_when_the_vendor_call_fails(): void
    {
        Config::set('publishing.http.retries', 0);
        Http::fake(['*/uploadposts/users' => Http::response(['message' => 'Too many requests'], 429)]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::Instagram, 'upload_post_profile' => 'alima-client-1']);

        $this->assertNull((new UploadPostAdapter)->health($account));
    }

    public function test_handle_callback_clears_a_stale_health_error_left_by_an_earlier_sweep(): void
    {
        // An earlier health sweep (Step 1.6) flagged the account; reconnecting must wipe that red
        // line so the Accounts tab doesn't show "no longer accepts this connection" next to a
        // green "connected" pill.
        $account = SocialAccount::factory()->create([
            'connection_status' => ConnectionStatus::TokenExpired,
            'last_health_error' => 'The publishing service no longer accepts this connection. Reconnect the account.',
            'token_expiry_warning' => SocialAccount::TOKEN_EXPIRED,
        ]);

        (new UploadPostAdapter)->handleCallback([
            'social_account_id' => $account->id,
            'profile' => 'vendor-profile-123',
        ]);

        $account->refresh();
        $this->assertSame(ConnectionStatus::Connected, $account->connection_status);
        $this->assertNull($account->last_health_error);
        $this->assertNull($account->token_expiry_warning);
    }

    public function test_handle_callback_is_a_no_op_when_the_social_account_id_is_missing(): void
    {
        $account = SocialAccount::factory()->create(['connection_status' => ConnectionStatus::NotConnected]);

        (new UploadPostAdapter)->handleCallback(['profile' => 'vendor-profile-123']);

        $account->refresh();
        $this->assertSame(ConnectionStatus::NotConnected, $account->connection_status);
    }

    public function test_publish_returns_a_failed_target_result_when_the_vendor_rejects_the_request(): void
    {
        Http::fake([
            '*/upload_text' => Http::response(['error' => 'Invalid caption'], 422),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::Facebook,
        ]);
        $post = Post::factory()->create(['client_id' => $account->client_id]);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        $result = $results->first();
        $this->assertFalse($result->ok);
        $this->assertSame('Invalid caption', $result->error);
        $this->assertNull($result->externalPostId);
    }

    public function test_check_status_returns_a_resolved_target_result_using_the_matching_platform_result(): void
    {
        Http::fake([
            '*/uploadposts/status*' => Http::response([
                'job_id' => 'job-123',
                'status' => 'completed',
                'results' => [
                    ['platform' => 'linkedin', 'success' => true, 'message' => 'Published'],
                ],
            ], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::LinkedIn]);

        $result = (new UploadPostAdapter)->checkStatus($account, 'job-123');

        $this->assertNotNull($result);
        $this->assertTrue($result->ok);
        $this->assertSame('job-123', $result->externalPostId);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.upload-post.com/api/uploadposts/status')
            && $request['job_id'] === 'job-123'
            && $request['request_id'] === 'job-123'
            && $request->hasHeader('Authorization', 'Apikey org-secret-key'));
    }

    public function test_check_status_returns_a_failed_target_result_when_the_matching_platform_result_failed(): void
    {
        Http::fake([
            '*/uploadposts/status*' => Http::response([
                'status' => 'completed',
                'results' => [
                    ['platform' => 'linkedin', 'success' => false, 'message' => 'Rejected by platform'],
                ],
            ], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::LinkedIn]);

        $result = (new UploadPostAdapter)->checkStatus($account, 'job-123');

        $this->assertNotNull($result);
        $this->assertFalse($result->ok);
        $this->assertSame('Rejected by platform', $result->error);
    }

    public function test_check_status_falls_back_to_the_top_level_status_when_no_platform_result_matches(): void
    {
        Http::fake([
            '*/uploadposts/status*' => Http::response(['status' => 'failed', 'message' => 'Upload appears to have failed'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create(['platform' => Platform::LinkedIn]);

        $result = (new UploadPostAdapter)->checkStatus($account, 'job-123');

        $this->assertNotNull($result);
        $this->assertFalse($result->ok);
        $this->assertSame('Upload appears to have failed', $result->error);
    }

    public function test_check_status_returns_null_while_still_processing(): void
    {
        Http::fake([
            '*/uploadposts/status*' => Http::response(['status' => 'processing'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create();

        $this->assertNull((new UploadPostAdapter)->checkStatus($account, 'job-123'));
    }

    public function test_check_status_returns_null_when_the_vendor_reports_not_found(): void
    {
        Http::fake([
            '*/uploadposts/status*' => Http::response(['status' => 'not_found'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create();

        $this->assertNull((new UploadPostAdapter)->checkStatus($account, 'job-123'));
    }

    /**
     * Step 1.7 — a disabled rollout stage must never reach the vendor at all: `publish()`
     * returns a failed `TargetResult` explaining why, without any HTTP call.
     */
    public function test_publish_returns_a_failed_target_result_without_calling_the_vendor_when_the_stage_is_disabled(): void
    {
        Http::fake();

        Config::set('publishing.rollout.'.PlatformRolloutStage::TikTok->value, false);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::TikTok,
        ]);
        $post = Post::factory()->create(['client_id' => $account->client_id]);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        $result = $results->first();
        $this->assertFalse($result->ok);
        $this->assertStringContainsString('TikTok', $result->error);
        $this->assertStringContainsString('not yet enabled', $result->error);
        Http::assertNothingSent();
    }

    public function test_publish_calls_the_vendor_when_the_stage_is_enabled(): void
    {
        Http::fake([
            '*/upload_text' => Http::response(['request_id' => 'up-enabled'], 200),
        ]);

        Config::set('publishing.rollout.'.PlatformRolloutStage::TikTok->value, true);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::TikTok,
        ]);
        $post = Post::factory()->create(['client_id' => $account->client_id]);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        $this->assertTrue($results->first()->ok);
        Http::assertSentCount(1);
    }

    /**
     * The post's per-channel format is applied to locally stored images before they're sent, so
     * what publishes matches the editor preview: a 16:9 photo set to Instagram 1:1 goes out square,
     * cut around its saved focus point.
     */
    public function test_a_local_image_is_cropped_to_the_channel_format_before_it_is_sent(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('assets/wide.jpg', (string) ImageManager::gd()->create(1600, 900)->fill('205557')->toJpeg());

        Http::fake([
            '*/upload_photos' => Http::response(['request_id' => 'up-crop'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::Instagram,
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'media_format' => ['instagram' => '1:1'],
        ]);
        $asset = Asset::factory()->uploaded()->create([
            'client_id' => $post->client_id,
            'type' => AssetType::Image,
            'mime_type' => 'image/jpeg',
            'path' => 'assets/wide.jpg',
        ]);
        $post->assets()->attach($asset, ['crop_x' => 0.2, 'crop_y' => 0.5, 'crop_zoom' => 1]);
        $post->load('assets');

        $results = (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(function ($request) {
            $photos = self::multipartFieldsByName($request)['photos[]'] ?? [];
            $image = ImageManager::gd()->read($photos[0]);

            return count($photos) === 1 && $image->width() === 900 && $image->height() === 900;
        });
        $this->assertTrue($results->first()->ok);
    }

    /**
     * LinkedIn has no API label for AI media and reads the C2PA credentials embedded in the
     * original, so an AI-generated image is never re-encoded for it — even with a format set.
     */
    public function test_an_ai_generated_image_goes_to_linkedin_uncropped(): void
    {
        Storage::fake('public');
        $original = (string) ImageManager::gd()->create(1600, 900)->fill('205557')->toJpeg();
        Storage::disk('public')->put('assets/ai.jpg', $original);

        Http::fake([
            '*/upload_photos' => Http::response(['request_id' => 'up-ai'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::LinkedIn,
        ]);
        $post = Post::factory()->create([
            'client_id' => $account->client_id,
            'media_format' => ['linkedin' => '1:1'],
        ]);
        $asset = Asset::factory()->uploaded()->create([
            'client_id' => $post->client_id,
            'type' => AssetType::Image,
            'mime_type' => 'image/jpeg',
            'path' => 'assets/ai.jpg',
            'is_ai_generated' => true,
        ]);
        $post->assets()->attach($asset);
        $post->load('assets');

        (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(fn ($request) => (self::multipartFieldsByName($request)['photos[]'] ?? []) === [$original]);
    }

    /**
     * `Original` on Facebook (the default) leaves the upload exactly as it is.
     */
    public function test_an_original_format_sends_the_file_untouched(): void
    {
        Storage::fake('public');
        $original = (string) ImageManager::gd()->create(1600, 900)->fill('205557')->toJpeg();
        Storage::disk('public')->put('assets/original.jpg', $original);

        Http::fake([
            '*/upload_photos' => Http::response(['request_id' => 'up-orig'], 200),
        ]);

        $organization = Organization::factory()->create(['upload_post_key' => 'org-secret-key']);
        $account = SocialAccount::factory()->for($organization, 'organization')->create([
            'platform' => Platform::Facebook,
        ]);
        $post = Post::factory()->create(['client_id' => $account->client_id]);
        $asset = Asset::factory()->uploaded()->create([
            'client_id' => $post->client_id,
            'type' => AssetType::Image,
            'mime_type' => 'image/jpeg',
            'path' => 'assets/original.jpg',
        ]);
        $post->assets()->attach($asset, ['crop_x' => 0, 'crop_y' => 0, 'crop_zoom' => 2]);
        $post->load('assets');

        (new UploadPostAdapter)->publish($post, new Collection([$account]));

        Http::assertSent(fn ($request) => (self::multipartFieldsByName($request)['photos[]'] ?? []) === [$original]);
    }
}
