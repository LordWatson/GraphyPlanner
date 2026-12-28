<?php

namespace App\Services\Publishing;

use App\Contracts\MusicProvider;
use App\Contracts\PublishCredentials;
use App\Enums\ConnectionStatus;
use App\Enums\Platform;
use App\Exceptions\Publishing\MusicProviderUnavailableException;
use App\Models\SocialAccount;
use App\Support\Publishing\MusicTrack;
use App\Support\Publishing\VendorHttp;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MusicProvider implementation for Upload-Post's sound catalogs (Step 1.8.2), both scoped to a
 * connected profile of that platform:
 * - TikTok: `GET /uploadposts/tiktok/music/search` — the cached commercial-music trending charts
 *   (https://docs.upload-post.com/api/search-tiktok-music).
 * - Instagram: `GET /uploadposts/instagram/audio` — Instagram's licensed-music library, proxied by
 *   Upload-Post so no Meta app of our own is needed (https://docs.upload-post.com/api/instagram-audio).
 *   The returned `audio_id` is what `UploadPostAdapter` sends as `instagram_audio_id` (Reels only).
 *
 * `MusicProvider::search()`/`find()` (Step 1.8.1) carry no `SocialAccount`/organization parameter,
 * but the vendor's `profile` query param needs a connected account — so the org is resolved from
 * the authenticated user (`$request->user()->organization`, see `.junie/modules/settings.md`), and
 * the profile from that org's first connected account on the platform.
 */
class UploadPostMusicProvider implements MusicProvider
{
    /** Vendor search endpoint and the response key holding the tracks, per supported platform. */
    private const CATALOGS = [
        'tiktok' => ['path' => '/uploadposts/tiktok/music/search', 'list' => 'tracks', 'label' => 'TikTok'],
        'instagram' => ['path' => '/uploadposts/instagram/audio', 'list' => 'audio', 'label' => 'Instagram'],
    ];

    public function __construct(
        private readonly ?string $baseUrl = null,
    ) {}

    /**
     * @return Collection<int, MusicTrack>
     */
    public function search(string $query, Platform $platform, ?SocialAccount $account = null): Collection
    {
        if (! isset(self::CATALOGS[$platform->value])) {
            Log::info('Upload-Post music search skipped: platform not supported', [
                'platform' => $platform->value,
            ]);

            return new Collection;
        }

        // Both catalogs answer with their trending tracks when `q` is left out.
        return $this->fetchTracks($platform, $query === '' ? [] : ['q' => $query], $account)
            ->map(fn (array $track): MusicTrack => $this->toMusicTrack($track, $platform));
    }

    public function find(string $id, Platform $platform): ?MusicTrack
    {
        if (! isset(self::CATALOGS[$platform->value])) {
            Log::info('Upload-Post music lookup skipped: platform not supported', [
                'platform' => $platform->value,
            ]);

            return null;
        }

        // Instagram looks a track up by `audio_id`. TikTok has no "get track by id" endpoint, so
        // the closest lookup is the cached trending charts `search()` draws from, matched on `id`.
        $tracks = $this->fetchTracks($platform, $platform === Platform::Instagram ? ['audio_id' => $id] : [])
            ->map(fn (array $track): MusicTrack => $this->toMusicTrack($track, $platform));

        return $tracks->first(fn (MusicTrack $track): bool => $track->id === $id);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, array<string, mixed>>
     */
    private function fetchTracks(Platform $platform, array $params, ?SocialAccount $preferred = null): Collection
    {
        $catalog = self::CATALOGS[$platform->value];
        $label = $catalog['label'];
        $account = $preferred?->platform === $platform && $preferred->connection_status === ConnectionStatus::Connected
            ? $preferred
            : $this->connectedAccount($platform);

        if ($account === null) {
            Log::warning('Upload-Post music search skipped: no connected account for the current organization', [
                'platform' => $platform->value,
            ]);

            throw new MusicProviderUnavailableException("Connect your {$label} account before searching for music.");
        }

        $username = app(PublishCredentials::class)->profileFor($account);

        Log::info('Searching Upload-Post music catalog', [
            'platform' => $platform->value,
            'social_account_id' => $account->id,
            'params' => $params,
        ]);

        try {
            $response = $this->client($account)->get($catalog['path'], [
                'profile' => $username,
                ...$params,
            ]);
        } catch (Throwable $e) {
            Log::error('Upload-Post music search request failed', [
                'platform' => $platform->value,
                'social_account_id' => $account->id,
                'error' => $e->getMessage(),
            ]);

            throw new MusicProviderUnavailableException("Unable to reach the {$label} music catalog right now.", previous: $e);
        }

        if (! $response->successful()) {
            Log::warning('Upload-Post music search rejected', [
                'platform' => $platform->value,
                'social_account_id' => $account->id,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $vendorMessage = $response->json('message');

            $errorCode = (string) $response->json('error_code');

            throw new MusicProviderUnavailableException(match (true) {
                str_ends_with($errorCode, '_reconnect_required') => "Your {$label} connection needs to be re-authenticated before you can search for music.",
                // The account's profile is not on the Upload-Post account behind this API key.
                $errorCode === 'profile_not_found' => "This {$label} account isn't linked to your Upload-Post account. Reconnect it from the client's social accounts.",
                default => $vendorMessage ?: "The {$label} music catalog rejected the request.",
            });
        }

        return collect($response->json($catalog['list']) ?? []);
    }

    /**
     * @param  array<string, mixed>  $track
     */
    private function toMusicTrack(array $track, Platform $platform): MusicTrack
    {
        return new MusicTrack(
            id: (string) ($track['audio_id'] ?? $track['id'] ?? ''),
            name: (string) ($track['title'] ?? ''),
            artist: $track['display_artist'] ?? $track['artist'] ?? null,
            // Instagram: a temporary audio file when Meta gives one, else the audio's Instagram page.
            previewUrl: $track['preview_url'] ?? $track['download_url'] ?? $track['on_platform_audio_preview_link'] ?? null,
            platform: $platform,
        );
    }

    /**
     * The current user's organization's first connected account on the platform — the vendor's
     * `profile` param must belong to an account Upload-Post can query the catalog for.
     */
    private function connectedAccount(Platform $platform): ?SocialAccount
    {
        $organization = Auth::user()?->organization;

        if ($organization === null) {
            return null;
        }

        return SocialAccount::query()
            ->where('org_id', $organization->id)
            ->where('platform', $platform)
            ->where('connection_status', ConnectionStatus::Connected)
            ->first();
    }

    private function client(SocialAccount $account): PendingRequest
    {
        // Step B-5.1: byo (the org's own key) or managed (Alima's platform key), via the contract.
        $apiKey = app(PublishCredentials::class)->apiKeyFor($account);

        return VendorHttp::forReads(Http::baseUrl($this->baseUrl())
            ->withHeaders(['Authorization' => 'Apikey '.$apiKey])
            ->acceptJson());
    }

    private function baseUrl(): string
    {
        return $this->baseUrl ?? config('services.upload_post.base_url', 'https://api.upload-post.com/api');
    }
}
