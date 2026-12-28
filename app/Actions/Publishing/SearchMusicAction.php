<?php

namespace App\Actions\Publishing;

use App\Contracts\MusicProvider;
use App\Enums\ConnectionStatus;
use App\Enums\Platform;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Support\Publishing\MusicTrack;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Step 1.8.3 — the thin seam a controller calls to search the music/sound catalog for a given
 * platform. Delegates entirely to App\Contracts\MusicProvider::search() (bound to
 * UploadPostMusicProvider as of Step 1.8.2) so the controller never talks to the vendor directly.
 * A single read call against the provider, so no DB transaction is needed here.
 */
class SearchMusicAction
{
    public function __construct(private readonly MusicProvider $provider) {}

    /**
     * @return Collection<int, MusicTrack>
     */
    public function __invoke(string $query, Platform $platform, ?Post $post = null): Collection
    {
        // Search through the account the post is going to, so one client's broken connection
        // never blocks another client's post. A channel picked but not saved yet has no target,
        // so fall back to the post's client's most recently connected account.
        $account = $post?->targets()->with('socialAccount')->get()
            ->map->socialAccount
            ->first(fn ($account) => $account?->platform === $platform)
            ?? ($post === null ? null : SocialAccount::query()
                ->where('client_id', $post->client_id)
                ->where('platform', $platform)
                ->where('connection_status', ConnectionStatus::Connected)
                ->latest('updated_at')
                ->first());

        Log::info('SearchMusicAction: searching music provider', [
            'platform' => $platform->value,
            'post_id' => $post?->id,
            'social_account_id' => $account?->id,
        ]);

        $results = $this->provider->search($query, $platform, $account);

        Log::info('SearchMusicAction: music provider search completed', [
            'platform' => $platform->value,
            'count' => $results->count(),
        ]);

        return $results;
    }
}
