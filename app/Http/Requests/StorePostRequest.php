<?php

namespace App\Http\Requests;

use App\Enums\ApprovalMode;
use App\Enums\PostStatus;
use App\Http\Requests\Concerns\ResolvesWorkspaceBrand;
use App\Models\Post;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;

class StorePostRequest extends FormRequest
{
    use ResolvesWorkspaceBrand;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', [Post::class, $this->brand()]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Step I-1.9: referenced records must belong to this client — a bare `exists:` rule would
        // accept another organization's ids.
        $clientId = $this->brandId();

        return [
            'status' => ['nullable', new Enum(PostStatus::class)],
            // Step B-1.4: client approval isn't a concept in a business workspace.
            'approval_mode' => ['nullable', new Enum(ApprovalMode::class), $this->rejectClientApprovalForBusiness()],
            'campaign_id' => ['nullable', 'integer', Rule::exists('campaigns', 'id')->where('client_id', $clientId)],
            // Step M-5.4: assignee/reviewer must be staff in this org; due_at is the internal deadline.
            'assignee_id' => ['nullable', 'integer', $this->staffRule()],
            'reviewer_id' => ['nullable', 'integer', $this->staffRule()],
            'due_at' => ['nullable', 'date'],
            'master_caption' => ['nullable', 'string'],
            'hashtags' => ['nullable', 'array'],
            'hashtags.*' => ['string'],
            'music' => ['nullable', 'array'],
            'music.id' => ['nullable', 'string', 'max:255'],
            'music.name' => ['nullable', 'string', 'max:255'],
            // Rendered as a link / audio source in the editor, so it must be a plain web URL.
            'music.preview_url' => ['nullable', 'url:http,https', 'max:2048'],
            'location' => ['nullable', 'array'],
            // Instagram only accepts a known Facebook place ID — see config/instagram_locations.php.
            'location.id' => ['nullable', Rule::in(array_column(config('instagram_locations'), 'id'))],
            'location.name' => ['nullable', 'string', 'max:255'],

            // Step CG-5.1 (B-11.1) / CG-5.2: the paid-partnership declaration, who it's with, and
            // the deal it delivers (this brand's own only — a bare `exists:` would take another's).
            'is_paid_partnership' => ['boolean'],
            'partner_name' => ['nullable', 'string', 'max:120'],
            'partner_handle' => ['nullable', 'string', 'max:64'],
            'brand_deal_id' => ['nullable', 'integer', Rule::exists('brand_deals', 'id')->where('client_id', $clientId)],

            'targets' => ['nullable', 'array'],
            'targets.*.social_account_id' => ['required', 'integer', Rule::exists('social_accounts', 'id')->where('client_id', $clientId)->whereNull('deleted_at')],
            'targets.*.scheduled_local_date' => ['nullable', 'date'],
            'targets.*.scheduled_local_time' => ['nullable', 'date_format:H:i,H:i:s'],
        ];
    }

    /**
     * Step M-5.4 — an assignee/reviewer must be an internal staff member of this organization
     * (never a client reviewer or another org's user).
     */
    private function staffRule(): Exists
    {
        return Rule::exists('users', 'id')
            ->where('org_id', (int) $this->user()->org_id)
            ->whereIn('role', ['owner', 'strategist', 'designer', 'viewer']);
    }

    /**
     * Step B-1.4 — a business workspace has no client to approve posts, so `ApprovalMode::
     * ClientRequired` is rejected for it (agencies are unaffected).
     */
    private function rejectClientApprovalForBusiness(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === ApprovalMode::ClientRequired->value && $this->user()?->organization?->isBusiness() === true) {
                $fail(__('Client approval isn’t available in this workspace.'));
            }
        };
    }
}
