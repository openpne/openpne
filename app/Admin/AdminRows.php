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
    /** @var list<Closure(): (array{group: string|null, label: string|Htmlable, url: string, badge?: int|numeric-string, ahead?: bool}|null)> */
    private array $rows = [];

    /**
     * The closure is read for every admin page; null leaves the row out. A null group stands right under the Dashboard.
     * `badge` is how many things wait there, a string too, as Redis hands a cached one back. `ahead` puts a group of the package's own before the panel's.
     *
     * @param  Closure(): (array{group: string|null, label: string|Htmlable, url: string, badge?: int|numeric-string, ahead?: bool}|null)  $row
     */
    public function add(Closure $row): void
    {
        $this->rows[] = $row;
    }

    /**
     * By the group as its heading reads, '' for the rows of none.
     *
     * @return array<string, array{ahead: bool, items: non-empty-list<array{label: string, url: string, inApp: bool, badge?: int}>}>
     */
    public function byGroup(): array
    {
        $groups = [];
        foreach ($this->rows as $read) {
            try {
                $row = $read();
                if ($row !== null) {
                    $group = (string) $row['group'];
                    $item = self::row($row['label'], $row['url'], (int) ($row['badge'] ?? 0));
                    $groups[$group]['ahead'] = ($groups[$group]['ahead'] ?? false) || ($row['ahead'] ?? false);
                    $groups[$group]['items'][] = $item;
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
     * @return array{label: string, url: string, inApp: bool, badge?: int}
     */
    private static function row(string|Stringable|Htmlable $label, string $url, int $badge): array
    {
        return [
            'label' => $label instanceof Htmlable ? html_entity_decode(strip_tags($label->toHtml())) : (string) $label,
            'url' => $url,
            'inApp' => AdminApp::serves($url),
            ...($badge > 0 ? ['badge' => $badge] : []),
        ];
    }
}
