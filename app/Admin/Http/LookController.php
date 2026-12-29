<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Look\LookScreen;
use App\Admin\Look\PreviewSettings;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Features\Auth\LoginFormData;
use App\Features\Branding\Actions\SaveBrandingSettings;
use App\Features\Home\HomeBlocks;
use App\Features\Home\HomeController;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\UploadLimit;
use App\Http\Controllers\Controller;
use App\Http\Middleware\StartSession;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\FaviconFallback;
use App\Support\HomeNotice;
use App\Support\HomeNoticeFormat;
use App\Support\MarkdownText;
use App\Support\ModernHome;
use App\Support\ModernMenu;
use App\Support\NavigationHidden;
use App\Support\ShellInsertions;
use App\Support\SiteLook;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** docs/internals/look-editor.md */
final class LookController extends Controller
{
    public function show(LookScreen $screen): Response
    {
        return Inertia::render('look', $screen->toProps());
    }

    /** The page itself, as this administrator meets it. What is not saved yet, resources/js/lib/look-preview.ts lays over it. */
    public function preview(Request $request): mixed
    {
        abort_unless(SurfaceResolver::modernAvailable(), 403);
        ShellInsertions::withhold();
        StartSession::keepUrlOut($request);
        // A press on the preview does nothing, so neither does it offer to subscribe this browser.
        Inertia::share('push', null);

        $page = $request->query('page');
        if ($page === 'login') {
            Inertia::share('auth', ['user' => null]);
            Inertia::resolveUrlUsing(static fn (): string => '/login');

            return Inertia::render('auth/login', [
                ...LoginFormData::for($request),
                'captchaRequired' => false,
                'loginMessage' => self::loginMessage((string) app(SnsSettingService::class)->get(SnsSettingKey::LoginMessage)),
            ]);
        }

        $home = ModernHome::tryFrom(is_string($page) ? $page : '') ?? ModernHome::Issue;
        app()->instance(SnsSettingService::class, new PreviewSettings($home));
        Inertia::share('modernHome', $home->value);
        // The menu marks the home by its address.
        Inertia::resolveUrlUsing(static fn (): string => '/');

        return app()->call([app(HomeController::class), $home === ModernHome::Issue ? 'latest' : 'dashboard']);
    }

