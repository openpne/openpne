<?php

namespace Tests\Feature\Filament;

use App\Features\AdminOperations\AdminOperationCategory;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationText;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\Actions\WithdrawMember;
use App\Filament\Pages\DesignSettings;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\MailTemplateSettings;
use App\Filament\Pages\RegistrationSettings;
use App\Filament\Pages\TermSettings;
use App\Filament\Resources\AdminOperations\Pages\ListAdminOperations;
use App\Filament\Resources\Diaries\Pages\ListDiaries;
use App\Filament\Resources\Files\Pages\ListFiles;
use App\Filament\Resources\Gadgets\Pages\EditGadget;
use App\Filament\Resources\GroupCategories\Pages\CreateGroupCategory;
use App\Filament\Resources\GroupCategories\Pages\EditGroupCategory;
use App\Filament\Resources\GroupEvents\Pages\ViewGroupEvent;
use App\Filament\Resources\GroupEvents\RelationManagers\EventMembersRelationManager;
use App\Filament\Resources\Groups\Pages\EditGroup;
use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Filament\Resources\GroupTopics\Pages\ListGroupTopics;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Navigations\Pages\EditNavigation;
use App\Filament\Resources\Navigations\Pages\ListNavigations;
use App\Filament\Resources\Pages\EditPage;
use App\Filament\Resources\Profiles\Pages\EditProfile;
use App\Filament\Resources\Profiles\RelationManagers\ProfileOptionsRelationManager;
use App\Mail\Template\MailTemplate;
use App\Models\AdminOperation;
use App\Models\Diary;
use App\Models\File;
use App\Models\Gadget;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Models\TimelinePost;
use App\Services\SnsSettingService;
use App\Services\TermService;
use App\Support\Housekeeping;
use App\Support\SnsSettingKey;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

