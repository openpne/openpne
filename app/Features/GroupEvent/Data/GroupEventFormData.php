<?php

namespace App\Features\GroupEvent\Data;

use App\Support\BodyFormat;

/**
 * Dates are carried as strings (the form sends Y-m-d) and cast on the model; open_date_comment is
 * '' when omitted, as OpenPNE 3 stores empty rather than null.
 */
final readonly class GroupEventFormData
{
    public function __construct(
        public string $name,
        public string $body,
        public string $open_date,
        public string $open_date_comment,
        public string $area,
        public ?string $application_deadline,
        public ?int $capacity,
        // null when the request omitted format: create defaults to Plain, update preserves the current.
        public ?BodyFormat $format = null,
        // H:i, or '' for no time. Null when the request omitted the field, as a form opened before the
        // field existed does: update then preserves the current.
        public ?string $open_time = null,
        /** @var list<SlotData>|null null when the request omitted them, as Classic's form does: update then preserves the current */
        public ?array $slots = null,
        // Null when the request omitted it: create then takes it as on, and update preserves the current.
        public ?bool $accepts_waiting = null,
    ) {}
}
