<?php

namespace App\Features\Group\Data;

use App\Features\Group\JoinPolicy;
use App\Features\GroupTools\ToolPlacement;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;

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
        /** null leaves it as it is */
        public ?ToolPlacement $toolPlacement = null,
    ) {}
}
