<?php

declare(strict_types=1);

namespace App\Database;

/**
 * A migration that neither the last release nor this one can run across, such as one that changes what the
 * stored values mean. `openpne:migrate-before-switch` refuses an update that brings one.
 */
interface NeedsTheSiteDown {}
