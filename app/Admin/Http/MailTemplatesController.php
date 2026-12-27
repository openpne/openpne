<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Mail\MailTemplateSettings;
use App\Admin\Mail\TestMail;
use App\Http\Controllers\Controller;
use App\Mail\Template\MailTemplate;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

final class MailTemplatesController extends Controller
{
    private const int TESTS_PER_MINUTE = 5;

    public function __construct(private readonly MailTemplateSettings $screen)
    {
        abort_unless(MailTemplateSettings::canAccess(), 404);
    }

    public function index(Request $request): Response
    {
        return Inertia::render('mail-templates', $this->screen->listProps($this->actor($request)));
    }

    public function edit(MailTemplate $template): Response
    {
        return Inertia::render('mail-template-form', $this->screen->editProps($template));
    }

    public function update(Request $request, MailTemplate $template): RedirectResponse
    {
        $sent = $request->only(array_keys($this->screen->values($template)));
        $values = Validator::make(
            $sent + $this->screen->values($template),
            $this->screen->rules($template, $sent),
            attributes: $this->screen->attributes(),
        )->validate();

        $this->screen->save($template, Arr::only($values, array_keys($sent)), $this->actor($request));

        return redirect(MailTemplateSettings::editUrl($template), 303)->with('status', __('Saved'));
    }

    public function test(Request $request, TestMail $mail): RedirectResponse
    {
        $actor = $this->actor($request);
        $back = redirect(MailTemplateSettings::getUrl(), 303);
        if ((string) $actor->email === '') {
            return $back;
        }

        // Counted before sending, which can take long: RateLimiter::attempt() counts after it and lets others through meanwhile.
        return $back->with(RateLimiter::hit("admin-test-mail:{$actor->id}") > self::TESTS_PER_MINUTE
            ? ['error' => __('Too many attempts. Please wait a moment and try again.')]
            : $mail->send($actor->email));
    }

    private function actor(Request $request): Member
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);

        return $actor;
    }
}
