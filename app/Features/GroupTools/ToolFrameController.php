<?php

declare(strict_types=1);

namespace App\Features\GroupTools;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page a tool runs inside: the same bytes for everybody, holding no tool, no session and nothing of the site.
 * The tool comes to it as a message from the page around it (docs/internals/group-tools.md, "The two frames").
 */
class ToolFrameController extends Controller
{
    public const PATH = 'tool-frame';

    /** Said in the page as well, for a server or a proxy that drops the header. */
    public const POLICY = "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; "
        ."media-src data: blob:; font-src data:; connect-src 'none'; frame-src 'none'; form-action 'none'; base-uri 'none'";

    public function __invoke(): Response
    {
        return response()->view('group-tool.frame', ['policy' => self::POLICY], Response::HTTP_OK, [
            'Content-Security-Policy' => self::POLICY."; frame-ancestors 'self'; sandbox allow-scripts allow-forms",
            'Referrer-Policy' => 'no-referrer',
            'X-DNS-Prefetch-Control' => 'off',
            'Cache-Control' => 'public, no-cache',
        ]);
    }
}
