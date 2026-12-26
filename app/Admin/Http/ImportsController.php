<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Imports\ImportScreen;
use App\Admin\Operations\PanelActor;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Import\Actions\ImportAttachment;
use App\Features\Import\Actions\ImportPosts;
use App\Features\Import\Actions\LinkImportedAuthor;
use App\Features\Import\Actions\OpenImport;
use App\Features\Import\ImportedPost;
use App\Features\Import\Origin;
use App\Features\Import\PostKind;
use App\Features\Import\Queries\MissingFiles;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\ImportedAuthor;
use App\Models\ImportedGroup;
use App\Models\Member;
use App\Rules\PostUpload;
use App\Support\Database\SearchCollation;
use App\Support\SameOriginReferer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Takes what the browser read out of an import file, in many small requests: no host's upload limit has to hold the file,
 * and no request runs long (docs/internals/importing.md).
 */
final class ImportsController extends Controller
{
    public const int BATCH = 200;

    /** The slots a post's files are numbered by. */
    private const int MAX_FILES = 200;

    public function index(Request $request): Response
    {
        return Inertia::render('imports', (new ImportScreen)->toProps($request->integer('import') ?: null));
    }

    /** Which of the file's groups came in before, and which of their names a group has already. */
    public function known(Request $request): JsonResponse
    {
        ['source' => $source, 'groups' => $asked] = $request->validate([
            'source' => ['required', 'string', 'max:64'],
            'groups' => ['required', 'array', 'list', 'max:500'],
            'groups.*.id' => ['required', 'string', 'max:500'],
            'groups.*.name' => ['required', 'string', 'max:64'],
        ]);
        $origins = array_map(static fn (array $each): string => Origin::group($source, $each['id']), $asked);
        $imports = ImportedGroup::query()->with('group')->whereIn('origin', $origins)->orderBy('id')->get()->groupBy('origin');
        $taken = Group::query()->whereIn('name', array_column($asked, 'name'))->pluck('name')->flip();

        return response()->json(array_map(static fn (array $each, string $origin): array => [
            'imports' => $imports->get($origin, collect())->map(static fn (ImportedGroup $import): array => ['id' => $import->id, 'name' => $import->group->name])->values()->all(),
            'taken' => $taken->has($each['name']),
        ], $asked, $origins));
    }

    public function open(Request $request, OpenImport $open, RecordAdminOperation $record): JsonResponse
    {
        $asked = $request->validate([
            'source' => ['required', 'string', 'max:64'],
            'id' => ['required', 'string', 'max:500'],
            'name' => ['required', 'string', 'max:64', Rule::unique('groups', 'name')],
        ], attributes: ['name' => __('Name')]);
        $import = $open(PanelActor::current(), $asked['source'], $asked['id'], $asked['name']);
        $record(
            AdminOperationType::GroupImported,
            PanelActor::current(),
            subject: AdminOperationSubject::Group,
            subjectId: (int) $import->group_id,
            details: ['name' => $asked['name'], 'source' => $asked['source']],
        );

        return response()->json(['id' => $import->id]);
    }

    public function posts(Request $request, ImportedGroup $import, ImportPosts $write): JsonResponse
    {
        $rows = $request->validate(['posts' => ['required', 'array', 'list', 'max:'.self::BATCH], ...ImportedPost::rules('posts.*.')])['posts'];

        return response()->json(['added' => $write($import, array_map(ImportedPost::of(...), $rows))]);
    }

    public function missing(Request $request, ImportedGroup $import, MissingFiles $missing): JsonResponse
    {
        $asked = $request->validate([
            'posts' => ['required', 'array', 'list', 'max:'.self::BATCH],
            'posts.*.kind' => ['required', Rule::enum(PostKind::class)],
            'posts.*.id' => ['required', 'string', 'max:500'],
            'posts.*.count' => ['required', 'integer', 'between:1,'.self::MAX_FILES],
        ])['posts'];

        return response()->json($missing($import, array_map(static fn (array $each): array => ['kind' => PostKind::from($each['kind']), 'id' => $each['id'], 'count' => (int) $each['count']], $asked)));
    }

    /** One file of one post. */
    public function file(Request $request, ImportedGroup $import, ImportAttachment $attach): JsonResponse
    {
        $asked = $request->validate([
            'post' => ['required', 'json'],
            'number' => ['required', 'integer', 'between:1,'.self::MAX_FILES],
            'file' => ['required', 'file', new PostUpload(__('Attachment'))],
        ]);
        $post = ImportedPost::of(Validator::make((array) json_decode($asked['post'], true), ImportedPost::rules(''))->validate());
        try {
            return response()->json(['added' => $attach($import, $post, (int) $asked['number'], $request->file('file'))]);
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            throw ValidationException::withMessages(['file' => $e::userMessage()]);
        }
    }

    /** Members by name, for the one an author is. */
    public function people(Request $request): JsonResponse
    {
        $words = (string) $request->validate(['name' => ['required', 'string', 'max:255']])['name'];

        return response()->json(SearchCollation::whereContains(Member::query()->with('avatar.file')->whereNull('owner_member_id'), 'name', $words)
            ->orderBy('id')->limit(10)->get()->map(ImportScreen::member(...)));
    }

    public function link(Request $request, ImportedAuthor $author, LinkImportedAuthor $link, RecordAdminOperation $record): RedirectResponse
    {
        $id = $request->validate(['member' => ['present', 'nullable', 'integer', Rule::exists('members', 'id')->whereNull('owner_member_id')]])['member'];
        $before = $author->member_id;
        $link($author, $id === null ? null : Member::query()->findOrFail($id));
        $about = $id ?? $before;
        $record(
            $id === null ? AdminOperationType::ImportedAuthorUnlinked : AdminOperationType::ImportedAuthorLinked,
            PanelActor::current(),
            memberId: $about === null ? null : (int) $about,
        );

        return redirect(SameOriginReferer::or($request, ImportScreen::getUrl()), 303)->with('status', __('Saved'));
    }
}
