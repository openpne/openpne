<?php

use App\Console\ScheduleOffset;
use App\Features\Home\Actions\PublishHomeIssue;
use App\Support\Housekeeping;
use App\Support\ReadOnlySite;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schedule;

try {
    $offset = ScheduleOffset::minutes(config('openpne.schedule.offset_minutes'));
} catch (InvalidArgumentException $invalid) {
    $offset = null;
    // Only the scheduler's commands refuse, matched on the name Symfony resolved, because this file loads for every command, the queue worker included.
    Event::listen(CommandStarting::class, function (CommandStarting $event) use ($invalid): void {
        if (str_starts_with($event->command, 'schedule:')) {
            throw $invalid;
        }
    });
}

if ($offset !== null) {
    // Sweep expired pending tokens and invites (see each model's prunable()).
    Schedule::command('model:prune', ['--model' => Housekeeping::PRUNED])->cron(ScheduleOffset::daily('00:00', $offset));

    // Spent OAuth codes, tokens and never-used clients; also run by TickHousekeeping.
    Schedule::command('openpne:prune-oauth')->cron(ScheduleOffset::daily('00:00', $offset));

    // Old notifications; also run by TickHousekeeping, a few seconds of it an hour. In the background for the reason below.
    Schedule::command('openpne:prune-notifications')->cron(ScheduleOffset::daily('00:00', $offset))->runInBackground();

    // In the background: this can run for minutes, and a per-minute systemd timer skips rather than
    // queues while the last `schedule:run` is still running, so the daily sweeps would go missing.
    Schedule::command('openpne:prune-link-cards')->cron(ScheduleOffset::weekly(0, '03:10', $offset))->runInBackground();

    // Foreground and unguarded against a double run: it costs seconds, and the unique on `issue_date`
    // makes an overlapping second run write nothing.
    Schedule::command('openpne:publish-home-issue')->cron(ScheduleOffset::daily(PublishHomeIssue::TIME, $offset));

    // Else a copy of the database already taken, as in an update, lacks what they wrote.
    foreach (Schedule::events() as $event) {
        $event->skip(ReadOnlySite::declared(...));
    }
}
