<?php

namespace App\Features\Profile;

use App\Features\AiAccount\OwnerDisclosure;
use App\Features\Block\BlockLookup;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Features\Profile\Actions\SaveMemberProfile;
use App\Features\Profile\Queries\BirthdayFieldExists;
use App\Features\Profile\Queries\EditProfileFields;
use App\Features\Profile\Queries\ShowProfile;
use App\Features\Profile\Queries\VisibleAge;
use App\Features\Profile\Serializers\MemberPageSerializer;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Filament\Resources\Members\MemberResource;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Models\Member;
use App\Models\Profile;
use App\Services\GadgetService;
use App\Support\Feature;
use App\Support\GuestLoginRedirect;
use App\Support\PreferenceKey;
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use App\Support\Visibility;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class ProfileController extends Controller
{
    use RespondsWithSurface;

    public function show(Request $request, string $member, ShowProfile $query, GadgetService $gadgets, VisibleAge $visibleAge, ConsumeNotificationRows $feedRows): View|InertiaResponse|RedirectResponse
    {
        /** @var Member|null $viewer */
        $viewer = $request->user();

        // Read here, not by route binding: a guest gets the same answer, headers included, whether the id is a member's or no one's.
        $member = Member::find($member);
        if ($viewer === null && ($member === null || ! ProfileAccess::isWebPublic($member))) {
            return GuestLoginRedirect::response();
        }
        abort_if($member === null, 404);

        if ($viewer !== null && ! $viewer->is($member)) {
            $relations = app(ViewerRelations::class);
            $relations->warmBlocks($viewer, [$member->getKey()]);
            $relations->warmFriends($viewer, [$member->getKey()]);
        }
        $this->memberSubject($member); // 404 when the owner has blocked the viewer

        $lang = $this->translationLang();
        $fields = $query($viewer, $member, $lang);
        abort_if($fields === null, 404); // defense in depth: ShowProfile also nulls on block

        $isSelf = $viewer?->is($member) ?? false;
        $age = $visibleAge($viewer, $member);

        // memberSubject only 404s the owner→viewer block, and the friend form refuses either
        // direction, so a viewer who blocks the owner gets no entry either.
        $friendStatus = (Feature::Friend->enabled() && $viewer !== null && ! $isSelf && ! BlockLookup::hasAnyBlockBetween($viewer, $member)) ? match (true) {
            $viewer->isFriendsWith($member) => 'friend',
            $member->hasPendingRequestFrom($viewer) => 'sent',
            $viewer->hasPendingRequestFrom($member) => 'received',
            // Nothing signs in as an AI account to answer a request, so none is offered.
            $member->isAiAccount() => null,
            default => 'none',
        } : null;

        $adminUrl = $viewer !== null && ! $isSelf && $viewer->canAccessPanel(Filament::getPanel('admin'))
            ? MemberResource::urlFor($member)
            : null;

        if ($viewer !== null) {
            $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::member((int) $member->getKey()));
        }

        return $this->respondWith($request, 'member', [
            SurfaceResolver::CLASSIC => fn () => view('member.show', [
                'owner' => $member,
                'aiOwner' => OwnerDisclosure::ownerFor($viewer, $member),
                'fields' => $fields,
                'age' => $age,
                'isSelf' => $isSelf,
                'friendStatus' => $friendStatus,
                'adminUrl' => $adminUrl,
                'lang' => $lang,
                'zones' => $gadgets->zones('profile', subject: $member, viewer: $viewer),
                'layout' => $gadgets->layoutLetter('profile'),
            ]),
            SurfaceResolver::MODERN => function () use ($member, $fields, $isSelf, $lang, $age, $friendStatus, $viewer, $adminUrl) {
                return Inertia::render('member/show', $viewer === null
                    ? MemberPageSerializer::guestPage($member, $fields, $lang, $age)
                    : MemberPageSerializer::page($viewer, $member, $fields, $isSelf, $lang, $age, $friendStatus, $adminUrl));
            },
        ]);
    }

    public function edit(Request $request, EditProfileFields $query, BirthdayFieldExists $birthdayExists): View|InertiaResponse
    {
        $viewer = $this->viewer();
        $lang = $this->translationLang();
        $fields = $query($viewer);

        return $this->respondWith($request, 'member', [
            SurfaceResolver::CLASSIC => fn () => view('member.edit-profile', [
                'member' => $viewer,
                'fields' => $fields,
                'lang' => $lang,
            ]),
            SurfaceResolver::MODERN => fn () => Inertia::render('member/edit-profile', [
                'form' => ProfileFormSerializer::form($viewer->name, $fields, $lang, $this->ageBlock($viewer, $birthdayExists)),
            ]),
        ]);
    }

    public function update(UpdateProfileRequest $request, SaveMemberProfile $action, BirthdayFieldExists $birthdayExists): RedirectResponse
    {
        $viewer = $this->viewer();
        $action($viewer, $request->toData());

        $age = $request->validated('age_visibility');
        if ($age !== null && $birthdayExists()) {
            $viewer->setPreference(PreferenceKey::AgeVisibility, Visibility::from((int) $age));
        }

        return redirect()
            ->route('member.profile.edit')
            ->with('status', __('Profile updated.'));
    }

    /** @return array{value: int, options: list<array{value: int, label: string}>}|null */
    private function ageBlock(Member $viewer, BirthdayFieldExists $birthdayExists): ?array
    {
        if (! $birthdayExists()) {
            return null;
        }

        return [
            'value' => AgeVisibility::defaultFor($viewer)->value,
            'options' => array_map(
                fn (Visibility $v): array => ['value' => $v->value, 'label' => __(AgeVisibility::label($v))],
                AgeVisibility::optionsFor($viewer),
            ),
        ];
    }

    /** OpenPNE 3 (Doctrine I18n) lang codes: `ja_JP`, not `ja`. */
    private function translationLang(): string
    {
        return Profile::translationLang();
    }
}
