<?php

declare(strict_types=1);

namespace App\Admin;

use Closure;
use Illuminate\Container\Attributes\Singleton;
use Throwable;

/**
 * Rows of the admin sidebar for pages a package or the site's own code serves
 * (docs/internals/admin-navigation.md, "A page of a package or of the site's own").
 * Shared by attribute, not by a provider binding, so a package registering in register() keeps its instance.
 */
#[Singleton]
final class AdminRows
{
    /** @var list<Closure(): (array{group: string, label: string, url: string}|null)> */
    private array $rows = [];

    /**
     * @param  Closure(): (array{group: string, label: string, url: string}|null)  $row  read for every admin
     *                                                                                   page; null leaves it out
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
                    $groups[$row['group']][] = ['label' => $row['label'], 'url' => $row['url'], 'inApp' => AdminApp::serves($row['url'])];
                }
            } catch (Throwable $e) {
                report($e); // a package's fault does not take the admin screens with it
            }
        }

        return $groups;
    }
}
