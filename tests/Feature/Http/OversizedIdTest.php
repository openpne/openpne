<?php

namespace Tests\Feature\Http;

use App\Models\Diary;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class OversizedIdTest extends TestCase
{
    use RefreshDatabase;

    private const TOO_LONG = '99999999999999999999';

    public function test_no_address_answers_a_number_past_an_integer_with_a_server_error(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $member = Member::factory()->create();
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('[0-9]+', $route->wheres, true)) {
                continue;
            }

            $uri = preg_replace('/\{[^}]+\}/', self::TOO_LONG, $route->uri());
            foreach ($route->methods() as $method) {
                $status = $this->actingAs($member)->call($method, '/'.$uri)->getStatusCode();
                $this->assertLessThan(500, $status, "{$method} {$uri}");
                $checked++;
            }
        }

        $this->assertGreaterThan(100, $checked);
    }

    public function test_a_guest_and_a_member_get_a_404(): void
    {
        $this->get('/diary/'.self::TOO_LONG)->assertNotFound();
        $this->actingAs(Member::factory()->create())->get('/diary/'.self::TOO_LONG)->assertNotFound();
    }

    public function test_leading_zeros_and_a_long_number_that_is_no_id_are_left_alone(): void
    {
        $member = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $member->getKey(), 'visibility' => Visibility::Members]);

        $this->actingAs($member)->get('/diary/'.str_pad((string) $diary->getKey(), 25, '0', STR_PAD_LEFT))->assertOk();
        $this->actingAs($member)->get('/timeline/tag/'.self::TOO_LONG)->assertOk();
    }

    public function test_an_old_group_address_whose_id_is_a_list_is_a_404(): void
    {
        $this->actingAs(Member::factory()->create())->get('/community/join?id[]=1')->assertNotFound();
    }
}