/** docs/internals/administrators.md, "Operation history". */
class AdminOperationHistoryTest extends TestCase
{
    use ActsAsAdmin;
    use CapturesSecurityLog;
    use RefreshDatabase;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('en');
        Filament::setCurrentPanel('admin');
        $this->admin = $this->createAdmin();
        $this->actingAsAdmin($this->admin);
        AdminOperation::query()->delete();
    }

    private function only(AdminOperationType $type): AdminOperation
    {
        $all = AdminOperation::all();
        $this->assertCount(1, $all, 'recorded: '.$all->map(fn (AdminOperation $one): string => $one->operation->value)->implode(', '));
        $this->assertSame($type, $all[0]->operation);

        return $all[0];
    }

    private function assertByAdmin(AdminOperation $operation): void
    {
        $this->assertSame($this->admin->id, $operation->actor_id);
    }

    public function test_a_deleted_diary_is_recorded_without_its_title_or_text(): void
    {
        $this->captureSecurityLog();
        $diary = Diary::factory()->create(['title' => 'SECRET-TITLE', 'body' => 'SECRET-BODY']);

        Livewire::test(ListDiaries::class)->callTableAction('delete', $diary);

        $operation = $this->only(AdminOperationType::ContentDeleted);
        $this->assertByAdmin($operation);
        $this->assertSame($diary->member_id, $operation->member_id);
        $this->assertSame(AdminOperationSubject::Diary, $operation->subject);
        $this->assertSame($diary->id, $operation->subject_id);
        $this->assertSame(['posted_at' => $diary->created_at->getTimestamp()], $operation->details);
        $this->assertStringNotContainsString('SECRET', json_encode($operation->getAttributes()));

        $logged = $this->assertOneSecurityEvent('admin.operation');
        $this->assertSame('content.deleted', $logged['operation']);
        $this->assertSame((string) $diary->id, $logged['subject_id']);
        $this->assertStringNotContainsString('SECRET', json_encode($logged));
    }

    public function test_a_deleted_topic_names_its_group_but_not_its_title(): void
    {
        $topic = GroupTopic::factory()->create(['name' => 'SECRET-TITLE']);

        Livewire::test(ListGroupTopics::class)->callTableAction('delete', $topic);

        $operation = $this->only(AdminOperationType::ContentDeleted);
        $this->assertSame($topic->group->name, $operation->details['group']);
        $this->assertStringNotContainsString('SECRET', json_encode($operation->getAttributes()));
    }

    public function test_a_removed_participant_is_named(): void
    {
        $event = GroupEvent::factory()->create();
        $participant = GroupEventMember::factory()->create(['group_event_id' => $event->id]);

        Livewire::test(EventMembersRelationManager::class, ['ownerRecord' => $event, 'pageClass' => ViewGroupEvent::class])
            ->callTableAction('delete', $participant);

        $this->assertSame($participant->member_id, $this->only(AdminOperationType::ParticipantRemoved)->member_id);
    }

    public function test_group_operations(): void
    {
        $group = Group::factory()->create(['name' => 'Hikers', 'is_default' => false]);

        Livewire::test(ListGroups::class)->callTableAction('toggleDefault', $group);
        $this->assertSame('Hikers', $this->only(AdminOperationType::GroupMadeDefault)->details['name']);
        AdminOperation::query()->delete();

        Livewire::test(ListGroups::class)->callTableAction('addAllMembers', $group);
        $this->only(AdminOperationType::GroupMembersAdded);
        AdminOperation::query()->delete();

        Livewire::test(EditGroup::class, ['record' => $group->id])->fillForm(['name' => 'Climbers'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Climbers', $this->only(AdminOperationType::GroupUpdated)->details['name']);
        AdminOperation::query()->delete();

        Livewire::test(ListGroups::class)->callTableAction('delete', $group);
        $operation = $this->only(AdminOperationType::ContentDeleted);
        $this->assertSame('Climbers', $operation->details['name']);
        $this->assertNull($operation->member_id);
    }

    public function test_files_deleted_together_are_one_record(): void
    {
        $files = File::factory()->count(3)->create();

        Livewire::test(ListFiles::class)
            ->selectTableRecords($files->modelKeys())
            ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

        $this->assertDatabaseCount('files', 0);
        $this->assertSame(['count' => 3], $this->only(AdminOperationType::FilesDeleted)->details);
    }

    public function test_items_an_administrator_sets_up(): void
    {
        Livewire::test(CreateGroupCategory::class)->fillForm(['name' => 'Sports'])->call('create')->assertHasNoFormErrors();
        $this->assertSame('Sports', $this->only(AdminOperationType::ItemCreated)->details['name']);
        AdminOperation::query()->delete();

        $category = GroupCategory::where('name', 'Sports')->firstOrFail();
        Livewire::test(EditGroupCategory::class, ['record' => $category->id])->fillForm(['name' => 'Music'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Music', $this->only(AdminOperationType::ItemUpdated)->details['name']);
        AdminOperation::query()->delete();

        Livewire::test(EditGroupCategory::class, ['record' => $category->id])->callAction('delete');
        $this->assertSame('Music', $this->only(AdminOperationType::ItemDeleted)->details['name']);
    }

    /** A profile item's options are edited in a table inside its page, which raises no page event. */
    public function test_profile_item_options(): void
    {
        $profile = Profile::factory()->create(['form_type' => 'select', 'name' => 'custom_choice']);
        $manager = fn () => Livewire::test(ProfileOptionsRelationManager::class, ['ownerRecord' => $profile, 'pageClass' => EditProfile::class]);

        $manager()->callAction(TestAction::make(CreateAction::class)->table(), ['caption_ja' => 'Red'])->assertHasNoFormErrors();
        $this->assertSame('Red', $this->only(AdminOperationType::ItemCreated)->details['name']);
        AdminOperation::query()->delete();

        $option = ProfileOption::firstOrFail();
        $manager()->callAction(TestAction::make(EditAction::class)->table($option), ['caption_ja' => 'Blue'])->assertHasNoFormErrors();
        $this->assertSame('Blue', $this->only(AdminOperationType::ItemUpdated)->details['name']);
        AdminOperation::query()->delete();

        $manager()->callAction(TestAction::make(DeleteAction::class)->table($option));
        $this->assertSame('Blue', $this->only(AdminOperationType::ItemDeleted)->details['name']);
    }

    public function test_an_edit_that_changes_nothing_is_not_recorded(): void
    {
        $navigation = Navigation::create(['type' => 'secure_global', 'uri' => '/about', 'sort_order' => 1]);
        $navigation->setTranslation('ja_JP', 'About us');
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 1]);
        $profile = Profile::factory()->create(['form_type' => 'select', 'name' => 'custom_choice']);
        $option = $profile->options()->create(['sort_order' => 1]);
        $option->setLabel('ja_JP', 'Red');
        $pages = [
            EditNavigation::class => $navigation->id,
            EditGadget::class => $gadget->id,
            EditProfile::class => $profile->id,
            EditGroup::class => Group::factory()->create(['description' => ''])->id,
            EditGroupCategory::class => GroupCategory::factory()->create()->id,
        ];

        foreach ($pages as $page => $id) {
            Livewire::test($page, ['record' => $id])->call('save')->assertHasNoFormErrors();
            $this->assertSame(0, AdminOperation::count(), $page);
        }
        Livewire::test(ProfileOptionsRelationManager::class, ['ownerRecord' => $profile, 'pageClass' => EditProfile::class])
            ->callAction(TestAction::make(EditAction::class)->table($option))->assertHasNoFormErrors();
        Livewire::test(ListNavigations::class)->set('activeTab', 'secure_global')->call('reorderTable', [$navigation->id]);
        $this->assertDatabaseCount('admin_operations', 0);

        Livewire::test(EditNavigation::class, ['record' => $navigation->id])->fillForm(['caption_ja' => 'Contact'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Contact', $this->only(AdminOperationType::ItemUpdated)->details['name'], 'a label alone is a change');
    }

    public function test_every_edit_page_can_tell_an_edit_from_a_save_that_changes_nothing(): void
    {
        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            foreach ($resource::getPages() as $page) {
                if (is_subclass_of($page->getPage(), EditRecord::class)) {
                    $this->assertTrue(is_subclass_of($page->getPage(), EditPage::class), $page->getPage());
                }
            }
        }
    }

    public function test_a_row_another_administrator_deleted_meanwhile_is_not_recorded_again(): void
    {
        $diary = Diary::factory()->create();
        $page = Livewire::test(ListDiaries::class)->mountTableAction('delete', $diary);
        Diary::query()->delete();

        $page->callMountedTableAction();

        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_a_deleted_navigation_item_is_named_though_its_labels_go_with_it(): void
    {
        $navigation = Navigation::create(['type' => 'secure_global', 'uri' => '/about', 'sort_order' => 1]);
        $navigation->setTranslation('ja_JP', 'About us');

        Livewire::test(ListNavigations::class)->set('activeTab', 'secure_global')->callTableAction('delete', $navigation->fresh());

        $this->assertSame('About us', $this->only(AdminOperationType::ItemDeleted)->details['name']);
    }

    public function test_a_navigation_item_is_named_with_the_terms_of_its_caption(): void
    {
        $navigation = Navigation::create(['type' => 'secure_global', 'uri' => '/group/search', 'sort_order' => 1]);
        $navigation->setTranslation('ja_JP', '%community%検索');

        Livewire::test(ListNavigations::class)->set('activeTab', 'secure_global')->callTableAction('delete', $navigation->fresh());

        $this->app->setLocale('ja');
        $this->assertStringContainsString('グループ検索', AdminOperationText::headline($this->only(AdminOperationType::ItemDeleted)));
    }

    public function test_reordering(): void
    {
        $ids = array_map(fn (int $n): int => Navigation::create(['type' => 'secure_global', 'uri' => "/{$n}", 'sort_order' => $n])->id, [1, 2]);

        Livewire::test(ListNavigations::class)->set('activeTab', 'secure_global')->call('reorderTable', array_reverse($ids));

        $this->assertSame(AdminOperationSubject::Navigation, $this->only(AdminOperationType::ItemsReordered)->subject);
    }

    public function test_a_settings_save_names_what_changed_and_not_its_value(): void
    {
        $this->captureSecurityLog();

        Livewire::test(DesignSettings::class)->fillForm([SnsSettingKey::CustomCss->value => '.SECRET{}'])->call('save')->assertHasNoFormErrors();

        $operation = $this->only(AdminOperationType::SettingsChanged);
        $this->assertByAdmin($operation);
        $this->assertSame(['items' => ['customizing_css'], 'screen' => 'DesignSettings'], collect($operation->details)->sortKeys()->all());
        $this->assertStringNotContainsString('SECRET', json_encode($operation->getAttributes()));
        $logged = $this->assertOneSecurityEvent('admin.operation');
        $this->assertSame('customizing_css', $logged['items']);
        $this->assertStringNotContainsString('SECRET', json_encode($logged));
    }

    public function test_a_save_that_changes_nothing_is_not_recorded(): void
    {
        Livewire::test(RegistrationSettings::class)->call('save')->assertHasNoFormErrors();
        Livewire::test(TermSettings::class)->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_storing_the_defaults_a_gadget_was_drawn_with_is_not_recorded(): void
    {
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'diaryList', 'sort_order' => 0]);

        Livewire::test(EditGadget::class, ['record' => $gadget->getKey()])->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'max']);
        $this->assertDatabaseCount('admin_operations', 0);

        Livewire::test(EditGadget::class, ['record' => $gadget->getKey()])->fillForm(['config_max' => '10'])->call('save')->assertHasNoFormErrors();
        $this->assertDatabaseCount('admin_operations', 1);
    }

    /** The OpenPNE 3 upgrade stores every term, those left at their default included; the first save drops these rows. */
    public function test_dropping_a_term_row_that_held_the_default_is_not_recorded(): void
    {
        DB::table('term_overrides')->insert(['name' => 'friend', 'locale' => 'en', 'value' => TermService::defaults('en')['friend']]);

        Livewire::test(TermSettings::class)->call('save')->assertHasNoFormErrors();

        $this->assertDatabaseCount('term_overrides', 0);
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_terms_and_mail_templates(): void
    {
        Livewire::test(TermSettings::class)->set('data', array_map(
            fn (mixed $value): mixed => $value === 'friend' ? 'pal' : $value,
            Livewire::test(TermSettings::class)->get('data'),
        ))->call('save')->assertHasNoFormErrors();
        $this->assertSame('TermSettings', $this->only(AdminOperationType::SettingsChanged)->details['screen']);
        AdminOperation::query()->delete();

        $template = collect(MailTemplate::cases())->first(fn (MailTemplate $one): bool => $one->isSendable());
        Livewire::test(MailTemplateSettings::class)
            ->callAction(TestAction::make('edit')->table($template->value), ['ja__subject' => 'Changed'])
            ->assertHasNoFormErrors();
        $operation = $this->only(AdminOperationType::SettingsChanged);
        $this->assertSame([$template->value], $operation->details['items']);
        $this->assertSame($template->caption(), AdminOperationText::note($operation));
    }

    /** Every settings page with a form has to record its save. */
    public function test_every_settings_page_records_its_save(): void
    {
        $unrecorded = [];
        foreach ([...glob(app_path('Filament/Pages/*.php')), app_path('Filament/Support/SettingGroupPage.php')] as $file) {
            $source = file_get_contents($file);
            if (str_contains($source, 'function save(') && preg_match('/\$before->record\((self|static)::class, PanelActor::current\(\)\);/', $source) !== 1) {
                $unrecorded[] = basename($file);
            }
        }

        $this->assertSame([], $unrecorded);
    }

    public function test_member_operations(): void
    {
        $member = Member::factory()->create();

        Livewire::test(ListMembers::class)->callTableAction('ban', $member);
        $operation = $this->only(AdminOperationType::MemberBanned);
        $this->assertByAdmin($operation);
        $this->assertSame($member->id, $operation->member_id);
        AdminOperation::query()->delete();

        Livewire::test(ListMembers::class)->callTableAction('unban', $member);
        $this->only(AdminOperationType::MemberUnbanned);
        AdminOperation::query()->delete();

        Livewire::test(ListMembers::class)->callTableAction('delete', $member);
        $operation = $this->only(AdminOperationType::MemberWithdrawn);
        $this->assertSame('Withdrew Withdrawn member (ID: '.$member->id.')', AdminOperationText::headline($operation));
        $this->assertStringNotContainsString($member->name, json_encode($operation->getAttributes()), 'a withdrawn member leaves only an id');
    }

    public function test_a_member_withdrawing_is_not_an_operation(): void
    {
        app(WithdrawMember::class)(Member::factory()->create());

        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_invitations_are_counted_without_their_addresses(): void
    {
        Mail::fake();

        Livewire::test(InviteMembers::class)->fillForm(['emails' => "a@example.com\nb@example.com"])->call('send');

        $operation = $this->only(AdminOperationType::InvitationsSent);
        $this->assertSame(['count' => 2], $operation->details);
    }

    public function test_an_administrator_deleting_anothers_post_on_the_member_pages(): void
    {
        $post = TimelinePost::factory()->create();
        DB::table('timeline_posts')->where('id', $post->id)->update(['created_at' => null]); // the column allows it

        $this->post(route('timeline.delete', $post))->assertRedirect();

        $operation = $this->only(AdminOperationType::ContentDeleted);
        $this->assertByAdmin($operation);
        $this->assertSame($post->member_id, $operation->member_id);
        $this->assertSame(AdminOperationSubject::TimelinePost, $operation->subject);
    }

    public function test_an_administrators_own_post_is_not_an_operation(): void
    {
        $post = TimelinePost::factory()->create(['member_id' => $this->admin->id]);

        $this->post(route('timeline.delete', $post))->assertRedirect();

        $this->assertModelMissing($post);
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_commands_are_recorded_with_no_administrator(): void
    {
        $member = Member::factory()->create();

        $this->artisan('openpne:member:change-email', ['member' => $member->id, 'email' => 'new@example.com'])->assertSuccessful();
        $operation = $this->only(AdminOperationType::MemberEmailChanged);
        $this->assertNull($operation->actor_id);
        $this->assertStringNotContainsString('example.com', json_encode($operation->getAttributes()));
        AdminOperation::query()->delete();

        $this->artisan('openpne:capacity', ['which' => 'member', 'value' => '50'])->assertSuccessful();
        $this->assertSame(['items' => ['member_capacity']], $this->only(AdminOperationType::SettingsChanged)->details);
        AdminOperation::query()->delete();

        $this->artisan('openpne:surface-mode', ['mode' => 'modern_only'])->assertSuccessful();
        $this->assertSame(['items' => ['surface_mode']], $this->only(AdminOperationType::SettingsChanged)->details);
        AdminOperation::query()->delete();

        app(SnsSettingService::class)->put(SnsSettingKey::FooterAfter, '<p>x</p>');
        $this->artisan('openpne:convert-operator-html', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('admin_operations', 0);
        $this->artisan('openpne:convert-operator-html')->assertSuccessful();
        $operation = $this->only(AdminOperationType::SettingsChanged);
        $this->assertSame(['items' => ['footer_after']], $operation->details);
        $this->assertSame(SnsSettingKey::FooterAfter->label(), AdminOperationText::note($operation));
        $operation->details = ['items' => ['gadgets:1 (freeArea, home/contents)', 'banners:top_after']];
        $this->assertSame('Gadget, Banner', AdminOperationText::note($operation));
    }

    public function test_an_operation_stands_when_its_record_cannot_be_written(): void
    {
        $this->captureSecurityLog();
        $diary = Diary::factory()->create();
        Schema::drop('admin_operations');

        Livewire::test(ListDiaries::class)->callTableAction('delete', $diary)->assertNotified();

        $this->assertModelMissing($diary);
        $this->assertOneSecurityEvent('admin.operation');
    }

    public function test_the_list_shows_and_filters_but_offers_no_change(): void
    {
        $member = Member::factory()->create(['name' => '<b>Hanako</b>']);
        $record = fn (AdminOperationType $type, ?int $actor): AdminOperation => AdminOperation::create(['operation' => $type, 'actor_id' => $actor, 'member_id' => $member->id]);
        $ban = $record(AdminOperationType::MemberBanned, $this->admin->id);
        $email = $record(AdminOperationType::MemberEmailChanged, null);
        $gone = $record(AdminOperationType::MemberUnbanned, 99999);
        $settings = AdminOperation::create(['operation' => AdminOperationType::SettingsChanged, 'actor_id' => $this->admin->id, 'details' => ['screen' => 'NoLongerThere', 'items' => ['no_longer_there']]]);

        $page = Livewire::test(ListAdminOperations::class)
            ->assertCanSeeTableRecords([$settings, $gone, $email, $ban], inOrder: true)
            ->assertSee('Rejected the login of <b>Hanako</b> (ID: '.$member->id.')')
            ->assertSee('Command on the server')
            ->assertSee('Withdrawn member (ID: 99999)')
            ->assertSee('Changed settings');
        $this->assertSame([], $page->instance()->getTable()->getRecordActions());
        $this->assertSame([], $page->instance()->getTable()->getToolbarActions());

        $page->filterTable('actor', 'command')->assertCanSeeTableRecords([$email])->assertCanNotSeeTableRecords([$ban, $gone, $settings]);
        $page->resetTableFilters()->filterTable('actor', (string) $this->admin->id)->assertCanSeeTableRecords([$ban, $settings])->assertCanNotSeeTableRecords([$email, $gone]);
        $page->resetTableFilters()->filterTable('category', AdminOperationCategory::Settings->value)->assertCanSeeTableRecords([$settings])->assertCanNotSeeTableRecords([$ban, $email, $gone]);
    }

    /** As after going back to this version from a later one. */
    public function test_an_operation_this_version_does_not_know_does_not_break_the_list(): void
    {
        $known = AdminOperation::create(['operation' => AdminOperationType::MembersExported]);
        DB::table('admin_operations')->insert([
            ['operation' => 'later.kind', 'subject' => null, 'created_at' => now()],
            ['operation' => 'item.created', 'subject' => 'later_subject', 'created_at' => now()],
        ]);

        Livewire::test(ListAdminOperations::class)->assertSuccessful()->assertCanSeeTableRecords([$known])->assertCountTableRecords(1);
    }

    public function test_every_operation_reads_as_a_sentence_in_both_languages(): void
    {
        foreach (['en', 'ja'] as $locale) {
            app()->setLocale($locale);
            foreach (AdminOperationType::cases() as $type) {
                $operation = new AdminOperation(['operation' => $type, 'member_id' => 7, 'subject' => AdminOperationSubject::Diary, 'details' => ['name' => 'N', 'count' => 3]]);
                $this->assertDoesNotMatchRegularExpression('/:[a-z]+|%[a-z]+%/i', str_replace('ID: 7', '', AdminOperationText::headline($operation)), $type->value);
            }
        }
    }

    public function test_records_go_after_a_year(): void
    {
        $kept = AdminOperation::create(['operation' => AdminOperationType::MembersExported]);
        $old = AdminOperation::create(['operation' => AdminOperationType::MembersExported]);
        DB::table('admin_operations')->where('id', $kept->id)->update(['created_at' => now()->subYear()->addDay()]);
        DB::table('admin_operations')->where('id', $old->id)->update(['created_at' => now()->subYear()->subDay()]);

        app(Housekeeping::class)->run();

        $this->assertModelExists($kept);
        $this->assertModelMissing($old);
    }
}
