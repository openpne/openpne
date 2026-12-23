<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Member;
use App\Session\GuestFlashLimit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class GuestFlashLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
        Route::middleware('web')->post('/__form', fn (Request $request) => $request->validate(['email' => 'required|email']));
    }

    public function test_a_guests_large_field_is_left_out_and_the_others_come_back(): void
    {
        $this->post('/__form', ['email' => 'not-an-address', 'altcha' => str_repeat('a', 1_400_000), 'name' => '山田'])
            ->assertRedirect()
            ->assertSessionHasErrors('email');

        $this->assertSame(['email' => 'not-an-address', 'name' => '山田'], session()->getOldInput());
        $this->assertStoredBelow(10_000);
    }

    public function test_a_long_answer_does_not_take_the_other_answers_with_it(): void
    {
        $this->post('/__form', ['email' => 'x', 'profile' => [3 => '読書', 5 => str_repeat('あ', 21_000), 8 => '東京']])
            ->assertSessionHasErrors('email');

        $this->assertSame([3 => '読書', 8 => '東京'], session()->getOldInput('profile'));
    }

    public function test_many_nested_fields_are_bounded_too(): void
    {
        $this->post('/__form', ['email' => 'x', 'f' => array_fill(0, 200, array_fill(0, 200, 'abc'))])
            ->assertSessionHasErrors('email');

        $this->assertStoredBelow(2 * GuestFlashLimit::MAX_BYTES);
    }

    public function test_many_small_fields_are_bounded_together(): void
    {
        $this->post('/__form', ['email' => 'x', 'f' => 'y'] + array_fill_keys(array_map(fn (int $i): string => "f{$i}", range(1, 900)), str_repeat('b', 1000)))
            ->assertSessionHasErrors('email');

        $this->assertSame('x', session()->getOldInput('email'));
        $this->assertStoredBelow(2 * GuestFlashLimit::MAX_BYTES);
    }

    public function test_a_guests_error_messages_are_bounded_together(): void
    {
        Route::middleware('web')->post('/__errors', fn () => back()->withErrors(
            ['name' => 'Too short.', str_repeat('k', 200_000) => 'x', 'long' => [str_repeat('m', 200_000), 'Too long.'], 'email' => 'Not an address.'],
        ));

        $this->post('/__errors')->assertRedirect();

        $this->assertSame(['name' => ['Too short.'], 'long' => ['Too long.'], 'email' => ['Not an address.']], session('errors')['default']['messages']);
        $this->assertStoredBelow(10_000);
    }

    public function test_error_bags_left_by_earlier_forms_are_bounded_too(): void
    {
        Route::middleware('web')->post('/__bags', function () {
            foreach (range(1, 1000) as $i) {
                back()->withErrors(['email' => 'Not an address.'], str_pad((string) $i, 100, 'b'));
            }
        });

        $this->post('/__bags')->assertOk();

        $this->assertStoredBelow(2 * GuestFlashLimit::MAX_BYTES);
    }

    public function test_an_error_bag_named_at_length_is_not_kept(): void
    {
        $this->post('/__form', ['email' => 'x', '_error_bag' => str_repeat('b', 200_000)])->assertRedirect();

        $this->assertStoredBelow(10_000);
    }

    public function test_an_ordinary_named_error_bag_is_kept(): void
    {
        $this->post('/__form', ['email' => 'x', '_error_bag' => 'login'])->assertSessionHasErrorsIn('login', 'email');
    }

    public function test_a_members_long_text_comes_back_whole(): void
    {
        $body = str_repeat('日記', 20_000);

        $this->actingAs(Member::factory()->create())->post('/__form', ['email' => 'x', 'body' => $body])
            ->assertSessionHasErrors('email');

        $this->assertSame($body, session()->getOldInput('body'));
    }

    private function assertStoredBelow(int $bytes): void
    {
        $this->assertSame(1, DB::table('sessions')->count());
        $this->assertLessThan($bytes, strlen((string) DB::table('sessions')->value('payload')));
    }
}
