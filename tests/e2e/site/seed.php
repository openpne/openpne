<?php

declare(strict_types=1);

// Rows for the browser tests, made through the real actions. Prints JSON.
//   seed.php member <name>             one member, who can sign in
//   seed.php admin <name>              one who can also open the admin panel
//   seed.php group <name> <id> [<id>…]  a group, run by the first member and joined by the others
//   seed.php thread <id> <count>       a member's timeline post with so many replies: [the post, its replies]
//   seed.php talk <group> <id> <count>  so many messages of a member in a group's talk, numbered from 1
//   seed.php link-card <url> <title>  the preview of a page elsewhere, as if it had been fetched
//   seed.php diary <id>                a member's diary
//   seed.php diaries <name>            a member and five diaries of another's to read, and one of their own: long, untitled, decorated, with a card within its text, with a picture
//   seed.php talks <name>              a member and five talks: a short one, a long one, one read some way back, one with much unread, and one with a day named near its end
//   seed.php how-to                    the steps read-how-to gives on this site, for each look
//   seed.php long-names                a member with long names on every screen, and those screens

use App\Features\Diary\Actions\CreateComment;
use App\Features\Diary\Actions\CreateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\DirectMessage\Actions\SendDirectMessage;
use App\Features\DirectMessage\DirectMessageComposeData;
use App\Features\Friend\Actions\AcceptFriendRequest;
use App\Features\Friend\Actions\SendFriendRequest;
use App\Features\Group\Actions\CreateGroup;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Data\GroupFormData;
use App\Features\Group\JoinPolicy;
use App\Features\GroupCalendar\Actions\CreateCalendarEntry;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupTalk\Actions\AddMessageReaction;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Actions\MarkTalkRead;
use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\GrantAdministrator;
use App\Features\Timeline\Actions\CreateReply;
use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\LinkCard\LinkUrl;
use App\Mcp\HowTo\HowToTopic;
use App\Mcp\HowTo\Step;
use App\Models\Group;
use App\Models\LinkCard;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\BodyFormat;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use App\Support\Surface;
use App\Support\Visibility;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;

$root = dirname(__DIR__, 3);
require "$root/vendor/autoload.php";
$app = require "$root/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();

const PASSWORD = 'correct-horse-battery-1';

$member = static fn (string $name): Member => Member::factory()->create([
    'name' => $name,
    'email' => bin2hex(random_bytes(8)).'@example.com',
    'password' => PASSWORD,
]);
$signIn = static fn (Member $who): array => ['id' => $who->id, 'name' => $who->name, 'email' => $who->email, 'password' => PASSWORD];

if (($argv[1] ?? '') === 'member') {
    echo json_encode($signIn($member($argv[2])));
    exit(0);
}

$run = static fn (string $action, mixed ...$arguments): mixed => app($action)(...$arguments);
$group = static fn (Member $founder, string $name): Group => $run(CreateGroup::class, $founder, new GroupFormData($name, "{$name}です。", JoinPolicy::Open, null, true, TopicReadAccess::Everyone, TopicPostAuthority::Members));

if (($argv[1] ?? '') === 'admin') {
    $administrator = $member($argv[2]);
    $run(GrantAdministrator::class, $administrator);
    echo json_encode($signIn($administrator));
    exit(0);
}

if (($argv[1] ?? '') === 'group') {
    $made = $group(Member::findOrFail($argv[3]), $argv[2]);
    foreach (array_slice($argv, 4) as $joining) {
        $run(JoinGroup::class, Member::findOrFail($joining), $made);
    }
    echo json_encode($made->id);
    exit(0);
}

if (($argv[1] ?? '') === 'thread') {
    $author = Member::findOrFail($argv[2]);
    $post = $run(CreateTimelinePost::class, $author, new TimelinePostFormData('A long thread', Visibility::Members));
    echo json_encode([$post->id, array_map(static fn (int $n): int => $run(CreateReply::class, $author, $post, "Reply no. $n")->id, range(1, (int) $argv[3]))]);
    exit(0);
}

