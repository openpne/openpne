<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Console\Commands\CheckCommand;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Group\Actions\AddAllMembers;
use App\Features\Group\Actions\CreateGroup;
use App\Features\Group\Data\GroupFormData;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\RegistrationSettings;
use App\Filament\Pages\SnsBaseSettings;
use App\Filament\Resources\Groups\GroupResource;
use App\Filament\Support\PanelActor;
use App\Models\Group;
use App\Models\Member;
use App\SiteCheck\Finding;
use App\SiteCheck\InstalledCheck;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\Feature;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Resource as PanelResource;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\DB;

/** See docs/internals/runtime.md, "Site check". */
class FirstStepsWidget extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    protected string $view = 'filament.widgets.first-steps';

    protected int|string|array $columnSpan = 'full';

    // Above the account prompt (-1): the site itself comes first.
    protected static ?int $sort = -2;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return self::steps() !== [];
    }

    /**
     * canView() is about whether anything is left, not about who may: the panel's own gate decides that. A dialog
     * open while the last step goes would otherwise be answered with a 403.
     */
    public function bootCanAuthorizeAccess(): void {}

    /** @return list<array{text: string, screen: class-string<Page>|class-string<PanelResource>|null, action?: string}> */
    public static function steps(): array
    {
        $check = app(SettingsCheck::class);
        $findings = array_filter(
            [
                ...self::onAnOwnMachine() ? [] : [$check->environment(), $check->debug(), ...self::plainHttpOnPurpose() ? [] : [$check->appUrl()]],
                $check->mail(),
                $check->queue(),
                $check->siteName(),
                $check->administratorAddress(),
            ],
            fn (?Finding $finding): bool => $finding !== null && $finding->verdict !== Verdict::Ok,
        );

        $steps = array_map(fn (Finding $finding): array => [
            'text' => CheckCommand::translate('check.'.$finding->message, $finding->replace, app()->getLocale()),
            'screen' => in_array($finding->id, ['site.name', 'site.admin_mail'], true) ? SnsBaseSettings::class : null,
        ], array_values($findings));

        if (self::alone()) {
            // Ahead of the invitation: whoever registers before it exists is not in it.
            if (Feature::Group->enabled() && Group::query()->where('is_default', true)->doesntExist()) {
                $steps[] = [
                    'text' => __('With a %community% that everyone joins on registering, members are together from the start.'),
                    ...Group::query()->exists() ? ['screen' => GroupResource::class] : ['screen' => null, 'action' => 'createDefaultGroup'],
                ];
            }

            $steps[] = [
                'text' => __('You are the only member so far: invite the first ones.'),
                'screen' => InviteMembers::canAccess() ? InviteMembers::class : RegistrationSettings::class,
            ];
        }

        return $steps;
    }

    public function createDefaultGroupAction(): Action
    {
        return Action::make('createDefaultGroup')
            ->label(__('Create a %community%'))
            ->size('sm')
            ->color('gray')
            ->visible(fn (): bool => Group::query()->doesntExist())
            ->modalWidth('md')
            ->modalSubmitActionLabel(__('Create'))
            ->schema([
                TextInput::make('name')
                    ->label(__('Name'))
                    ->required()
                    ->trim()
                    ->maxLength(64),
            ])
            ->action(function (array $data): void {
                $this->createDefaultGroup($data['name']);
                Notification::make()->success()->title(__('Saved'))->send();
            });
    }

    /** With what the member pages' own form starts from. */
    private function createDefaultGroup(string $name): void
    {
        $group = DB::transaction(function () use ($name): Group {
            $group = app(CreateGroup::class)(PanelActor::current(), new GroupFormData(
                name: $name,
                description: null,
                registerPolicy: JoinPolicy::Open,
                categoryId: null,
                isJoinNotificationEnabled: true,
                topicReadAccess: TopicReadAccess::Everyone,
                topicPostAuthority: TopicPostAuthority::Members,
            ));
            $group->update(['is_default' => true]);

            return $group;
        });

        // Someone registered while the dialog was open.
        if (! self::alone()) {
            app(AddAllMembers::class)($group);
        }

        app(RecordAdminOperation::class)(
            AdminOperationType::GroupMadeDefault,
            PanelActor::current(),
            subject: AdminOperationSubject::Group,
            subjectId: (int) $group->getKey(),
            details: ['name' => $group->name],
        );
    }

    private static function alone(): bool
    {
        return Member::query()
            ->whereNull('owner_member_id')
            ->whereKeyNot(Filament::auth()->id())
            ->doesntExist();
    }

    /** A developer's copy, where the settings of a production site would be wrong advice. */
    private static function onAnOwnMachine(): bool
    {
        return config('app.env') === 'local' && self::loopback(request()->getHost());
    }

    /** Outside production the setting is off by default, so off is a choice in production alone. */
    private static function plainHttpOnPurpose(): bool
    {
        $url = rtrim((string) config('app.url'), '/');

        return config('app.env') === 'production'
            && ! config('openpne.security.force_https')
            && ! self::loopback((string) parse_url($url, PHP_URL_HOST))
            && InstalledCheck::usableAppUrl((string) preg_replace('/\Ahttp:/i', 'https:', $url));
    }

    private static function loopback(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
