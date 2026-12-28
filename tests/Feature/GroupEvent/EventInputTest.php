<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\EventInput;
use App\Models\GroupEvent;
use Tests\TestCase;

class EventInputTest extends TestCase
{
    /** What the Action keeps by itself when it was not sent. */
    private const LEFT_TO_THE_ACTION = ['format', 'open_time', 'slots', 'accepts_waiting'];

    /** A field forgotten here would be taken away by an AI's edit of another one. */
    public function test_every_field_is_kept_when_another_is_changed(): void
    {
        $now = ['name' => 'Camp', 'body' => 'Bring food', 'area' => 'Lake', 'open_date' => '2027-01-05', 'open_date_comment' => 'to noon', 'application_deadline' => '2027-01-03', 'capacity' => 5];
        $fields = array_filter(array_keys(EventInput::rules(creating: false)), fn (string $name): bool => ! str_contains($name, '.'));
        $this->assertEqualsCanonicalizing(array_values(array_diff($fields, self::LEFT_TO_THE_ACTION)), array_keys($now), 'Give the new field a value here, or see that the Action keeps it.');

        $kept = EventInput::over(new GroupEvent($now), []);

        $this->assertEquals(EventInput::data($now), $kept);
        $this->assertSame(self::LEFT_TO_THE_ACTION, array_keys(array_filter(get_object_vars($kept), is_null(...))));
    }
}
