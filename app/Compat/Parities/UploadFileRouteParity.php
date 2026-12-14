<?php

namespace App\Compat\Parities;

use App\Compat\CompatLevel as L;
use App\Compat\RouteMap;
use App\Compat\RouteParity;
use App\Compat\ScreenElement;
use App\Compat\ScreenStatus as S;

/** opUploadFilePlugin's `f` module: the download URL pasted into bodies, and the fMenu box as one page. */
class UploadFileRouteParity extends RouteParity
{
    protected string $module = 'f';

    public function maps(): array
    {
        return [
            new RouteMap('file_show', '/f/show/:filename', 'file.legacy_upload', 'GET', op3Action: 'show'),
            // OpenPNE 3 listed through its API (`f/list`) under a header dropdown; the box is a page here.
            new RouteMap(null, null, 'upload_file.index', 'GET', op3Action: 'list'),
        ];
    }

    /** The plugin declares no `f_nodefaults` route, so the global /:module/:action fallback stays on. */
    public function acknowledgesGlobalFallback(): bool
    {
        return true;
    }

    public function screens(): array
    {
        return [
            'show' => [
                new ScreenElement('download of a file linked from a body', L::One, S::Ported, 'f/actions.class.php show + opToolkit::fileDownload', 'found by id with the extension ignored, as there; FilePolicy decides who may read it where OpenPNE 3 asked only for a login'),
            ],
            'list' => [
                new ScreenElement('header upload box with URL to paste', L::Two, S::Partial, 'fMenu side-banner gadget, _fMenu.php', 'one page reached from a header folder rather than a dropdown with an upload dialog; a new upload has an unguessable URL instead of /f/show/{id}'),
            ],
        ];
    }
}
