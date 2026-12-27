<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\AdminApp;
use App\Admin\Items\ItemsScreen;
use App\Admin\Operations\PanelOperationRecorder;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Controllers\Controller;
use App\Support\SameOriginReferer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The list and the form of every {@see ItemsScreen}. */
final class ItemsController extends Controller
{
    public function __construct(private readonly PanelOperationRecorder $recorder) {}

    public function index(Request $request, string $items): Response
    {
        return Inertia::render('items', $this->screen($items)->listProps($this->tab($request)));
    }

    public function create(Request $request, string $items): Response
    {
        $screen = $this->screen($items);

        return Inertia::render($screen::formPage(), $screen->pageProps($screen->blank($this->tab($request))));
    }

    public function edit(string $items, int $id): Response
    {
        $screen = $this->screen($items);

        return Inertia::render($screen::formPage(), $screen->pageProps($screen->query()->findOrFail($id)));
    }

    public function store(Request $request, string $items): RedirectResponse
    {
        $screen = $this->screen($items);

        return $this->save($request, $screen, $screen->blank(''));
    }

    public function update(Request $request, string $items, int $id): RedirectResponse
    {
        $screen = $this->screen($items);

        return $this->save($request, $screen, $screen->query()->findOrFail($id));
    }

    public function destroy(string $items, int $id): RedirectResponse
    {
        $screen = $this->screen($items);
        $item = $screen->query()->find($id);
        if ($item === null) {
            return redirect($screen->listUrl(), 303)->with('status', __('Deleted.'));
        }
        abort_unless($screen->deletable($item), 403);

        $list = $screen->listUrl($item);
        $this->recorder->deleting($item, fn () => $screen->delete($item), screen: $screen);
        $screen->clearCaches();

        return redirect($list, 303)->with('status', __('Deleted.'));
    }

    public function reorder(Request $request, string $items): RedirectResponse
    {
        $screen = $this->screen($items);
        abort_unless($screen::ORDERED, 404);
        $ids = array_map(intval(...), $request->validate(['ids' => ['required', 'array', 'max:1000'], 'ids.*' => ['integer', 'distinct']])['ids']);

        $this->recorder->reordering($screen::model(), fn () => $screen->reorder(array_values($ids)), $screen);
        $screen->clearCaches();

        return redirect(SameOriginReferer::or($request, $screen->listUrl()), 303);
    }

    public function enable(Request $request, string $items, int $id): RedirectResponse
    {
        $screen = $this->screen($items);
        $item = $screen->query()->findOrFail($id);
        abort_unless($item->hasCast('is_enabled'), 404);
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        $this->recorder->editing($item);
        $item->update(['is_enabled' => $enabled]);
        $this->recorder->saved($item, created: false, screen: $screen);
        $screen->clearCaches();

        return redirect(SameOriginReferer::or($request, $screen->listUrl()), 303);
    }

    private function save(Request $request, ItemsScreen $screen, Model $item): RedirectResponse
    {
        $sent = $request->except(['_method', '_token']);
        $values = $screen->complete($item, $sent);
        $values = Validator::make($values, $screen->rules($item, $values), attributes: $screen->attributes())->validate();

        $created = ! $item->exists;
        if (! $created) {
            $this->recorder->editing($item);
        }
        try {
            $screen->save($item, $values, array_map(strval(...), array_keys($sent)));
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            // The action undid its own writes; the form stays open to retry, instead of a 500.
            throw ValidationException::withMessages(['image' => $e::userMessage()]);
        }
        $screen->clearCaches();
        $this->recorder->saved($item, $created, $screen);

        return redirect($screen->afterSaveUrl($item), 303)->with('status', __('Saved'));
    }

    private function tab(Request $request): string
    {
        $tab = $request->query('tab');

        return is_string($tab) ? $tab : '';
    }

    /** @return ItemsScreen<Model> */
    private function screen(string $slug): ItemsScreen
    {
        $screen = AdminApp::items()[$slug];
        abort_unless($screen::canAccess(), 403);

        return app($screen);
    }
}
