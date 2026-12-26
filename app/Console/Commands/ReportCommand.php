<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsWebCheck;
use App\Database\DatabaseServerProbe;
use App\SiteCheck\BeforeInstallCheck;
use App\SiteCheck\InstalledCheck;
use App\SiteCheck\PhpCommand;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\SiteLayout;
use App\SiteCheck\SqliteSupport;
use App\SiteReport\SiteReport;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** See docs/internals/runtime.md, "Report for an AI". */
class ReportCommand extends Command
{
    use RunsWebCheck;

    protected $signature = 'openpne:report
        {--without-web : Do not fetch the site from its address}
        {--lang= : ja or en}';

    protected $description = 'Print the state of the site to hand to an AI, without members\' data, addresses or secrets';

    public function handle(): int
    {
        $lang = $this->option('lang');
        if ($lang !== null && ! in_array($lang, ['ja', 'en'], true)) {
            $this->error("Unknown language [{$lang}]. Expected ja or en.");

            return self::FAILURE;
        }

        $layout = $this->laravel->bound(SiteLayout::class) ? $this->laravel->make(SiteLayout::class) : SiteLayout::of($this->laravel);
        $installed = file_exists($layout->envFile);
        $sqlite = $this->laravel->make(SqliteSupport::class);
        $php = $this->laravel->make(PhpCommand::class);

        $findings = (new BeforeInstallCheck($layout, $sqlite, $php))->run($installed);
        if ($installed) {
            array_push($findings, ...(new InstalledCheck($layout, $this->laravel->make('migrator'), $this->laravel->make(DatabaseServerProbe::class), $sqlite, $php, $this->laravel->make(SettingsCheck::class)))->run());
            if (! $this->option('without-web')) {
                array_push($findings, ...$this->runWebCheck($layout));
            }
        }

        $report = $this->laravel->make(SiteReport::class, ['layout' => $layout])
            ->render($findings, $lang ?? CheckCommand::shellLocale() ?? (config('app.locale') === 'ja' ? 'ja' : 'en'));
        $this->output->write($report, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