    /** The two texts as the pages print them, so the preview shows what the sanitizer leaves. */
    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'notice' => (new HomeNotice($request->string('notice')->value(), $request->enum('noticeFormat', HomeNoticeFormat::class) ?? HomeNoticeFormat::Markdown))->printed(),
            'loginMessage' => self::loginMessage($request->string('loginMessage')->value()),
            // By address: the links of the menu that members would not get.
            'hiddenLinks' => (object) array_filter(array_map(
                static fn (?NavigationHidden $why): ?string => $why?->name,
                array_combine($links = array_values(array_filter($request->array('links'), is_string(...))), array_map(ModernMenu::hidden(...), $links)),
            )),
            'look' => ($look = $request->string('look')->value()) === '' ? ['css' => '', 'siteColor' => null, 'problems' => []] : SiteLook::read($look),
        ]);
    }

    /** Stores what was sent and leaves the rest, so that two administrators at once do not undo each other. */
    public function update(Request $request, SaveBrandingSettings $brand): RedirectResponse
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);
        $pictures = LookScreen::pictures();
        $values = $request->validate($this->rules(), [
            'color.regex' => __('Enter a color as a 6-digit hex code, for example #2563eb.'),
            'logos.icon.mimetypes' => __('Choose a square PNG for the site icon.'),
            'logos.icon.dimensions' => __('Choose a square PNG for the site icon.'),
        ], ['noticeFormat' => SnsSettingKey::HomeNoticeFormat->label(), ...array_combine(
            array_map(static fn (string $name): string => "logos.{$name}", array_keys($pictures)),
            array_map(static fn (SnsSettingKey $key): string => $key->label(), $pictures),
        )]);
        foreach (['notice', 'loginMessage'] as $name) {
            if (isset($values[$name])) {
                // A form with files goes out as multipart, which ends lines in CRLF.
                $values[$name] = str_replace("\r\n", "\n", $values[$name]);
            }
        }
        $before = SettingsSnapshot::ofSettings([
            SnsSettingKey::BrandColor, ...array_values($pictures), SnsSettingKey::BrandFaviconFallback,
            SnsSettingKey::ModernHome, SnsSettingKey::HomeNotice, SnsSettingKey::HomeNoticeFormat, SnsSettingKey::HomeBlocks, SnsSettingKey::ModernMenu, SnsSettingKey::LoginMessage, SnsSettingKey::SiteLook,
        ]);

        $files = [];
        foreach ($values['logos'] ?? [] as $name => $file) {
            $files[$pictures[$name]->value] = $file ?: null;
        }
        $settings = app(SnsSettingService::class);
        try {
            $brand(
                $values['color'] ?? null,
                $files,
                isset($values['makeIcon']) ? ((bool) $values['makeIcon'] ? FaviconFallback::Generated : FaviconFallback::None) : null,
                static function () use ($values, $settings): void {
                    if (isset($values['notice'])) {
                        // Before the text, as ProposableSetting::change() locks them. A page opened before there was a choice
                        // sends the text alone, and that is Markdown.
                        $settings->put(SnsSettingKey::HomeNoticeFormat, SnsSettingKey::HomeNoticeFormat->coerce($values['noticeFormat'] ?? HomeNoticeFormat::Markdown));
                    }
                    foreach (['home' => SnsSettingKey::ModernHome, 'notice' => SnsSettingKey::HomeNotice, 'loginMessage' => SnsSettingKey::LoginMessage, 'look' => SnsSettingKey::SiteLook] as $name => $key) {
                        if (isset($values[$name])) {
                            $settings->put($key, $key->coerce($values[$name]));
                        }
                    }
                    if (isset($values['menu'])) {
                        $settings->put(SnsSettingKey::ModernMenu, ModernMenu::encode(ModernMenu::completed(json_decode($values['menu'], true))));
                    }
                    if (isset($values['blocks'])) {
                        // Locked, since both homes are one row and the other one is written back as it is read here.
                        $stored = HomeBlocks::parse((string) DB::table('sns_settings')->where('key', SnsSettingKey::HomeBlocks->value)->lockForUpdate()->value('value'));
                        $settings->put(SnsSettingKey::HomeBlocks, HomeBlocks::encode([...$stored, ...HomeBlocks::completed($values['blocks'])]));
                    }
                },
            );
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['logos' => $e::userMessage()]);
        }
        $before->record(LookScreen::class, $actor);

        return redirect(LookScreen::getUrl(), 303)->with('status', __('Saved'));
    }

    /** @return array<string, list<mixed>> what an install without Modern has no use for is left out, and so not stored */
    private function rules(): array
    {
        $icon = min(1024, UploadLimit::kilobytes());
        $shared = [
            'color' => ['sometimes', 'string', 'regex:/\A(#[0-9a-fA-F]{6})?\z/'],
            'logos' => ['sometimes', 'array:'.implode(',', array_keys(LookScreen::pictures()))],
            // PNG alone: a <link rel="icon"> cannot use what PublicFileController serves of the other kinds.
            'logos.icon' => ['nullable', 'file', 'mimetypes:image/png', 'dimensions:ratio=1,max_width='.UploadLimit::dimension().',max_height='.UploadLimit::dimension(), "max:{$icon}"],
            'makeIcon' => ['sometimes', 'boolean'],
        ];
        if (! SurfaceResolver::modernAvailable()) {
            return $shared;
        }

        $text = static fn (SnsSettingKey $key): array => ['sometimes', 'string', static function (string $attribute, mixed $value, Closure $fail) use ($key): void {
            if (is_string($value) && strlen($value) > $key->maxBytes()) {
                $fail(__('The :label value is too large.', ['label' => $key->label()]));
            }
        }];

        return [
            ...$shared,
            ...array_fill_keys(array_map(static fn (string $name): string => "logos.{$name}", array_keys(LookScreen::LOGOS)), PostImageRules::single()),
            'home' => ['sometimes', Rule::enum(ModernHome::class)],
            'notice' => $text(SnsSettingKey::HomeNotice),
            'noticeFormat' => ['sometimes', Rule::enum(HomeNoticeFormat::class)->when(! HomeNotice::takesHtml(app(SnsSettingService::class)), static fn (Enum $rule): Enum => $rule->only(HomeNoticeFormat::Markdown))],
            'loginMessage' => $text(SnsSettingKey::LoginMessage),
            'look' => ['bail', ...$text(SnsSettingKey::SiteLook), static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && $value !== '' && SiteLook::read($value)['problems'] !== []) {
                    $fail(__('The look made by an AI has problems. Paste a corrected one, or take it away.'));
                }
            }],
            'menu' => ['bail', 'sometimes', 'string', 'max:65535', 'json', self::menuRule(...)],
            'blocks' => ['sometimes', 'array:'.implode(',', array_keys(HomeBlocks::SHIPPED))],
            'blocks.*' => ['array'],
            'blocks.*.*' => ['array:id,shown'],
            'blocks.*.*.id' => ['required', 'string'],
            'blocks.*.*.shown' => ['required', 'boolean'],
        ];
    }

    /** A link that would be dropped is refused, so that none goes without a word. */
    private static function menuRule(string $attribute, mixed $value, Closure $fail): void
    {
        $entries = json_decode((string) $value, true)['entries'] ?? null;
        if (! is_array($entries)) {
            $fail(__('The menu could not be read. Load the page again.'));

            return;
        }
        $links = array_filter($entries, static fn (mixed $entry): bool => ! is_array($entry) || ! in_array($entry['id'] ?? null, ModernMenu::SECTIONS, true));
        if (count($links) > ModernMenu::MAX_LINKS) {
            $fail(__('Up to :max links can be added.', ['max' => ModernMenu::MAX_LINKS]));
        }
        foreach ($links as $link) {
            $link = is_array($link) ? $link : [];
            $url = $link['url'] ?? null;
            $problem = ModernMenu::linkProblem($link)
                ?? (ModernMenu::hidden($url) === NavigationHidden::BrokenLink ? __('This site has no page at :url.', ['url' => $url]) : null);
            if ($problem !== null) {
                $name = $link['label'] ?? null;
                $fail((is_string($name) && $name !== '' ? $name.': ' : '').$problem);

                return;
            }
        }
    }

    /** @return array{body: string, bodyHtml: string}|null */
    private static function loginMessage(string $body): ?array
    {
        if (Str::trim($body) === '') {
            return null;
        }
        $html = MarkdownText::render($body)->toHtml();

        return Str::trim($html) === '' ? null : ['body' => $body, 'bodyHtml' => $html];
    }
}
