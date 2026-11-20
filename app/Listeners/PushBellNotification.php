<?php

namespace App\Listeners;

use App\Contracts\PushDeliveryResult;
use App\Contracts\PushNotifier;
use App\Models\User;
use App\Notifications\DailyDigestReady;
use App\Notifications\PostPublishFailed;
use App\Notifications\StoryPublishHandoffReady;
use App\Support\Push\PushMessage;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every bell notification also buzzes the phones and browsers its recipient opted in from —
 * approvals, review requests, comments and mentions, publish failures, "posts going out soon",
 * invoices, campaigns. One listener on the `database` channel rather than a push in each of the
 * thirty-odd notifications: a bell item only exists if the user's in-app preference for that
 * category let it through, so push follows the same preferences with no second set of rules.
 *
 * A user with no subscription (every client reviewer — they cannot opt in) is a no-op. Never
 * throws: a push failure must not fail the notification job that stored the bell item.
 */
class PushBellNotification
{
    public function __construct(private readonly PushNotifier $notifier) {}

    public function handle(NotificationSent $event): void
    {
        $user = $event->notifiable;

        if ($event->channel !== 'database' || ! $user instanceof User || ! $this->notifier->isConfigured()) {
            return;
        }

        if ($this->hasItsOwnPush($event, $user)) {
            return;
        }

        try {
            $subscriptions = $user->pushSubscriptions()->get();

            if ($subscriptions->isEmpty()) {
                return;
            }

            $data = $event->notification->toArray($user);

            if (! is_string($data['title'] ?? null) || $data['title'] === '') {
                return;
            }

            $message = new PushMessage(
                title: $data['title'],
                body: (string) ($data['body'] ?? ''),
                url: is_string($data['url'] ?? null) ? $data['url'] : route('notifications.index'),
                // One lock-screen entry per bell item; a repeat of the same item replaces itself.
                tag: 'bell-'.$event->notification->id,
            );

            $delivered = 0;

            foreach ($subscriptions as $subscription) {
                $result = $this->notifier->send($subscription, $message);

                if ($result === PushDeliveryResult::Gone) {
                    $subscription->delete();
                } elseif ($result === PushDeliveryResult::Delivered) {
                    $delivered++;
                }
            }

            Log::info('Bell notification pushed', [
                'user_id' => $user->id,
                'notification' => class_basename($event->notification),
                'subscriptions' => $subscriptions->count(),
                'delivered' => $delivered,
            ]);
        } catch (Throwable $e) {
            Log::warning('Bell notification push failed', [
                'user_id' => $user->id,
                'notification' => class_basename($event->notification),
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * Skipped so nobody is buzzed twice: the Story handoff and (for business workspaces) the
     * publish failure already send a purpose-written push, and the daily digest only summarises
     * items that were each pushed when they happened.
     */
    private function hasItsOwnPush(NotificationSent $event, User $user): bool
    {
        return match (true) {
            $event->notification instanceof StoryPublishHandoffReady,
            $event->notification instanceof DailyDigestReady => true,
            $event->notification instanceof PostPublishFailed => (bool) $user->organization?->isBusiness(),
            default => false,
        };
    }
}
