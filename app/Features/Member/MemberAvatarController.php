<?php

namespace App\Features\Member;

use App\Features\Member\Actions\RemoveAvatar;
use App\Features\Member\Actions\SetAvatar;
use App\Files\CoverRungs;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Member\AvatarRequest;
use App\Http\Requests\Member\UpdateAvatarColorRequest;
use App\Support\AvatarColor;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class MemberAvatarController extends Controller
{
    use RespondsWithSurface;

    public function edit(Request $request): View|InertiaResponse
    {
        return $this->respondWith($request, 'member', [
            SurfaceResolver::CLASSIC => fn (): View => view('member.avatar', [
                'avatar' => $this->viewer()->avatar?->file,
            ]),
            SurfaceResolver::MODERN => fn (): InertiaResponse => Inertia::render('member/avatar', [
                'avatar' => $this->avatarImage(),
                'cover' => $this->coverImage(),
                'badgeColor' => $this->badgeColor(),
            ]),
        ]);
    }

    public function update(AvatarRequest $request, SetAvatar $action): RedirectResponse
    {
        try {
            $action($this->viewer(), $request->file('image'));
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            // SetAvatar uses FileUploader directly (no PostImages), so convert the refused picture
            // to a validation error on the submitted field ('image', the avatar picker) here.
            throw ValidationException::withMessages(['image' => [$e::userMessage()]]);
        }

        return redirect()->route('member.avatar.edit')
            ->with('status', __('Profile image updated.'));
    }

    public function destroy(Request $request, RemoveAvatar $action): RedirectResponse
    {
        $action($this->viewer());

        return redirect()->route('member.avatar.edit')
            ->with('status', __('Profile image removed.'));
    }

    public function updateColor(UpdateAvatarColorRequest $request): RedirectResponse
    {
        // Not mass-assignable by design (same write path as locale); the request already
        // validated the slug against the enum, null included.
        $this->viewer()->forceFill(['avatar_color' => $request->validated('avatar_color')])->save();

        return redirect()->route('member.avatar.edit')
            ->with('status', __('Badge color updated.'));
    }

    /**
     * `thumbnailUrl` feeds the editor preview, which paints at 128px; `url` is the full-bytes
     * original, gated by FilePolicy.
     *
     * @return array{url: string, thumbnailUrl: string}|null
     */
    private function avatarImage(): ?array
    {
        $file = $this->viewer()->avatar?->file;

        return $file ? ['url' => $file->url(), 'thumbnailUrl' => $file->thumbnailUrl(320, 320, square: true)] : null;
    }

    /** @return array{thumbnailUrl: string}|null */
    private function coverImage(): ?array
    {
        $file = $this->viewer()->cover?->file;

        return $file ? ['thumbnailUrl' => CoverRungs::of($file)['coverUrl']] : null;
    }

    /**
     * `value` is the stored slug, which is what the POST validates; the hex is display only and is
     * never posted back.
     *
     * @return array{value: string|null, options: list<array{value: string, hex: string, label: string}>}
     */
    private function badgeColor(): array
    {
        return [
            'value' => $this->viewer()->avatar_color?->value,
            'options' => array_map(
                static fn (AvatarColor $color): array => [
                    'value' => $color->value,
                    'hex' => $color->hex(),
                    'label' => $color->label(),
                ],
                AvatarColor::cases(),
            ),
        ];
    }
}
