<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Features\Diary\Actions\CreateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Console\Command;

class SiteAnnounceCommand extends Command
{
    protected $signature = 'site:announce {member} {title}';

    protected $description = 'Write a diary entry as a member';

    public function handle(CreateDiary $create): int
    {
        $diary = $create(
            Member::findOrFail($this->argument('member')),
            new DiaryFormData($this->argument('title'), 'See the calendar.', Visibility::Members),
        );
        $this->line(route('diary.show', $diary));

        return self::SUCCESS;
    }
}
