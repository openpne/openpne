<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Services\SnsSettingService;
use App\Support\OperatorContent;
use App\Support\SnsSettingKey;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Empties one of the texts printed as written on every page or on the login screen, for a mistake in it that keeps administrators from signing in (docs/internals/security.md, "Administrator content"). */
class ClearHtmlCommand extends Command
{
    /** @var list<SnsSettingKey> */
    public const array HTML = [
        SnsSettingKey::PcHtmlHead,
        SnsSettingKey::PcHtmlTop2,
        SnsSettingKey::PcHtmlTop,
        SnsSettingKey::PcHtmlBottom2,
        SnsSettingKey::PcHtmlBottom,
        SnsSettingKey::FooterBefore,
        SnsSettingKey::FooterAfter,
        SnsSettingKey::ModernHtmlHead,
        SnsSettingKey::ModernHtmlBodyEnd,
    ];

    /** @var list<SnsSettingKey> */
    private const array ITEMS = [...self::HTML, SnsSettingKey::LoginMessage, SnsSettingKey::CustomCss];

    protected $signature = 'openpne:clear-html {item? : The name of the text to empty, as the list prints it; without one, lists them}';

    protected $description = 'List the HTML and CSS inserted into every page and the login screen message, or empty one that breaks the login screen (lockout recovery)';

    public function handle(SnsSettingService $settings): int
    {
        $given = $this->argument('item');
        if ($given === null) {
            return $this->list($settings);
        }

        $key = SnsSettingKey::tryFrom(trim((string) $given));
        if ($key === null || ! in_array($key, self::ITEMS, true)) {
            $this->components->error('No such text. Run the command without a name to list them.');

            return self::FAILURE;
        }

        $held = (string) $settings->stored($key);
        if ($held === '') {
            // The pages read a cache, which can outlive a row emptied by hand.
            $settings->clearCache();
            $this->info("{$key->value} is already empty.");

            return self::SUCCESS;
        }

        // First, so that no failure loses it, and without the control characters, which a terminal obeys.
        $this->output->writeln((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $held), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
        $this->newLine();

        $before = SettingsSnapshot::ofSettings([$key]);
        if (! $settings->putIfUnchanged($key, $held, '')) {
            $this->components->error("Someone saved {$key->value} just now, so nothing was emptied. Look at the site, and run this again if it is still broken.");

            return self::FAILURE;
        }
        $before->record(null, null);

        $this->info("Emptied {$key->value}. It held the text above, which can be corrected and saved again in the admin panel.");

        return self::SUCCESS;
    }

    private function list(SnsSettingService $settings): int
    {
        foreach (self::ITEMS as $key) {
            $bytes = strlen((string) $settings->stored($key));
            $this->line(sprintf('%-22s %s', $key->value, $bytes === 0 ? 'empty' : "{$bytes} bytes"));
        }
        if (! OperatorContent::rawHtml()) {
            $this->line('OPENPNE_OPERATOR_RAW_HTML is off, so no page prints this HTML now; the custom CSS (customizing_css) is in use, and the login screen message (login_message) without what could break the screen.');
        }

        return self::SUCCESS;
    }
}
