<?php

declare(strict_types=1);

namespace App\Admin;

use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Support\Htmlable;
use Stringable;
use Throwable;

/**
 * Rows of the admin sidebar for pages a package or the site's own code serves
 * (docs/internals/admin-navigation.md, "A page of a package or of the site's own").
 * Shared by attribute, not by a provider binding, so a package registering in register() keeps its instance.
 */
#[Singleton]
final class AdminRows
{
    /** @var list<Closure(): (array{group: string, label: string|Htmlable, url: string}|null)> */
    private array $rows = [];

    /**
     * @param  Closure(): (array{group: string, label: string|Htmlable, url: string}|null)  $row  read for every admin
     *                                                                                            page; null leaves it out
     */
    public function add(Closure $row): void
    {
        $this->rows[] = $row;
    }

    /** @return array<string, list<array{label: string, url: string, inApp: bool}>> by the group, as its heading reads */
    public function byGroup(): array
    {
        $groups = [];
        foreach ($this->rows as $read) {
            try {
                $row = $read();
                if ($row !== null) {
                    $groups[$row['group']][] = self::row($row['label'], $row['url']);
                }
            } catch (Throwable $e) {
                report($e); // a package's fault does not take the admin screens with it
            }
        }

        return $groups;
    }

    /**
     * Typed, for a label that is no text would leave every admin page blank.
     *
     * @return array{label: string, url: string, inApp: bool}
     */
    private static function row(string|Stringable|Htmlable $label, string $url): array
    {
        return [
            'label' => $label instanceof Htmlable ? html_entity_decode(strip_tags($label->toHtml())) : (string) $label,
            'url' => $url,
            'inApp' => AdminApp::serves($url),
        ];
    }
}
