<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Compat\RouteParityRegistry;
use App\Mcp\Servers\OpenPneServer;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/** The names this checkout answers to that something outside it may hold: a bookmark, an AI client, a stylesheet, a script, an .env. */
final class NamesOutsideTheCode
{
    /**
     * What a release's lists should hold.
     *
     * @return array<string, list<string>> list name => its names, sorted
     */
    public static function toList(): array
    {
        $styled = self::styledClasses();
        $names = self::present();
        $names['classic'] = array_values(array_filter($names['classic'], fn (string $name): bool => $name[0] === '#' || isset($styled[substr($name, 1)])));
        $names['env'] = array_values(array_intersect($names['env'], [...self::envReadIn(config_path()), ...self::envReadIn(base_path('bootstrap'))]));

        return $names;
    }

    /**
     * What is there, whether or not it is worth listing: every class word of a view, and the settings that the
     * framework's own config reads when a file of ours is deleted.
     *
     * @return array<string, list<string>> list name => its names, sorted
     */
    public static function present(): array
    {
        return array_map(function (array $names): array {
            $names = array_values(array_unique($names));
            sort($names, SORT_STRING);

            return $names;
        }, [
            'addresses' => self::addresses(),
            'ai-tools' => self::aiTools(),
            'classic' => self::classic(),
            'commands' => self::commands(),
            'env' => self::env(),
        ]);
    }

    /** What a tool cannot be called without, in the form ai-tools lists it. */
    public static function isRequiredArgument(string $name): bool
    {
        return str_contains($name, ' needs ');
    }

    /**
     * A parameter's name is not part of an address. One that can be left out makes two addresses.
     *
     * @return list<string>
     */
    private static function shapes(RoutingRoute $route): array
    {
        return array_map(
            fn (string $uri): string => '/'.trim((string) preg_replace('#\{[^}]+\}#', '{}', $uri), '/'),
            [$route->uri(), (string) preg_replace('#/?\{[^}]+\?\}#', '', $route->uri())],
        );
    }

    /**
     * The pages, and what an AI client posts to.
     *
     * @return list<string>
     */
    private static function addresses(): array
    {
        $names = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->isFallback) {
                continue;
            }

            if (in_array('GET', $route->methods(), true)) {
                if (preg_match('#^(admin|filament|livewire[^/]*|storage|_[^/]*)(/|$)#', $route->uri()) !== 1) {
                    array_push($names, ...self::shapes($route));
                }
            } elseif (preg_match('#^(mcp|oauth)(/|$)#', $route->uri()) === 1) {
                foreach ($route->methods() as $method) {
                    array_push($names, ...array_map(fn (string $shape): string => $method.' '.$shape, self::shapes($route)));
                }
            }
        }

        return $names;
    }

    /** @return list<string> */
    private static function aiTools(): array
    {
        $names = [];

        foreach (OpenPneServer::TOOLS as $class) {
            $tool = app($class);
            $input = JsonSchema::object($tool->referenceSchema(...))->toArray();
            $names[] = $tool->name();
            array_push($names, ...self::keys($input, $tool->name().' takes '), ...self::keys(
                JsonSchema::object($tool->outputSchema(...))->toArray(),
                $tool->name().' answers ',
            ));

            foreach ($input['required'] ?? [] as $argument) {
                $names[] = $tool->name().' needs '.$argument;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function keys(array $schema, string $prefix): array
    {
        $names = [];

        foreach ($schema['properties'] ?? [] as $key => $value) {
            array_push($names, $prefix.$key, ...self::keys($value, $prefix.$key.'.'));

            foreach (str_ends_with($prefix, ' takes ') ? $value['enum'] ?? [] : [] as $choice) {
                $names[] = $prefix.$key.'='.$choice;
            }
        }

        foreach ([$schema['items'] ?? null, ...($schema['anyOf'] ?? [])] as $inner) {
            if (is_array($inner)) {
                array_push($names, ...self::keys($inner, $prefix));
            }
        }

        return $names;
    }

    /**
     * The body ids, and the ids and classes written out in the Classic views. One that a view puts together at run time
     * is not seen, nor on which page one stands.
     *
     * @return list<string>
     */
    private static function classic(): array
    {
        $names = [];

        foreach (RouteParityRegistry::all() as $parity) {
            foreach ($parity->maps() as $map) {
                $names[] = '#'.$parity->bodyId($map->laravelRoute);
            }
        }

        foreach (File::allFiles(resource_path('views')) as $file) {
            if (preg_match('#^(admin|filament|mail)/#', $file->getRelativePathname()) === 1) {
                continue;
            }

            $view = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents());
            preg_match_all('/(?<![\w:-])id=(["\'])([A-Za-z][\w-]*)\1/', $view, $ids);
            array_push($names, ...array_map(fn (string $id): string => '#'.$id, $ids[2]));

            preg_match_all('/(?<![\w:-])class=(["\'])(.*?)\1|@class\(\[(.*?)\]\)/s', $view, $classes, PREG_SET_ORDER);

            foreach ($classes as $class) {
                preg_match_all('/[A-Za-z_][\w-]*/', $class[2].' '.($class[3] ?? ''), $words);
                array_push($names, ...array_map(fn (string $word): string => '.'.$word, $words[0]));
            }
        }

        return array_values(array_diff($names, ['#']));
    }

    /** @return array<string, int> the classes that a stylesheet of OpenPNE 3 selects, as keys */
    private static function styledClasses(): array
    {
        $css = '';

        foreach (File::glob(public_path('op*Plugin')) as $directory) {
            foreach (File::allFiles($directory) as $file) {
                $css .= $file->getExtension() === 'css' ? $file->getContents() : '';
            }
        }

        preg_match_all('/\.([A-Za-z_][\w-]*)/', (string) preg_replace(['#/\*.*?\*/#s', '/\{[^{}]*\}/'], ['', '{}'], $css), $selected);

        return array_flip($selected[1]);
    }

    /** @return list<string> */
    private static function commands(): array
    {
        $names = [];

        foreach (app(Kernel::class)->all() as $name => $command) {
            if (! str_starts_with($name, 'openpne:')) {
                continue;
            }

            $names[] = $name;

            foreach (array_keys($command->getDefinition()->getOptions()) as $option) {
                $names[] = $name.' --'.$option;
            }
        }

        return $names;
    }

    /** @return list<string> */
    private static function env(): array
    {
        return [
            ...self::envReadIn(config_path()),
            ...self::envReadIn(base_path('bootstrap')),
            ...self::envReadIn(base_path('vendor/laravel/framework/config')),
        ];
    }

    /** @return list<string> */
    private static function envReadIn(string $directory): array
    {
        $names = [];

        foreach (File::glob($directory.'/*.php') as $file) {
            preg_match_all('/\b(?:get)?env\(\s*[\'"]([A-Z][A-Z0-9_]*)[\'"]/', php_strip_whitespace($file), $read);
            array_push($names, ...$read[1]);
        }

        return $names;
    }
}
