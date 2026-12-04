<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Auth\Reauth\ReauthMethods;
use PHPUnit\Framework\TestCase;

class ReauthMethodsTest extends TestCase
{
    /** The same table binds the dialog's choice in resources/js/lib/reauth-methods.test.ts. */
    public function test_the_methods_offered_follow_the_table_both_surfaces_share(): void
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/lib/reauth-methods.table.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertCount(24, $table);
        foreach ($table as ['state' => $state, 'methods' => $methods]) {
            $this->assertSame($methods, ReauthMethods::usable($state), json_encode($state, JSON_THROW_ON_ERROR));
        }
    }
}
