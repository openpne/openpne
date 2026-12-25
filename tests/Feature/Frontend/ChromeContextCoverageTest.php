<?php

namespace Tests\Feature\Frontend;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\SourceLiterals;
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

    /** Every Inertia component name routed from app/**\/*.php (Inertia::render, plus the slash-form screen() helper). @return list<string> */
    private function routedComponents(): array
    {
        $components = [];
        $adminComponents = $this->adminComponents();
        foreach ($this->phpFiles() as $file) {
            if (str_starts_with($file, app_path('Admin/'))) {
                continue; // the admin app's own pages (resources/js/admin.tsx)
            }
            $contents = (string) file_get_contents($file);
            if (preg_match_all("/Inertia::render\(\s*'([^']+)'/", $contents, $m)) {
                // A site's own admin screens may be drawn from anywhere in app/, on the panel's classes.
                foreach (array_diff($m[1], str_contains($contents, 'App\\Admin\\') ? $adminComponents : []) as $component) {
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

    /** @return list<string> the names in the `pages` of admin.tsx that are no member page's */
    private function adminComponents(): array
    {
        $this->assertSame(1, preg_match('/^const pages = \{\n(.*?)^\};/ms', (string) file_get_contents(resource_path('js/admin.tsx')), $pages));
        preg_match_all("/^\s+'?([\w\/-]+)'?:/m", $pages[1], $names);
        $this->assertContains('group-form', $names[1]);

        return array_values(array_filter($names[1], static fn (string $name): bool => ! is_file(resource_path("js/pages/{$name}.tsx"))));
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

    /** String literals inside the NO_CONTEXT_COMPONENTS export. @return list<string> */
    private function noContextComponents(string $chrome): array
    {
        $literals = SourceLiterals::after($chrome, '/NO_CONTEXT_COMPONENTS[^=]*=\s*\[/');
        $this->assertNotNull($literals, 'NO_CONTEXT_COMPONENTS is not declared in resources/js/lib/member-chrome.ts.');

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
