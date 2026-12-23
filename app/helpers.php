<?php

declare(strict_types=1);

use App\Compat\PluginStylesheets;
use App\Compat\RouteParityRegistry;
use App\Files\ImageProcessor;
use App\Files\SiteIcon;
use App\Models\Banner;
use App\Services\SnsSettingService;
use App\Support\BrandColor;
use App\Support\ClassicTheme;
use App\Support\ClassicThemes;
use App\Support\LayoutHook;
use App\Support\LayoutHooks;
use App\Support\LinkTarget;
use App\Support\OperatorContent;
use App\Support\OperatorLink;
use App\Support\ShellInsertions;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\Schema;

if (! function_exists('sns_name')) {
    /** Site SNS name (header/logo, page titles, mail), or the configured app name by default. */
    function sns_name(): string
    {
        return (string) app(SnsSettingService::class)->get(SnsSettingKey::SnsName);
    }
}

if (! function_exists('sns_title')) {
    /** Site title for the document <title> (both surfaces); empty by default (callers fall back to sns_name()). */
    function sns_title(): string
    {
        return (string) app(SnsSettingService::class)->get(SnsSettingKey::SnsTitle);
    }
}

if (! function_exists('sns_admin_mail_address')) {
    /** The administrator's address: Reply-To on outbound mail and the recipient of operator notices; the configured mail.from.address by default. */
    function sns_admin_mail_address(): string
    {
        return (string) app(SnsSettingService::class)->get(SnsSettingKey::AdminMailAddress);
    }
}

if (! function_exists('brand_color')) {
    /**
     * The per-site brand color as `#rrggbb`, or null when none is set. A stored value that is not a
     * valid hex color reads as unset: it is inlined into a style attribute and a JSON prop, so a
     * corrupt setting must fail back to the built-in color rather than reach either.
     */
    function brand_color(): ?string
    {
        $value = (string) app(SnsSettingService::class)->get(SnsSettingKey::BrandColor);

        return BrandColor::isValid($value) ? $value : null;
    }
}

if (! function_exists('brand_logo')) {
    /**
     * Public URLs of a Modern logo, or null when it is not set. `darkUrl` is null when dark mode shows the same image.
     *
     * @return array{url: string, darkUrl: ?string}|null
     */
    function brand_logo(SnsSettingKey $key, SnsSettingKey $darkKey): ?array
    {
        $settings = app(SnsSettingService::class);
        $token = (string) $settings->get($key);
        $darkToken = (string) $settings->get($darkKey);

        return $token === '' ? null : [
            'url' => route('file.public', ['file' => $token]),
            'darkUrl' => $darkToken === '' ? null : route('file.public', ['file' => $darkToken]),
        ];
    }
}

if (! function_exists('classic_logo_url')) {
    /** Public URL of the Classic header's logo, or null when none is set (the skin or theme keeps its own header). */
    function classic_logo_url(): ?string
    {
        $token = (string) app(SnsSettingService::class)->get(SnsSettingKey::ClassicLogoFile);

        return $token === '' ? null : route('file.public', ['file' => $token]);
    }
}

if (! function_exists('brand_favicon_url')) {
    /** Public URL of the uploaded favicon, or null when none is set. */
    function brand_favicon_url(): ?string
    {
        $token = (string) app(SnsSettingService::class)->get(SnsSettingKey::BrandFaviconFile);

        return $token === '' ? null : route('file.public', ['file' => $token]);
    }
}

if (! function_exists('app_icon_url')) {
    /**
     * The favicon's token (or the generated icon's version) is in the URL because an installed app
     * updates its icon off a changed URL, not off new bytes at an unchanged one.
     */
    function app_icon_url(int $size): string
    {
        return app(SiteIcon::class)->appIconUrl($size);
    }
}

if (! function_exists('classic_html_slot')) {
    /**
     * Administrator content for a Classic shell slot (OpenPNE 3 pc_html_* settings), keyed by position:
     * head | top2 | top | bottom2 | bottom. `head` has no Markdown form, so it prints only as raw HTML.
     */
    function classic_html_slot(string $slot): string
    {
        if (ShellInsertions::withheld()) {
            return '';
        }

        $key = match ($slot) {
            'head' => SnsSettingKey::PcHtmlHead,
            'top2' => SnsSettingKey::PcHtmlTop2,
            'top' => SnsSettingKey::PcHtmlTop,
            'bottom2' => SnsSettingKey::PcHtmlBottom2,
            'bottom' => SnsSettingKey::PcHtmlBottom,
        };

        $settings = app(SnsSettingService::class);
        $markdown = $key->markdownCounterpart();

        if ($markdown === null) {
            return OperatorContent::rawHtml() ? (string) $settings->get($key) : '';
        }

        return OperatorContent::render((string) $settings->get($key), (string) $settings->get($markdown));
    }
}

if (! function_exists('layout_hook')) {
    /** The HTML packages registered for a shell position, output raw (docs/internals/layout-hooks.md). */
    function layout_hook(LayoutHook $hook): string
    {
        return app(LayoutHooks::class)->render($hook);
    }
}

if (! function_exists('classic_custom_css_url')) {
    /**
     * The custom-CSS stylesheet URL to <link> in the Classic head, or null when no custom CSS is set.
     * `v` changes with the bytes App\Http\Controllers\CustomizingCssController serves, so an edit is a URL no
     * cache has seen; the endpoint ignores it.
     */
    function classic_custom_css_url(): ?string
    {
        if (ShellInsertions::withheld()) {
            return null;
        }

        $version = app(SnsSettingService::class)->customCssVersion();

        return $version === null ? null : route('design.customizing_css', ['v' => $version]);
    }
}

