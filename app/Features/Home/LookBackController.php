<?php

declare(strict_types=1);

namespace App\Features\Home;

use App\Features\Home\Data\SourceRef;
use App\Features\Home\Queries\TalkMoments;
use App\Http\Controllers\Controller;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Response;

/** Takes a post out of the review of its year for everyone, and puts it back (docs/internals/home-issues.md, "The year in review"). */
final class LookBackController extends Controller
{
    public function omit(string $type, int $id): Response
    {
        LookBackOmissions::add($this->source($type, $id));

        return response()->noContent();
    }

    public function restore(string $type, int $id): Response
    {
        LookBackOmissions::remove($this->source($type, $id));

        return response()->noContent();
    }

    /** One answer for a post that is not there and for one that is somebody else's. */
    private function source(string $type, int $id): SourceRef
    {
        $model = HomeIssueSection::Stories->allowsSource($type) || $type === TalkMoments::alias() ? Relation::getMorphedModel($type) : null;
        $source = $model === null ? null : $model::query()->find($id);
        abort_unless(($source instanceof Diary || $source instanceof TimelinePost || $source instanceof GroupTopic || $source instanceof GroupEvent || $source instanceof GroupMessage)
            && LookBackOmissions::mayOmit($this->viewer(), $source), 404);

        return SourceRef::of($source);
    }
}
