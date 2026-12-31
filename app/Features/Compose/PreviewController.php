<?php

namespace App\Features\Compose;

use App\Http\Controllers\Controller;
use App\Rules\MaxBytes;
use App\Support\MarkdownText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Runs the same MarkdownText pipeline as a stored render, so the preview can never show markup the
 * saved body would strip (`docs/internals/body-text.md`, "`markdown` — two independent safety belts").
 */
class PreviewController extends Controller
{
    public function preview(Request $request): JsonResponse
    {
        // Capped as the bodies that may be Markdown are.
        $request->validate(['body' => ['required', 'string', MaxBytes::ofText()]]);

        // A draft is not cached: it is one member's unsaved text, and the preview fires as they type.
        return response()->json(['html' => MarkdownText::render($request->string('body')->value(), cache: false)->toHtml()]);
    }
}
