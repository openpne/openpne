<?php

declare(strict_types=1);

namespace App\SiteReport;

use App\Console\Commands\CheckCommand;
use App\SiteCheck\SiteLayout;
use App\Support\ReleaseMarker;
use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\EntryParser;
use Dotenv\Parser\Lines;
use Dotenv\Parser\Parser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Throwable;

/**
 * openpne:report where the application does not start or the command breaks off. What Laravel prints then quotes the value
 * that is wrong, a password in .env included, and this command's output is made to be handed on. `artisan` asks before it
 * runs the command, so nothing here may need the application to have started.
 */
final readonly class FailedStart implements ExceptionHandler
{
    private function __construct(private Application $app, private ExceptionHandler $handler) {}

    /** The report of what stops the site, or null once it has started with no exception's message left to print. */
    public static function of(Application $app): ?string
    {
        // A warning quotes the value as well, on the screen or, for the command line, in a log that is the screen.
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');

        if (! $app->configurationIsCached() && ($name = self::unreadable($app->environmentFilePath())) !== null) {
            return self::text($app, [strtr(self::say($name === '' ? 'env_broken_somewhere' : 'env_broken'), [':name' => $name])]);
        }

        try {
            $app->make(Kernel::class)->bootstrap();
            $app->instance(ExceptionHandler::class, new self($app, $app->make(ExceptionHandler::class)));
        } catch (Throwable $e) {
            return self::text($app, self::failure($app, $e));
        }

        return null;
    }

    public function report(Throwable $e): void
    {
        $this->handler->report($e);
    }

    public function shouldReport(Throwable $e): bool
    {
        return $this->handler->shouldReport($e);
    }

    public function render($request, Throwable $e)
    {
        return $this->handler->render($request, $e);
    }

    public function renderForConsole($output, Throwable $e): void
    {
        // How the command was typed, such as an option it does not have.
        if ($e instanceof ExceptionInterface) {
            $this->handler->renderForConsole($output, $e);

            return;
        }
        $output->writeln(self::text($this->app, self::failure($this->app, $e)), $output::OUTPUT_RAW);
    }

    /** The name set by the first line of .env that cannot be read, '' where that has none, and null for a file that can. */
    private static function unreadable(string $file): ?string
    {
        if (! is_file($file)) {
            return null;
        }
        $written = (string) @file_get_contents($file);
        try {
            (new Parser)->parse($written);

            return null;
        } catch (InvalidFileException) {
            foreach (Lines::process(preg_split("/\r\n|\n|\r/", $written) ?: []) as $entry) {
                if (EntryParser::parse($entry)->error()->isDefined()) {
                    return preg_match('/^\s*(?:export\s+)?([A-Z][A-Z0-9_]*)\s*=/', $entry, $name) === 1 ? $name[1] : '';
                }
            }

            return '';
        }
    }

    /** @return list<string> */
    private static function failure(Application $app, Throwable $e): array
    {
        $shown = new Shown(SiteLayout::of($app));
        $places = [];
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            $file = $shown->sourceFile($frame['file'] ?? '');
            if ($file !== null && ($places === [] || ! str_starts_with($file, 'vendor/'))) {
                $places[] = '    '.$file.':'.($frame['line'] ?? 0);
            }
        }
        $code = Shown::code($e->getMessage());

        // The name of an anonymous class holds the path of its file.
        return [self::say('not_started'), '- '.explode("\0", $e::class)[0].($code === null ? '' : ' '.$code), ...array_slice(array_values(array_unique($places)), 0, 6)];
    }

    /** @param  list<string>  $lines */
    private static function text(Application $app, array $lines): string
    {
        return implode("\n", [
            self::say('title'),
            self::say('contents'),
            '',
            '## '.self::say('versions'),
            'OpenPNE: '.(ReleaseMarker::version() ?? self::say('no_release')),
            'PHP: '.PHP_VERSION.' ('.PHP_SAPI.'), '.PHP_OS_FAMILY,
            '',
            ...$lines,
            '',
        ]);
    }

    /** Read from the file, as there may be no translator. */
    private static function say(string $key): string
    {
        $asked = array_values(array_intersect(['--lang=ja', '--lang=en'], (array) ($_SERVER['argv'] ?? [])));
        $locale = $asked === [] ? CheckCommand::shellLocale() ?? 'en' : substr($asked[0], -2);

        return (require dirname(__DIR__, 2)."/lang/{$locale}/console.php")['report'][$key];
    }
}
