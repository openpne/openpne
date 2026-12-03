<?php

declare(strict_types=1);

namespace Tests\Unit\Outbound;

use App\Outbound\NumericHost;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class NumericHostTest extends TestCase
{
    // A pattern already compiled with JIT is cached and ignores the limit, so this needs a fresh process.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_regex_engine_error_refuses_rather_than_reads_as_a_name(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        // Without JIT a backtrack limit of 1 fails the last-label pattern on any input.
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->assertTrue(NumericHost::readsAsIpv4('example.com'));
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        $this->assertFalse(NumericHost::readsAsIpv4('example.com'));
    }
}
