<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

use RuntimeException;

/** Another administrator saved the setting in the instant between the check and the write. */
final class SettingMoved extends RuntimeException {}
