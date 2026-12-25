<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

use RuntimeException;

/** Its message is the answer to the AI. */
final class ProposalRefused extends RuntimeException {}
