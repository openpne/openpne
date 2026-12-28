<?php

declare(strict_types=1);

namespace App\Auth\ProxySignIn;

use RuntimeException;

/** Whether a key is one of the proxy's cannot be told just now, which is not to say that it is none. */
final class ProxyKeysUnread extends RuntimeException {}
