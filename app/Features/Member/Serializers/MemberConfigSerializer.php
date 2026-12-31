<?php

namespace App\Features\Member\Serializers;

use App\Features\AiAccount\AiAccountSettings;
use App\Features\Block\BlockLookup;
use App\Features\Diary\DiaryVisibility;
use App\Features\Home\Queries\YearReview;
use App\Features\Member\ExternalAccounts;
use App\Features\PasswordHelp\PasswordHelp;
use App\Features\Profile\ProfilePageVisibility;
use App\Files\ImageProcessor;
use App\Mcp\OAuth\ConnectGuide;
use App\Mcp\OAuth\Connections;
use App\Models\Member;
use App\Support\Autoplay;
use App\Support\Feature;
use App\Support\LookBackPosts;
use App\Support\SiteMail;
use App\Support\Surface;
use App\Support\SurfaceResolver;
use App\Support\Visibility;

/**
 * Labels and descriptions are translation keys, run through `t()` on the client; locale labels are
 * autonyms rendered verbatim.
 */
class MemberConfigSerializer
{
    /** @return array<string, mixed> */
    public static function form(Member $member, Surface $currentSurface, AiAccountSettings $aiSettings): array
    {
        $form = [
            'email' => [
                'value' => (string) $member->email,
                'reached' => $member->isReachedByMail(),
                // The new address has to answer a mail.
                'changeable' => SiteMail::enabled(),
            ],
            'loginId' => $member->login_id,
            'hasPassword' => filled($member->getAuthPassword()),
            'passwordHelp' => PasswordHelp::hasPage($member),
            // Status only; secret material stays on the MFA detail page's own serializer.
            'mfa' => [
                'enabled' => $member->hasEnabledTwoFactorAuthentication(),
            ],
            'passkeys' => [
                'count' => $member->passkeys()->count(),
            ],
            'blockList' => BlockLookup::listOfferedTo($member),
            'locale' => [
                'value' => app()->getLocale(),
                'options' => [
                    ['value' => 'ja', 'label' => '日本語'],
                    ['value' => 'en', 'label' => 'English'],
                ],
            ],
        ];

        // The audience default is offered only while diaries are, since its POST target is gated too.
        if (Feature::Diary->enabled()) {
            $form['diary'] = [
                'value' => (string) DiaryVisibility::defaultFor($member)->value,
                'options' => array_map(
                    static fn (Visibility $v): array => ['value' => (string) $v->value, 'label' => $v->label()],
                    DiaryVisibility::options(),
                ),
            ];
        }

        // Offered only under the member-choice policy; the two other policies decide for everyone.
        if (ProfilePageVisibility::memberMayChoose()) {
            $form['profileVisibility'] = [
                'value' => (string) ProfilePageVisibility::defaultFor($member)->value,
                'options' => array_map(
                    static fn (Visibility $v): array => ['value' => (string) $v->value, 'label' => $v->label()],
                    ProfilePageVisibility::options(),
                ),
            ];
        }

        if (YearReview::offered()) {
            $form['lookBack'] = [
                'value' => $member->lookBackPosts()->value,
                'options' => array_map(
                    static fn (LookBackPosts $choice): array => ['value' => $choice->value, 'label' => $choice->label()],
                    LookBackPosts::cases(),
                ),
            ];
        }

        if (ExternalAccounts::hasPage($member)) {
            $form['externalAccounts'] = ['names' => array_column(array_filter(ExternalAccounts::rows($member), static fn (array $row): bool => $row['account'] !== null), 'name')];
        }

        // A member with no second factor has no codes to keep, so the row is absent rather than empty.
        if ($member->holdsSecondFactor()) {
            $form['recoveryCodes'] = ['count' => count($member->recoveryCodes())];
        }

        if ($aiSettings->availableTo($member)) {
            $form['ai'] = ['count' => $member->aiAccounts()->count()];
        }

        $form['connectAi'] = ConnectGuide::offered();

        // Offered only while something is connected; the section is a list, not a setting.
        $connections = Connections::listFor($member);
        if ($connections !== []) {
            $form['connections'] = ['items' => $connections];
        }

        // Offered only while the processor keeps frames, since under GD nothing animates for the
        // switch to stop; the client hides the row when the key is absent.
        if (app(ImageProcessor::class)->preservesAnimation()) {
            $form['autoplayAnimations'] = [
                'value' => $member->autoplayAnimations()->value,
                'options' => array_map(
                    static fn (Autoplay $choice): array => ['value' => $choice->value, 'label' => $choice->label()],
                    Autoplay::cases(),
                ),
            ];
        }

        // Omitted under a single-surface mode, since a member is never offered a surface they cannot
        // get; the client hides the section when the key is absent.
        if (SurfaceResolver::coexists()) {
            $form['surface'] = [
                'value' => $currentSurface->value,
                'description' => Surface::pickerNote(),
                'options' => [
                    ['value' => Surface::Classic->value, 'label' => Surface::Classic->label(), 'description' => Surface::Classic->description()],
                    ['value' => Surface::Modern->value, 'label' => Surface::Modern->label(), 'description' => Surface::Modern->description()],
                ],
            ];
        }

        return $form;
    }
}
