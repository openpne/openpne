<?php

declare(strict_types=1);

namespace App\Database;

/**
 * A migration that takes away what the last release still reads or writes: a column, a table, an index it
 * names. `openpne:migrate-before-switch` leaves it for the `migrate` after the new release is in place, so this
 * release has to run with and without it (docs/internals/runtime.md, "Updating an open site").
 */
interface RunsAfterTheSwitch {}
