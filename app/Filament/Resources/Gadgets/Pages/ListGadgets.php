<?php

namespace App\Filament\Resources\Gadgets\Pages;

use App\Filament\Concerns\PhoneSurfaceSubheading;
use App\Filament\Resources\Gadgets\GadgetResource;
use App\Filament\Resources\Pages\ListPage;
use App\Services\GadgetService;
use Filament\Actions\CreateAction;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListGadgets extends ListPage
{
    use PhoneSurfaceSubheading;

    protected static string $resource = GadgetResource::class;

    protected function phoneSurfaceNote(): string
    {
        return __('Gadgets appear only on the Classic screens: every phone visitor gets the Modern screens. The Modern home shows its own notice and the Modern login screen its own message, edited under Settings > Home & notice settings and Settings > Login page settings.');
    }

    protected function getHeaderActions(): array
    {
        return [
            // Carry the current context tab into Create so the form's Placement (and its page diagram) is
            // pre-selected to the page the operator was just looking at.
            CreateAction::make()
                ->url(fn (): string => GadgetResource::getUrl('create', ['context' => $this->activeTab])),
        ];
    }

    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        parent::reorderTable($order, $draggedRecordKey);
        app(GadgetService::class)->clearCache();
    }

    /**
     * One tab per context, so each list (and its drag-reorder) stays scoped to a single context. The
     * service derives per-zone order from this single context-wide sort, so a context tab is enough.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = [];
        foreach (GadgetResource::contextOptions() as $context => $label) {
            $tabs[$context] = Tab::make($label)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('context', $context));
        }

        return $tabs;
    }
}