if (! function_exists('classic_theme')) {
    /** The theme package the Classic shell wears, or null for the default skin. */
    function classic_theme(): ?ClassicTheme
    {
        return ClassicThemes::find((string) app(SnsSettingService::class)->get(SnsSettingKey::ClassicTheme));
    }
}

if (! function_exists('classic_frame_inner_class')) {
    /** The parts frame's inner class: OpenPNE 3's .parts, or the .well its theme plugin's _partsLayout.php wrote. */
    function classic_frame_inner_class(): string
    {
        return classic_theme() === null ? 'parts' : 'well';
    }
}

if (! function_exists('classic_local_nav_type')) {
    /** The localNav set this request renders: `group` on a group page, `friend` about another member, else `default`. */
    function classic_local_nav_type(): string
    {
        return match (true) {
            request()->attributes->get('localNavGroup') !== null => 'group',
            request()->attributes->get('localNavSubject') !== null => 'friend',
            default => 'default',
        };
    }
}

if (! function_exists('classic_plugin_css_url')) {
    /**
     * The vendored OpenPNE 3 plugin stylesheet URL for the current route — the module's view.yml
     * `stylesheets` entry — or null when its module declares none. Linked after the skin and
     * before the admin custom CSS, the order OpenPNE 3 stacked them in.
     */
    function classic_plugin_css_url(): ?string
    {
        $path = PluginStylesheets::forRoute(request()->route()?->getName());

        return $path === null ? null : versioned_asset($path);
    }
}

if (! function_exists('versioned_asset')) {
    /** `asset()` for a script or stylesheet under public/, with a `?v=` that follows the file's bytes (docs/internals/runtime.md, "Static asset delivery"). */
    function versioned_asset(string $path): string
    {
        // Keyed, so the URL a file will have after the next release cannot be computed from the public source and requested ahead of it.
        $key = hash_hmac('sha256', 'static-asset-version', (string) config('app.key'));
        $digest = @hash_hmac_file('sha256', public_path($path), $key);

        return $digest === false ? asset($path) : asset($path).'?v='.substr($digest, 0, 16);
    }
}

if (! function_exists('classic_footer_html')) {
    /**
     * Classic footer HTML for the page's security: OpenPNE 3 showed footer_after on secure (logged-in)
     * pages and footer_before on insecure (guest) pages. $secure mirrors the shell's
     * secure_page/insecure_page body class (OpenPNE 3 opToolkit::isSecurePage), not the login state.
     */
    function classic_footer_html(bool $secure): string
    {
        if (ShellInsertions::withheld()) {
            return '';
        }

        $settings = app(SnsSettingService::class);

        return $secure
            ? OperatorContent::render((string) $settings->get(SnsSettingKey::FooterAfter), (string) $settings->get(SnsSettingKey::FooterAfterMarkdown))
            : OperatorContent::render((string) $settings->get(SnsSettingKey::FooterBefore), (string) $settings->get(SnsSettingKey::FooterBeforeMarkdown));
    }
}

if (! function_exists('classic_layout')) {
    /**
     * The Classic shell layout letter (OpenPNE 3 `id="Layout…"`) for the current route, from the
     * route-parity registry, defaulting to the global layoutC. OpenPNE 3 keyed the letter off the
     * screen's layout (setLayout / view.yml / decorate_with), not its content; gadget pages set
     * `$layout` themselves, so the shell only calls this when none was passed.
     */
    function classic_layout(): string
    {
        $name = request()->route()?->getName();

        return $name === null
            ? 'C'
            : RouteParityRegistry::layout($name) ?? 'C';
    }
}

if (! function_exists('classic_banner')) {
    /** OpenPNE 3 op_banner: the administrator's own content, or one of the placement's images at random. */
    function classic_banner(string $placement): string
    {
        // The shell renders before the schema exists on a pre-migrate boot (and on the error page
        // a broken database is a plausible reason to be there at all); no banners, not a crash.
        if (ShellInsertions::withheld() || ! Schema::hasTable('banners')) {
            return '';
        }

        $banner = Banner::where('name', $placement)->first();

        if ($banner === null) {
            return '';
        }

        if ($banner->is_use_html) {
            return OperatorContent::render($banner->html, $banner->markdown);
        }

        $image = $banner->randomImage();
        $file = $image?->file;

        if ($file === null) {
            return '';
        }

        $img = sprintf('<img src="%s" alt="%s">', e(route('banner.image', $file->name)), e((string) $image->name));
        $url = OperatorLink::href($image->url);

        if ($url === null) {
            return $img;
        }

        if (OperatorLink::isSitePath($url)) {
            return sprintf('<a href="%s">%s</a>', e($url), $img);
        }

        $target = LinkTarget::of($url);

        return sprintf('<a href="%s"%s>%s%s</a>', e($url), $target->attributes('noopener'), $img, $target->notice());
    }
}

if (! function_exists('classic_top_banner')) {
    /** The Classic #topBanner content: top_after when a member is signed in, else top_before. */
    function classic_top_banner(): string
    {
        return classic_banner(auth()->check() ? 'top_after' : 'top_before');
    }
}

if (! function_exists('image_upload_accept')) {
    /** The `<input accept>` list for a picture upload: what the configured image processor reads. */
    function image_upload_accept(): string
    {
        return app(ImageProcessor::class)->intake()->accept();
    }
}
