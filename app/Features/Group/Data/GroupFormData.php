<?php

namespace App\Features\Group\Data;

use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Support\IdentityColor;

final readonly class GroupFormData
{
    public function __construct(
        public string $name,
        public ?string $description,
        public JoinPolicy $registerPolicy,
        public ?int $categoryId,
        public bool $isJoinNotificationEnabled,
        public TopicReadAccess $topicReadAccess,
        public TopicPostAuthority $topicPostAuthority,
        public ?IdentityColor $color = null,
        /** Whether the color is left as it is: Classic's form has none to send. */
        public bool $keepsColor = true,
    ) {}
}
