<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Http\Requests\GroupEvent\StoreEventRequest;
use App\Http\Requests\GroupEvent\UpdateEventRequest;
use App\Models\GroupEvent;
use App\Models\Member;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;

/**
 * OpenPNE 3's rules for the form. The requests are resolved as a controller has them, without a route's
 * middleware and answer around each, so that a rule costs a millisecond.
 */
class EventFormRulesTest extends GroupEventTestCase
{
    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();
        $this->author = $this->joined();
        app()->setLocale('en');
    }

    /**
     * @param  array<string, mixed>  $overrides  null leaves the field out
     * @return array<string, list<string>>|StoreEventRequest the messages, or the request that passed
     */
    private function send(array $overrides = [], ?GroupEvent $event = null, bool $modern = false): array|StoreEventRequest
    {
        $class = $event === null ? StoreEventRequest::class : UpdateEventRequest::class;
        $request = $class::create('/', 'POST', array_filter($this->form($overrides), fn (mixed $value): bool => $value !== null));
        if ($modern) {
            $request->headers->set('X-Inertia', 'true');
        }
        $route = (new Route('POST', '/', []))->bind($request);
        $event === null ? $route->setParameter('group', $this->group) : $route->setParameter('event', $event);
        $request->setContainer(app())->setRedirector(app(Redirector::class))
            ->setRouteResolver(fn () => $route)->setUserResolver(fn () => $this->author);

        try {
            $request->validateResolved();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return $request;
    }

    /** @param  array<string, mixed>  $overrides */
    private function assertRejects(string $field, array $overrides, ?GroupEvent $event = null): void
    {
        $errors = $this->send($overrides, $event);
        $this->assertIsArray($errors, json_encode($overrides).' passed');
        $this->assertSame([$field], array_keys($errors));
    }

    public function test_what_a_new_event_may_be(): void
    {
        $data = $this->send(['application_deadline' => '2026-10-17', 'capacity' => 10, 'format' => 'markdown'])->toData();
        $this->assertSame(
            ['Morning run', 'Meet at the gate.', '2026-10-17', 'Rain or shine', 'Yoyogi Park', '2026-10-17', 10, 'markdown', null],
            [$data->name, $data->body, $data->open_date, $data->open_date_comment, $data->area, $data->application_deadline, $data->capacity, $data->format->value, $data->open_time],
        );
        $this->assertSame('', $this->send(['open_date_comment' => null])->toData()->open_date_comment);
        $this->assertSame('2026-10-10', $this->send(['open_date' => '2026-10-10', 'application_deadline' => '2026-10-10'])->toData()->open_date, 'today');

        $this->assertRejects('open_date', ['open_date' => '2026-10-17 12:34:56']);
        $this->assertRejects('open_date', ['open_date' => '2026-10-09']);
        $this->assertRejects('application_deadline', ['application_deadline' => '2026-10-18']);
        $this->assertRejects('application_deadline', ['application_deadline' => '2026-10-09']);
        $this->assertSame([
            'open_date' => ['Choose today or a later date.'],
            'application_deadline' => ['Choose today or a later date.'],
        ], $this->send(['open_date' => '2026-10-09', 'application_deadline' => '2026-10-09']));
        $this->assertRejects('capacity', ['capacity' => -1]);
        $this->assertRejects('open_date_comment', ['open_date_comment' => ['injected']]);
        $this->assertRejects('format', ['format' => 'op3']);
    }

    public function test_a_start_time_left_out_is_told_from_an_empty_one(): void
    {
        $this->assertNull($this->send()->toData()->open_time);
        $this->assertSame('', $this->send(['open_time' => ''])->toData()->open_time);
        $this->assertSame('09:05', $this->send(['open_time' => '09:05'])->toData()->open_time);

        foreach (['25:00', '9 am', '09:05:30', ['09:05']] as $bad) {
            $this->assertRejects('open_time', ['open_time' => $bad]);
        }
    }

    public function test_modern_may_leave_the_place_open_and_classic_asks_for_one(): void
    {
        $event = $this->event(['member_id' => $this->author->getKey()]);

        foreach ([null, $event] as $of) {
            foreach ([null, '', '  '] as $blank) {
                $this->assertSame('', $this->send(['area' => $blank], $of, modern: true)->toData()->area);
                $this->assertRejects('area', ['area' => $blank], $of);
            }
            $this->assertSame(['area'], array_keys($this->send(['area' => ['x']], $of, modern: true)));
        }
    }

    public function test_an_event_that_is_over_can_still_be_edited(): void
    {
        $event = $this->event(['member_id' => $this->author->getKey()]);

        $this->assertSame('2026-10-01', $this->send(['open_date' => '2026-10-01'], $event)->toData()->open_date);
    }

    public function test_the_messages_name_the_fields_as_the_form_does(): void
    {
        app()->setLocale('ja');
        $event = $this->event(['member_id' => $this->author->getKey()]);
        $input = ['name' => null, 'body' => null, 'open_date' => null, 'area' => null, 'open_time' => 'noon', 'capacity' => 'many', 'application_deadline' => 'soon'];
        $required = fn (string $label): array => [__('validation.required', ['attribute' => __($label)])];
        $expected = [
            'name' => $required('Title'),
            'body' => $required('Body'),
            'area' => $required('Area'),
            'open_date' => $required('Open date'),
            'open_time' => [__('validation.date_format', ['attribute' => __('Start time'), 'format' => 'H:i'])],
            'application_deadline' => [__('validation.date_format', ['attribute' => __('Application deadline'), 'format' => 'Y-m-d'])],
            'capacity' => [__('validation.integer', ['attribute' => __('Capacity')])],
        ];

        foreach ([null, $event] as $of) {
            $errors = $this->send($input, $of);
            foreach ($expected as $field => $messages) {
                $this->assertSame($messages, array_slice($errors[$field], 0, 1), $field);
            }
            $this->assertCount(count($expected), $errors);
        }
    }
}
