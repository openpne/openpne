<?php

namespace App\Features\Member;

use App\Features\Member\Actions\RemoveMemberCover;
use App\Features\Member\Actions\SetMemberCover;
use App\Http\Controllers\Controller;
use App\Http\Requests\CoverImageRequest;
use Illuminate\Http\RedirectResponse;

class MemberCoverController extends Controller
{
    public function update(CoverImageRequest $request, SetMemberCover $action): RedirectResponse
    {
        $action($this->viewer(), $request->file('cover_image'));

        return redirect()->route('member.avatar.edit')->with('status', __('Header image updated.'));
    }

    public function destroy(RemoveMemberCover $action): RedirectResponse
    {
        $action($this->viewer());

        return redirect()->route('member.avatar.edit')->with('status', __('Header image removed.'));
    }
}
