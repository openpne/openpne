<?php

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Admin\Items\GroupCategories;
use App\Admin\Items\ItemRow;
use App\Admin\Items\ItemsScreen;
use App\Admin\Members\InviteMembers;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationText;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\Actions\WithdrawMember;
use App\Mail\Template\MailTemplate;
use App\Models\AdminOperation;
use App\Models\Diary;
use App\Models\Gadget;
use App\Models\GroupCategory;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\TimelinePost;
use App\Services\SnsSettingService;
use App\Support\Housekeeping;
use App\Support\SnsSettingKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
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

    /** One of a site's own is no subject of OpenPNE's: its screen says what it is called. */
    public function test_an_item_of_a_sites_own_is_recorded_by_the_names_its_screen_gives(): void
    {
        $screen = new class extends ItemsScreen
        {
            public static function getNavigationGroup(): string
            {
                return 'Content';
            }

            public static function getNavigationLabel(): string
            {
                return 'Our links';
            }

            public static function itemLabel(): string
            {
                return 'Shop link';
            }

            /** Stands in for a model OpenPNE does not know. */
            public static function model(): string
            {
                return get_class(new class extends GroupCategory
                {
                    protected $table = 'group_categories';
                });
            }

            public static function formPage(): string
            {
                return 'link-form';
            }

            protected function row(Model $item): ItemRow
            {
                return new ItemRow('Our shop');
            }

            protected function values(Model $item): array
            {
                return [];
            }

            public function rules(Model $item, array $values): array
            {
                return [];
            }

            public function attributes(): array
            {
                return [];
            }

            public function save(Model $item, array $values, array $changed): void
            {
                $item->forceFill(['name' => 'Changed'])->save();
            }
        };
        $this->app->bind(GroupCategories::class, fn () => $screen);
        $one = $screen::model()::query()->forceCreate(GroupCategory::factory()->raw(['sort_order' => 1]));
        $two = $screen::model()::query()->forceCreate(GroupCategory::factory()->raw(['sort_order' => 2]));

        $this->post("/admin/group-categories/{$one->id}")->assertRedirect();
        $this->put('/admin/group-categories/order', ['ids' => [$two->id, $one->id]])->assertRedirect();
        $this->delete("/admin/group-categories/{$one->id}")->assertRedirect();

        // Equal, not the same: MySQL keeps the keys of a JSON object in an order of its own.
        $this->assertEquals([
            ['label' => 'Shop link', 'name' => 'Our shop'],
            ['label' => 'Shop link'],
            ['label' => 'Shop link', 'name' => 'Our shop'],
        ], AdminOperation::query()->orderBy('id')->get()->map(fn (AdminOperation $one): array => $one->details)->all());
    }

    public function test_a_deleted_diary_is_recorded_without_its_title_or_text(): void
    {
        $this->captureSecurityLog();
        $diary = Diary::factory()->create(['title' => 'SECRET-TITLE', 'body' => 'SECRET-BODY']);

        $this->delete("/admin/posts/diaries/{$diary->id}");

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

        $this->delete("/admin/posts/topics/{$topic->id}");

        $operation = $this->only(AdminOperationType::ContentDeleted);
        $this->assertSame($topic->group->name, $operation->details['group']);
        $this->assertStringNotContainsString('SECRET', json_encode($operation->getAttributes()));
    }

    public function test_a_removed_participant_is_named(): void
    {
        $event = GroupEvent::factory()->create();
        $participant = GroupEventMember::factory()->create(['group_event_id' => $event->id]);

        $this->delete("/admin/posts/participants/{$participant->id}");

        $this->assertSame($participant->member_id, $this->only(AdminOperationType::ParticipantRemoved)->member_id);
    }

    public function test_an_edit_that_changes_nothing_is_not_recorded(): void
    {
        $navigation = Navigation::create(['type' => 'secure_global', 'uri' => '/about', 'sort_order' => 1]);
        $navigation->setTranslation('ja_JP', 'About us');
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => 1]);
        $profile = Profile::factory()->create(['form_type' => 'select', 'name' => 'custom_choice']);
        $option = $profile->options()->create(['sort_order' => 1]);
        $option->setLabel('ja_JP', 'Red');
        $this->post("/admin/profiles/{$profile->id}", ['options' => [['id' => $option->id, 'caption_ja' => 'Red', 'caption_en' => '']]])->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/admin/group-categories/'.GroupCategory::factory()->create()->id)->assertSessionHasNoErrors()->assertRedirect();
        $this->post("/admin/navigations/{$navigation->id}")->assertSessionHasNoErrors()->assertRedirect();
        $this->post("/admin/gadgets/{$gadget->id}", ['config_title' => ''])->assertSessionHasNoErrors()->assertRedirect();
        $this->put('/admin/navigations/order', ['ids' => [$navigation->id]])->assertRedirect();
        $this->assertDatabaseCount('admin_operations', 0);

        $this->post("/admin/navigations/{$navigation->id}", ['caption_ja' => 'Contact'])->assertSessionHasNoErrors();
        $this->assertSame('Contact', $this->only(AdminOperationType::ItemUpdated)->details['name'], 'a label alone is a change');
    }

    public function test_a_deleted_navigation_item_is_named_though_its_labels_go_with_it(): void
    {
        $navigation = Navigation::create(['type' => 'secure_global', 'uri' => '/about', 'sort_order' => 1]);
        $navigation->setTranslation('ja_JP', 'About us');

        $this->delete("/admin/navigations/{$navigation->id}")->assertRedirect();

        $this->assertSame('About us', $this->only(AdminOperationType::ItemDeleted)->details['name']);
    }

    public function test_a_navigation_item_is_named_with_the_terms_of_its_caption(): void
    {
        $navigation = Navigation::create(['type' => 'secure_global', 'uri' => '/group/search', 'sort_order' => 1]);
        $navigation->setTranslation('ja_JP', '%community%検索');

        $this->delete("/admin/navigations/{$navigation->id}")->assertRedirect();

        $this->app->setLocale('ja');
        $this->assertStringContainsString('グループ検索', AdminOperationText::headline($this->only(AdminOperationType::ItemDeleted)));
    }

    public function test_reordering(): void
    {
        $ids = array_map(fn (int $n): int => Navigation::create(['type' => 'secure_global', 'uri' => "/{$n}", 'sort_order' => $n])->id, [1, 2]);

        $this->put('/admin/navigations/order', ['ids' => array_reverse($ids)])->assertRedirect();

        $this->assertSame(AdminOperationSubject::Navigation, $this->only(AdminOperationType::ItemsReordered)->subject);
    }

    public function test_a_settings_save_names_what_changed_and_not_its_value(): void
    {
        $this->captureSecurityLog();

        $this->put('/admin/design-settings', ['customizing_css' => '.SECRET{}'])->assertSessionHasNoErrors();

        $operation = $this->only(AdminOperationType::SettingsChanged);
        $this->assertByAdmin($operation);
        $this->assertSame(['items' => ['customizing_css'], 'screen' => 'DesignSettings'], collect($operation->details)->sortKeys()->all());
        $this->assertStringNotContainsString('SECRET', json_encode($operation->getAttributes()));
        $logged = $this->assertOneSecurityEvent('admin.operation');
        $this->assertSame('customizing_css', $logged['items']);
        $this->assertStringNotContainsString('SECRET', json_encode($logged));
    }

    public function test_storing_the_defaults_a_gadget_was_drawn_with_is_not_recorded(): void
    {
        $gadget = Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'diaryList', 'sort_order' => 0]);

        $this->post("/admin/gadgets/{$gadget->id}", ['config_max' => '5'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('gadget_configs', ['gadget_id' => $gadget->id, 'name' => 'max']);
        $this->assertDatabaseCount('admin_operations', 0);

        $this->post("/admin/gadgets/{$gadget->id}", ['config_max' => '10'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('admin_operations', 1);
    }

    public function test_a_mail_template(): void
    {
        $template = collect(MailTemplate::cases())->first(fn (MailTemplate $one): bool => $one->isSendable());
        $this->put("/admin/mail-template-settings/{$template->value}", ['ja__subject' => 'Changed'])->assertSessionHasNoErrors();
        $operation = $this->only(AdminOperationType::SettingsChanged);
        $this->assertSame([$template->value], $operation->details['items']);
        $this->assertSame($template->caption(), AdminOperationText::note($operation));
        $this->assertStringContainsString('Mail template settings', AdminOperationText::headline($operation));
    }

    public function test_every_settings_page_records_its_save(): void
    {
        $unrecorded = array_filter(AdminApp::settings(), function (string $screen): bool {
            $save = new ReflectionMethod($screen, 'save');
            $source = implode(array_slice(file($save->getFileName()), $save->getStartLine() - 1, $save->getEndLine() - $save->getStartLine() + 1));

            return preg_match('/\$before->record\((self|static)::class, \$actor\);/', $source) !== 1;
        });

        $this->assertSame([], array_values($unrecorded));
    }

    public function test_member_operations(): void
    {
        $member = Member::factory()->create();

        $this->post("/admin/members/{$member->id}/reject-login")->assertSessionHas('status');
        $operation = $this->only(AdminOperationType::MemberBanned);
        $this->assertByAdmin($operation);
        $this->assertSame($member->id, $operation->member_id);
        AdminOperation::query()->delete();

        $this->post("/admin/members/{$member->id}/allow-login")->assertSessionHas('status');
        $this->only(AdminOperationType::MemberUnbanned);
        AdminOperation::query()->delete();

        $this->post("/admin/members/{$member->id}/withdraw")->assertSessionHas('status');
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

        $this->post(InviteMembers::getUrl(), ['emails' => "a@example.com\nb@example.com"]);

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

        $this->delete("/admin/posts/diaries/{$diary->id}")->assertSessionHas('status');

        $this->assertModelMissing($diary);
        $this->assertOneSecurityEvent('admin.operation');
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
