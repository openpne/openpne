<?php

declare(strict_types=1);

namespace App\Auth\SignedToken;

use RuntimeException;

/** Whether a key is one of the signer's cannot be told just now, which is not to say that it is none. */
final class KeysUnread extends RuntimeException {}