// For friends only: a site's other tests share its lists.
if (($argv[1] ?? '') === 'diaries') {
    [$reader, $other] = [$member($argv[2]), $member("{$argv[2]} & a friend with a name longer than a phone is wide")];
    $run(SendFriendRequest::class, $other, $reader);
    $run(AcceptFriendRequest::class, $reader, $other);
    $write = static fn (Member $who, string $title, string $body, BodyFormat $format = BodyFormat::Plain, array $images = []): int => $run(CreateDiary::class, $who, new DiaryFormData($title, $body, Visibility::Friends, $format), $images)->id;
    $walk = "We met at the station & walked up.\n\n  <b>Bring</b> water: https://hills.example/a/very/long/address/that/has/no/place/to/break/at/all.html 。\n";
    $url = "https://hills.example/{$reader->id}";
    app(SnsSettingService::class)->put(SnsSettingKey::LinkCardEnabled, true);
    LinkCard::create(['url_hash' => LinkUrl::hash($url), 'url' => $url, 'title' => 'The hills', 'status' => LinkCardStatus::Ok, 'fetched_at' => now(), 'expires_at' => now()->addWeek()]);
    echo json_encode($signIn($reader) + ['diaries' => [
        'long' => $write($other, 'A long walk in the hills, 山の一日とそのあとの長い帰り道のこと', $walk.implode("\n", array_map(static fn (int $n): string => "Line {$n}", range(1, 60)))),
        'untitled' => $write($other, '', $walk),
        'decorated' => $write($other, 'Decorated', "## The way up\n\nA **steep** one, [the map](https://hills.example/map):\n\n- water\n- bread\n\n> Slowly\n\n```\ncode\n```\n", BodyFormat::Markdown),
        'carded' => $write($other, 'With a card', $walk.str_repeat('It was a good day. ', 30)."\n\n{$url}\n\nAfter the card."),
        'pictured' => $write($other, 'With a picture', $walk, images: [UploadedFile::fake()->image('p.png', 400, 300)]),
        'own' => $write($reader, 'My own', 'Short.'),
    ]]);
    exit(0);
}

if (($argv[1] ?? '') === 'talks') {
    [$reader, $other] = [$member($argv[2]), $member('鈴木 Ken')];
    // Noon, so that no turn falls apart at midnight.
    $noon = now()->subDays(2)->setTime(12, 0);
    $talk = static function (string $of) use ($argv, $group, $run, $reader, $other, $noon): Group {
        Date::setTestNow($noon->copy()->subDay());
        $made = $group($other, "{$argv[2]} {$of}");
        $run(JoinGroup::class, $reader, $made);

        return $made;
    };
    $say = static function (Group $in, Member $who, int $minute, string $body, mixed ...$more) use ($run, $noon) {
        Date::setTestNow($noon->copy()->addMinutes($minute));

        return $run(CreateGroupMessage::class, $who, $in, $body, ...$more);
    };
    $picture = static fn (int $wide, int $high): UploadedFile => UploadedFile::fake()->image('p.png', $wide, $high);
    $varied = static function (Group $in, int $from) use ($say, $run, $reader, $other, $picture): array {
        $asked = $say($in, $other, $from, "Shall we meet at the station?\n<b>Bring</b> water & bread: https://hills.example/a/very/long/address/that/has/no/place/to/break/at/all.html 。");
        $said = [$asked, $say($in, $other, $from + 1, '  spaces  kept  '), $say($in, $reader, $from + 2, 'Yes, let us', inReplyTo: $asked)];
        $said[] = $say($in, $reader, $from + 3, '@鈴木 Ken 🏔️ see you there', [['member_id' => $other->id, 'offset' => 0, 'length' => 7]]);
        $said[] = $say($in, $other, $from + 4, '', images: [$picture(400, 300)]);
        $said[] = $say($in, $other, $from + 5, 'three of them', images: [$picture(300, 400), $picture(300, 300), $picture(500, 200)]);
        // The next day.
        $said[] = $say($in, $other, $from + 24 * 60, 'Thank you, that was a good walk.');
        foreach ([$reader, $other] as $fan) {
            $run(AddMessageReaction::class, $fan, end($said), '👍');
        }
        $run(AddMessageReaction::class, $other, $said[4], '❤️');

        return $said;
    };
    $short = $talk('short');
    $varied($short, 0);
    $long = $talk('long');
    foreach (range(1, 60) as $n) {
        $say($long, $n % 3 === 0 ? $reader : $other, $n, "Line {$n}");
    }
    $varied($long, 70);
    $behind = $talk('behind');
    $lines = array_map(static fn (int $n) => $say($behind, $other, $n, "Line {$n}"), range(1, 8));
    $away = $talk('away');
    $missed = array_map(static fn (int $n) => $say($away, $other, $n, "Line {$n}"), range(1, 60));
    // A page puts a button under the message with a day in it.
    $dated = $talk('dated');
    foreach (range(1, 60) as $n) {
        $say($dated, $n < 50 ? $other : $reader, $n, $n === 59 ? '8月20日 18:30に集合です' : "Line {$n}");
    }
    Date::setTestNow();
    foreach ([[$short, null], [$long, null], [$behind, $lines[4]], [$away, $missed[47]], [$dated, null]] as [$in, $last]) {
        $run(MarkTalkRead::class, $reader, $in, $last?->id);
    }
    echo json_encode($signIn($reader) + ['talks' => ['short' => $short->id, 'long' => $long->id, 'behind' => $behind->id, 'away' => $away->id, 'dated' => $dated->id]]);
    exit(0);
}

