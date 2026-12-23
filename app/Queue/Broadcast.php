<?php

declare(strict_types=1);

namespace App\Queue;

/**
 * A job that queues a notification for each member of an audience, however large. On a host without a
 * worker it runs behind the other jobs of its request ({@see DeferredQueue}).
 */
interface Broadcast {}
