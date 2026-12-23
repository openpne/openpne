<?php

namespace App\Filament\Resources\Files\Pages;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Filament\Resources\Files\FileResource;
use App\Filament\Resources\Pages\ListPage;
use App\Filament\Support\PanelActor;
use App\Files\FileUploader;
use App\Files\FormUpload;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use App\Models\File;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;

class ListFiles extends ListPage
{
    protected static string $resource = FileResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        $maxDimension = UploadLimit::dimension();

        return [
            // Ownerless and explicitly public: the image is meant for custom HTML/CSS, so
            // PublicFileController must serve it to guests.
            Action::make('uploadImage')
                ->label(__('Upload image'))
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalDescription(__('Upload a public image to embed in custom HTML/CSS. The upload returns a login-free URL.'))
                ->schema([
                    FileUpload::make('image')
                        ->label(__('Image'))
                        ->image()
                        ->acceptedFileTypes(SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']))
                        ->maxSize(UploadLimit::kilobytes())
                        ->rules(["dimensions:max_width={$maxDimension},max_height={$maxDimension}"])
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $upload = FormUpload::single($data['image'] ?? null);
                    abort_unless($upload !== null, 422);

                    try {
                        $file = app(FileUploader::class)->store($upload, explicitVisibility: File::VISIBILITY_PUBLIC);
                    } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
                        // Don't 500 the panel on a refused picture: notify and halt the action.
                        Notification::make()->danger()->title($e::userMessage())->send();

                        throw new Halt;
                    }

                    app(RecordAdminOperation::class)(AdminOperationType::FileUploaded, PanelActor::current(), subject: AdminOperationSubject::File, subjectId: (int) $file->getKey());

                    Notification::make()
                        ->success()
                        ->title(__('Image uploaded'))
                        ->body(__('Public URL: :url', ['url' => $file->publicUrl()]))
                        ->persistent()
                        ->send();
                }),
        ];
    }
}