if (($argv[1] ?? '') === 'talk') {
    $group = Group::findOrFail($argv[2]);
    $author = Member::findOrFail($argv[3]);
    echo json_encode(array_map(static fn (int $n): int => $run(CreateGroupMessage::class, $author, $group, "Message no. $n".str_repeat(' and what the harbour looked like', $n % 9))->id, range(1, (int) $argv[4])));
    exit(0);
}

if (($argv[1] ?? '') === 'how-to') {
    $app->setLocale('en');
    echo json_encode(array_merge(...array_map(static fn (Surface $look): array => array_map(static fn (HowToTopic $topic): array => [
        'topic' => $topic->value,
        'look' => $look->value,
        'steps' => array_map(
            static fn (Step $step): array => ['does' => $step->does, 'url' => $step->url(), 'note' => $step->note, 'word' => $step->shown(), 'choice' => $step->choice === null ? null : __($step->choice)],
            array_values(array_filter($topic->guide()->steps, static fn (Step $step): bool => $step->isOn($look))),
        ),
    ], HowToTopic::cases()), Surface::cases())));
    exit(0);
}

if (($argv[1] ?? '') === 'diary') {
    echo json_encode($run(CreateDiary::class, Member::findOrFail($argv[2]), new DiaryFormData('A day out', 'It rained.', Visibility::Members))->id);
    exit(0);
}

// For friends only: a site's other tests share its lists.
if (($argv[1] ?? '') === 'friends-diaries') {
    [$reader, $writer] = [Member::findOrFail($argv[2]), Member::findOrFail($argv[3])];
    $run(SendFriendRequest::class, $writer, $reader);
    $run(AcceptFriendRequest::class, $reader, $writer);
    foreach (range(1, (int) $argv[4]) as $_) {
        $run(CreateDiary::class, $writer, new DiaryFormData('A day out', 'It rained.', Visibility::Friends));
    }
    echo json_encode(true);
    exit(0);
}

if (($argv[1] ?? '') === 'link-card') {
    app(SnsSettingService::class)->put(SnsSettingKey::LinkCardEnabled, true);
    $card = LinkCard::create(['url_hash' => LinkUrl::hash($argv[2]), 'url' => $argv[2], 'title' => $argv[3], 'status' => LinkCardStatus::Ok, 'fetched_at' => now(), 'expires_at' => now()->addWeek()]);
    echo json_encode($card->id);
    exit(0);
}

$reader = $member('山田花子');
// Without a space to break at, and with a word longer than a phone is wide.
$friends = array_map($member, [
    '週末だけ山に登っている会社員の佐藤さん',
    'Maximilian-Alexander_Featherstonehaugh',
    '鈴木',
]);
foreach ($friends as $friend) {
    $run(SendFriendRequest::class, $friend, $reader);
    $run(AcceptFriendRequest::class, $reader, $friend);
}
$run(SendFriendRequest::class, $member('はじめましてよろしくお願いします田中です'), $reader, 'はじめまして。同じ山の会にいる田中です。');

$long = '写真とカメラと旅の思い出をゆっくり語り合うための大人の集まり';
// A host that exists nowhere: a site that draws link previews asks for this page.
$url = 'https://photos.example/a/very/long/address/that/has/no/place/to/break/at/all.html';
$groups = array_map(static fn (string $name): Group => $group($friends[0], $name), [$long, 'International_Photography_and_Travel_Enthusiasts_Association', '読書会']);

