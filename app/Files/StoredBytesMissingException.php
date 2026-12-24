<?php

namespace App\Files;

use RuntimeException;

/** The storage answered, and holds nothing for this File; a storage that failed to answer throws something else. */
class StoredBytesMissingException extends RuntimeException {}
