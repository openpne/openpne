<?php

namespace App\Features\Member;

use RuntimeException;

/** The set-up was confirmed before this one took the lock, by the same form sent twice or from another tab. */
final class MfaAlreadyConfirmed extends RuntimeException {}