// A date of another year is the longest one a row carries.
$lastYear = now()->setDate(now()->year - 1, 12, 28);
foreach ($groups as $n => $group) {
    Date::setTestNow($n === 0 ? null : $lastYear);
    foreach ([$reader, $friends[1], $friends[2]] as $joining) {
        $run(JoinGroup::class, $joining, $group);
    }

    $topic = $run(CreateTopic::class, $friends[$n], $group, new GroupTopicFormData("次に集まる場所と持ち物についてみんなで決めるためのトピック{$n}", "意見をください。\n{$url}"));
    $event = $run(CreateEvent::class, $friends[$n], $group, new GroupEventFormData("秋の紅葉を見ながらゆっくり歩いて写真を撮る日帰りの集まり{$n}", "駅に集合です。\n{$url}", now()->addMonth()->toDateString(), '9時30分に改札の前へ', '高尾山口駅の改札を出てすぐ右の広場', null, 20));
    foreach ($friends as $friend) {
        $run(CreateTopicComment::class, $friend, $topic, "賛成です。{$url}");
        $run(CreateEventComment::class, $friend, $event, "参加します。{$url}");
        $run(CreateGroupMessage::class, $friend, $group, "写真を送りました。{$url}");
    }
}

// An AI account's name keeps room for its mark, so its rows are laid out apart from a person's.
$assistant = Member::factory()->aiAccount($friends[0])->create(['name' => '集まりの予定と持ち物を毎週まとめてお知らせする案内係']);
$run(JoinGroup::class, $assistant, $groups[0]);
$run(CreateTopic::class, $assistant, $groups[0], new GroupTopicFormData('今週の予定と持ち物のまとめ', "まとめました。\n{$url}"));
$run(CreateEvent::class, $assistant, $groups[0], new GroupEventFormData('来月の下見の集まり', "駅に集合です。\n{$url}", now()->addMonth()->toDateString(), '10時', '高尾山口駅の改札', null, 20));

foreach ([$reader, ...$friends] as $n => $author) {
    Date::setTestNow($n % 2 === 0 ? null : $lastYear);
    $diary = $run(CreateDiary::class, $author, new DiaryFormData('朝早く起きて山に登り、下りてから温泉に入ってきた長い一日のこと', "よく晴れました。\n{$url}", Visibility::Members), $n === 0 ? [UploadedFile::fake()->image('山頂.png', 320, 240)] : []);
    $post = $run(CreateTimelinePost::class, $author, new TimelinePostFormData("山頂に着きました {$url}", Visibility::Members));
    foreach ($friends as $friend) {
        $run(CreateComment::class, $friend, $diary, "いいですね。{$url}");
        $run(CreateReply::class, $friend, $post, "おつかれさま {$url}");
    }
}
Date::setTestNow();
// Days on the site's own clock, as the member's page asks for them.
$siteDay = static fn (int $ahead): string => now()->addDays($ahead)->format('Y-m-d');
$run(CreateCalendarEntry::class, $friends[0], $groups[0], new CalendarEntryData('山の上のロッジに泊まって星と朝焼けの写真を撮る週末の合宿', $siteDay(0), $siteDay(3), null, null, '高尾山口駅の改札を出てすぐ右の広場', "寝袋を持ってきてください。\n{$url}"));
$run(CreateCalendarEntry::class, $friends[1], $groups[1], new CalendarEntryData('International_Photography_and_Travel_Enthusiasts_Meeting', $siteDay(0), $siteDay(0), '19:00', '21:30', $url));
// More than a phone shows at once, for what floats over the end of a conversation to have something to hide.
for ($n = 0; $n < 9; $n++) {
    $run(CreateGroupMessage::class, $friends[$n % 3], $groups[0], "次の写真です。{$url}");
    $run(SendDirectMessage::class, $friends[0], new DirectMessageComposeData($reader->id, '集まりの下見', "下見の写真です。\n{$url}"), false);
}
foreach ($friends as $friend) {
    $message = $run(SendDirectMessage::class, $friend, new DirectMessageComposeData($reader->id, '来月の集まりの場所と時間についての相談です', "都合を教えてください。\n{$url}"), false);
}

echo json_encode($signIn($reader) + ['records' => [
    'friend' => $friends[0]->id,
    'group' => $groups[0]->id,
    'topic' => $groups[0]->topics()->min('id'),
    'event' => $groups[0]->events()->min('id'),
    'diary' => $diary->id,
    'post' => $post->id,
    'message' => $message->id,
]]);
