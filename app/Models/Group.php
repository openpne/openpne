<?php

namespace App\Models;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTools\ToolPlacement;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\GroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'description', 'register_policy', 'topic_read_access', 'topic_post_authority', 'tool_placement', 'group_category_id', 'file_id', 'is_default', 'is_join_notification_enabled'])]
#[Hidden(['pending_admin_note'])]
class Group extends Model
{
    /** @use HasFactory<GroupFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    /** A group just made has not read the column's default. */
    protected $attributes = ['tool_placement' => 1];

    protected function casts(): array
    {
        return [
            'register_policy' => JoinPolicy::class,
            'topic_read_access' => TopicReadAccess::class,
            'topic_post_authority' => TopicPostAuthority::class,
            'tool_placement' => ToolPlacement::class,
            'is_default' => 'boolean',
            'is_join_notification_enabled' => 'boolean',
        ];
    }

    /**
     * Confirmed members only: a pending applicant is a `group_join_requests` row, not one of these.
     *
     * @return HasMany<GroupMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(GroupMember::class);
    }

    /** @return HasMany<GroupMember, $this> */
    public function managers(): HasMany
    {
        return $this->members()->whereIn('role', array_filter(GroupRole::cases(), fn (GroupRole $role): bool => $role->canManage()));
    }

    /**
     * @return BelongsToMany<Member, $this>
     */
    public function applicants(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'group_join_requests', 'group_id', 'member_id')
            ->withPivot('created_at');
    }

    /** @return HasMany<GroupTopic, $this> */
    public function topics(): HasMany
    {
        return $this->hasMany(GroupTopic::class);
    }

    /** @return HasMany<GroupCalendarEntry, $this> */
    public function calendarEntries(): HasMany
    {
        return $this->hasMany(GroupCalendarEntry::class);
    }

    /** @return HasMany<GroupTool, $this> */
    public function tools(): HasMany
    {
        return $this->hasMany(GroupTool::class);
    }

    /** @return HasMany<GroupEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(GroupEvent::class);
    }

    /** @return HasMany<GroupMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(GroupMessage::class);
    }

    /** @return BelongsTo<GroupCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(GroupCategory::class, 'group_category_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function pendingAdmin(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'pending_admin_member_id');
    }

    /** @return BelongsTo<File, $this> */
    public function image(): BelongsTo
    {
        return $this->belongsTo(File::class, 'file_id');
    }

    /** @return HasOne<GroupCover, $this> */
    public function cover(): HasOne
    {
        return $this->hasOne(GroupCover::class, 'group_id');
    }
}
