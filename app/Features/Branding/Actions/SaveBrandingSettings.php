<?php

declare(strict_types=1);

namespace App\Features\Branding\Actions;

use App\Files\FileUploader;
use App\Files\GeneratedIconRaster;
use App\Models\File;
use App\Services\SnsSettingService;
use App\Support\FaviconFallback;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Every File stored during this save is deleted again if anything later throws, a refused or
 * unavailable picture included — those still propagate for the caller to report. The
 * superseded token is re-read under a row lock inside the transaction rather than taken from the form
 * the admin rendered, so a concurrent save cannot leave its file orphaned.
 */
class SaveBrandingSettings
{
    public function __construct(
        private readonly FileUploader $uploader,
        private readonly SnsSettingService $settings,
        private readonly GeneratedIconRaster $raster,
    ) {}

    /**
     * @param  array<string, UploadedFile|null>  $files  keyed by the file setting's stored key: an
     *                                                   UploadedFile replaces it, null clears it, an
     *                                                   absent key keeps the stored token.
     * @param  ?string  $brandColor  null keeps the stored value and leaves the generated icon as drawn
     * @param  ?FaviconFallback  $fallback  null keeps the stored value
     * @param  (Closure(): void)|null  $with  other settings of the same save, written in its transaction
     */
    public function __invoke(?string $brandColor, array $files = [], ?FaviconFallback $fallback = null, ?Closure $with = null): void
    {
        // Reject unknown keys before storing anything: persist() would silently drop them and the
        // uploaded file would outlive the save as an orphan.
        $known = [
            SnsSettingKey::BrandLogoFile->value,
            SnsSettingKey::BrandLogoDarkFile->value,
            SnsSettingKey::BrandLogoWideFile->value,
            SnsSettingKey::BrandLogoWideDarkFile->value,
            SnsSettingKey::ClassicLogoFile->value,
            SnsSettingKey::BrandFaviconFile->value,
        ];
        if ($unknown = array_diff(array_keys($files), $known)) {
            throw new InvalidArgumentException('Not a branding file setting: '.implode(', ', $unknown));
        }

        /** @var list<File> $stored */
        $stored = [];

        try {
            $tokens = [];
            foreach ($files as $key => $upload) {
                if ($upload === null) {
                    $tokens[$key] = '';

                    continue;
                }

                $file = $this->uploader->store($upload, explicitVisibility: File::VISIBILITY_PUBLIC);
                $stored[] = $file;
                $tokens[$key] = $file->name;
            }

            $superseded = DB::transaction(function () use ($brandColor, $tokens, $fallback, $with): array {
                $superseded = $this->persist($brandColor, $tokens, $fallback);
                $with?->__invoke();

                return $superseded;
            }, attempts: 3);
        } catch (Throwable $e) {
            foreach ($stored as $file) {
                $file->delete();
            }

            throw $e;
        }

        // Before the deletes: a request that reads the old token from a stale cache would otherwise
        // be handed a file that is already gone.
        $this->settings->clearCache();

        // A new color, or an icon uploaded and taken away later, is the operator's way to have the generated icon drawn
        // again. A save that takes the uploaded one away needs the drawing at once.
        if ($brandColor !== null || ($files[SnsSettingKey::BrandFaviconFile->value] ?? null) !== null) {
            try {
                $this->raster->prune('');
            } catch (Throwable $e) {
                report($e);
            }
        }

        // After the commit: a byte deletion outside the database cannot be rolled back.
        foreach ($superseded as $token) {
            $file = File::where('name', $token)->first();

            if ($file !== null && $this->isOwnerlessPublicAsset($file)) {
                $file->delete();
            }
        }
    }

    /**
     * Only the keys this save changes are read and written, so a save of other keys never meets this
     * one on a row; a deadlock on the gap between absent rows is retried by the caller's transaction.
     *
     * @param  array<string, string>  $tokens
     * @return list<string> the file tokens this save superseded
     */
    private function persist(?string $brandColor, array $tokens, ?FaviconFallback $fallback): array
    {
        if ($brandColor !== null) {
            $this->write(SnsSettingKey::BrandColor, $brandColor);
        }

        $this->persistFallback($fallback);

        $superseded = [];

        foreach (SnsSettingKey::inGroup(SettingGroup::Branding) as $key) {
            if (! array_key_exists($key->value, $tokens)) {
                continue;
            }

            $current = (string) DB::table('sns_settings')
                ->where('key', $key->value)
                ->lockForUpdate()
                ->value('value');

            if ($current !== '' && $current !== $tokens[$key->value]) {
                $superseded[] = $current;
            }

            $this->write($key, $tokens[$key->value]);
        }

        // Judged on the stored rows: another save may have added the dark logo, or removed its
        // counterpart, after this form was drawn. A dark logo left alone would return under the next one.
        foreach ([
            [SnsSettingKey::BrandLogoFile, SnsSettingKey::BrandLogoDarkFile],
            [SnsSettingKey::BrandLogoWideFile, SnsSettingKey::BrandLogoWideDarkFile],
        ] as [$logo, $dark]) {
            if (array_intersect_key($tokens, [$logo->value => true, $dark->value => true]) === []) {
                continue;
            }

            $stored = DB::table('sns_settings')
                ->whereIn('key', [$logo->value, $dark->value])
                ->lockForUpdate()
                ->pluck('value', 'key');
            $darkToken = (string) ($stored[$dark->value] ?? '');

            if ((string) ($stored[$logo->value] ?? '') === '' && $darkToken !== '') {
                $superseded[] = $darkToken;
                $this->write($dark, '');
            }
        }

        return $superseded;
    }

    /**
     * Written only when it changes the effective value: the admin form sends the default on every
     * save, and a row holding the default would stop the upgrade's insert-if-absent stamp
     * (App\Upgrade\Runner\UpgradeRunner) from marking a migrated site.
     */
    private function persistFallback(?FaviconFallback $fallback): void
    {
        $key = SnsSettingKey::BrandFaviconFallback;

        if ($fallback === null) {
            return;
        }

        $stored = DB::table('sns_settings')->where('key', $key->value)->lockForUpdate()->value('value');

        if ($key->decode($stored === null ? null : (string) $stored) === $fallback) {
            return;
        }

        $this->write($key, $fallback);
    }

    /** An upsert, never updateOrInsert: under MySQL REPEATABLE READ its plain existence check reads a snapshot that misses a row a concurrent save has since inserted, and the insert then fails on the duplicate key. */
    private function write(SnsSettingKey $key, mixed $value): void
    {
        DB::table('sns_settings')->upsert(
            [['key' => $key->value, 'value' => $key->encode($key->coerce($value))]],
            ['key'],
            ['value'],
        );
    }

    /** Only this page's own ownerless public uploads are purged: a setting corrupted into pointing at a member's file must not take it down. */
    private function isOwnerlessPublicAsset(File $file): bool
    {
        return $file->explicit_visibility === File::VISIBILITY_PUBLIC
            && $file->related_entity_type === null
            && $file->related_entity_id === null;
    }
}
