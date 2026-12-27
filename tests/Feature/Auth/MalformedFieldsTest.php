<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fields the limiters and the guest pages read before anything validates them. */
class MalformedFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_address_that_is_not_text_is_refused_by_the_form(): void
    {
        $this->from('/login')->post('/login', ['email' => ['a'], 'password' => 'x'])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->from('/register')->post('/register', ['email' => ['a']])->assertRedirect('/register')->assertSessionHasErrors('email');
    }

    public function test_the_reset_page_opens_without_an_address_that_is_not_text(): void
    {
        $this->get('/reset-password/the-token?email[]=a')->assertOk();
    }

    public function test_a_language_that_is_not_text_changes_nothing(): void
    {
        $this->from('/login')->post('/locale', ['locale' => ['ja']])->assertRedirect('/login')->assertSessionMissing('locale');
    }
}
