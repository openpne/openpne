<?php

namespace Tests\Feature\Frontend;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Every Modern component routed from app/ (Inertia::render or the slash-form screen() helper) must
 * either say where it stands in its member-chrome.ts entry (a context or a place scope) or be
 * listed in NO_CONTEXT_COMPONENTS. auth/* pages render outside MemberFrame and are exempt.
 */
class ChromeContextCoverageTest extends TestCase
{
    public function test_every_routed_modern_component_is_classified(): void
    {
        $chrome = (string) file_get_contents(resource_path('js/lib/member-chrome.ts'));
        $noContext = $this->noContextComponents($chrome);

        $unclassified = [];
        foreach ($this->routedComponents() as $component) {
            if (str_starts_with($component, 'auth/') || in_array($component, $noContext, true)) {
                continue;
            }
            if (! $this->hasContext($chrome, $component)) {
                $unclassified[] = $component;
            }
        }

        sort($unclassified);
        $this->assertSame(
            [],
            $unclassified,
            'Component(s) that say nowhere they stand — add a `context:` or `scope:` entry to '
            .'member-chrome.ts (directly or via a *Context( helper) or list in NO_CONTEXT_COMPONENTS: '
            .implode(', ', $unclassified),
        );
    }

    /**
     * The root view hands the component name to @vite, which throws on a name the manifest lacks;
     * the suite runs without Vite, so only this scan sees a controller naming a missing page.
     */
    public function test_every_routed_modern_component_has_a_page_module(): void
    {
        $components = $this->routedComponents();
        $this->assertGreaterThan(50, count($components));

        $missing = array_values(array_filter(
            $components,
            fn (string $component): bool => ! is_file(resource_path("js/pages/{$component}.tsx")),
        ));
        $this->assertSame([], $missing);
    }

    public function test_no_context_reader_skips_comments(): void
    {
        $fixture = "export const NO_CONTEXT_COMPONENTS: readonly string[] = [\n"
            ."    // A guest's page isn't a member's [either].\n"
            ."    'a/one', // it's shared\n"
            ."    /* don't 'b/off' ] */\n"
            ."    'c/two',\n"
            ."];\n"
            ."const LATER = ['d/after'];\n";

        $this->assertSame(['a/one', 'c/two'], $this->noContextComponents($fixture));
    }

    /** Every Inertia component name routed from app/**\/*.php (Inertia::render, plus the slash-form screen() helper). @return list<string> */
    private function routedComponents(): array
    {
        $components = [];
        foreach ($this->phpFiles() as $file) {
            $contents = (string) file_get_contents($file);
            if (preg_match_all("/Inertia::render\(\s*'([^']+)'/", $contents, $m)) {
                foreach ($m[1] as $component) {
                    $components[$component] = true;
                }
            }
            // RegistrationController-style screen($request, $classicView, $modernComponent, ...): the
            // modern component is slash-form; a dot-form 3rd arg (FortifyServiceProvider's classic
            // view name) is filtered out, and its own modern component reaches us via Inertia::render.
            if (preg_match_all("/->screen\(\s*\\\$request,\s*'[^']+',\s*'([^']+)'/", $contents, $m)) {
                foreach ($m[1] as $component) {
                    if (str_contains($component, '/')) {
                        $components[$component] = true;
                    }
                }
            }
        }

        return array_keys($components);
    }

    /** @return list<string> */
    private function phpFiles(): array
    {
        $base = app_path();
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /** String literals inside the NO_CONTEXT_COMPONENTS export; a quote or bracket inside a comment is skipped. @return list<string> */
    private function noContextComponents(string $chrome): array
    {
        if (! preg_match('/NO_CONTEXT_COMPONENTS[^=]*=\s*\[/', $chrome, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $body = substr($chrome, $m[0][1] + strlen($m[0][0]));
        preg_match_all("~//[^\n]*|/\*.*?\*/|'((?:[^'\\\\\n]|\\\\.)*)'|\]~s", $body, $tokens, PREG_SET_ORDER);

        $literals = [];
        foreach ($tokens as $token) {
            if ($token[0] === ']') {
                break;
            }
            if (isset($token[1])) {
                $literals[] = $token[1];
            }
        }

        return $literals;
    }

    /** The component's registry entry (HUB_CHROME or STATIC_CHROME) builds a context or a place scope. */
    private function hasContext(string $chrome, string $component): bool
    {
        $slice = $this->entrySlice($chrome, $component);

        return $slice !== null
            && (str_contains($slice, 'context:') || str_contains($slice, 'scope:') || preg_match('/\bContext\(/', $slice) === 1 || str_contains($slice, 'CONFIG_CONTEXT'));
    }

    /**
     * The registry entry's source text for one component key: every line from the `'component/name':`
     * declaration up to (not including) the next top-level map key or the map's closing brace. Both
     * maps indent entries by exactly 4 spaces, so this needs no brace-depth parsing.
     */
    private function entrySlice(string $chrome, string $component): ?string
    {
        $lines = explode("\n", $chrome);
        $needle = "    '{$component}':";

        $start = null;
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, $needle)) {
                $start = $i;
                break;
            }
        }
        if ($start === null) {
            return null;
        }

        $end = count($lines);
        for ($i = $start + 1; $i < count($lines); $i++) {
            if (preg_match("/^    '[^']+':/", $lines[$i]) === 1 || preg_match('/^};?$/', $lines[$i]) === 1) {
                $end = $i;
                break;
            }
        }

        return implode("\n", array_slice($lines, $start, $end - $start));
    }
}
