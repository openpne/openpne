<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Imports\ImportScreen;
use App\Admin\Operations\PanelActor;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\TalkImport\Actions\ImportAttachment;
use App\Features\TalkImport\Actions\ImportMessages;
use App\Features\TalkImport\Actions\LinkImportedAuthor;
use App\Features\TalkImport\Actions\OpenImport;
use App\Features\TalkImport\ImportedMessage;
use App\Features\TalkImport\ImportSource;
use App\Features\TalkImport\LinkedFile;
use App\Features\TalkImport\Queries\MissingFiles;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\ImportedAuthor;
use App\Models\Member;
use App\Models\TalkImport;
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
 * Takes what the browser read out of an export, in many small requests: no host's upload limit has to hold the export, and
 * no request runs long (docs/internals/talk-import.md).
 */
final class TalkImportsController extends Controller
{
    public const int BATCH = 200;

    /** The slots a message's files are numbered by. */
    private const int MAX_FILES = 200;

    public function index(Request $request): Response
    {
        return Inertia::render('talk-imports', (new ImportScreen)->toProps($request->integer('import') ?: null));
    }

    /** Which of the conversations came in before, and which of the names a group has already. */
    public function known(Request $request): JsonResponse
    {
        $asked = $request->validate([
            'conversations' => ['required', 'array', 'list', 'max:500'],
            'conversations.*.source' => ['required', Rule::enum(ImportSource::class)],
            'conversations.*.key' => ['required', 'string', 'max:500'],
            'conversations.*.name' => ['required', 'string', 'max:255'],
        ])['conversations'];
        $origin = static fn (array $each): string => $each['source'].ImportSource::origin($each['key']);
        $imports = TalkImport::query()->with('group')->whereIn('origin', array_map(static fn (array $each): string => ImportSource::origin($each['key']), $asked))->orderBy('id')->get()
            ->groupBy(static fn (TalkImport $import): string => $import->source->value.$import->origin);
        $taken = Group::query()->whereIn('name', array_column($asked, 'name'))->pluck('name')->flip();

        return response()->json(array_map(static fn (array $each): array => [
            'imports' => $imports->get($origin($each), collect())->map(static fn (TalkImport $import): array => ['id' => $import->id, 'name' => $import->group->name])->values()->all(),
            'taken' => $taken->has($each['name']),
        ], $asked));
    }

    public function open(Request $request, OpenImport $open, RecordAdminOperation $record): JsonResponse
    {
        $asked = $request->validate([
            'source' => ['required', Rule::enum(ImportSource::class)],
            'key' => ['required', 'string', 'max:500'],
            'name' => ['required', 'string', 'max:64', Rule::unique('groups', 'name')],
        ], attributes: ['name' => __('Name')]);
        $source = ImportSource::from($asked['source']);
        $import = $open(PanelActor::current(), $source, $asked['key'], $asked['name']);
        $record(
            AdminOperationType::TalkImported,
            PanelActor::current(),
            subject: AdminOperationSubject::Group,
            subjectId: (int) $import->group_id,
            details: ['name' => $asked['name'], 'source' => $source->label()],
        );

        return response()->json(['id' => $import->id]);
    }

    public function messages(Request $request, TalkImport $import, ImportMessages $write): JsonResponse
    {
        $rows = $request->validate(['messages' => ['required', 'array', 'list', 'max:'.self::BATCH], ...ImportedMessage::rules('messages.*.')])['messages'];

        return response()->json(['added' => $write($import, array_map(ImportedMessage::of(...), $rows))]);
    }

    public function missing(Request $request, TalkImport $import, MissingFiles $missing): JsonResponse
    {
        $asked = $request->validate([
            'messages' => ['required', 'array', 'list', 'max:'.self::BATCH],
            'messages.*.key' => ['required', 'string', 'max:500'],
            'messages.*.count' => ['required', 'integer', 'between:1,'.self::MAX_FILES],
        ])['messages'];

        return response()->json($missing($import, array_map(static fn (array $each): array => ['key' => $each['key'], 'count' => (int) $each['count']], $asked)));
    }

    /** One file of one message: sent along, or named by its address where the export only links to it. */
    public function file(Request $request, TalkImport $import, ImportAttachment $attach, LinkedFile $linked): JsonResponse
    {
        $asked = $request->validate([
            'message' => ['required', 'json'],
            'number' => ['required', 'integer', 'between:1,'.self::MAX_FILES],
            'file' => ['required_without:url', 'file', new PostUpload],
            'url' => ['required_without:file', 'string', 'max:2048'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $message = ImportedMessage::of(Validator::make((array) json_decode($asked['message'], true), ImportedMessage::rules(''))->validate());
        $number = (int) $asked['number'];
        if ($attach->taken($import, $message, $number)) {
            return response()->json(['added' => false]);
        }

        $file = $request->file('file') ?? $linked->fetch($import->source, $asked['url'], $asked['name'] ?? 'file');
        if ($file === null || Validator::make(['file' => $file], ['file' => [new PostUpload]])->fails()) {
            throw ValidationException::withMessages(['file' => __('This file could not be fetched.')]);
        }
        try {
            return response()->json(['added' => $attach($import, $message, $number, $file)]);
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
