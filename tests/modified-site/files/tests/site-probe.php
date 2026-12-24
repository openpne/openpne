<?php

declare(strict_types=1);

// Asks the site for what SITE-CHANGES.md lists. The site it runs in is the one it asks.
//
//   php tests/site-probe.php seed|check

use App\Http\Middleware\EnsureAdministrator;
use App\Models\Diary;
use App\Models\Member;
use App\Site\SiteLink;
use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel as Web;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Console::class)->bootstrap();

$fail = static function (string $message): never {
    fwrite(STDERR, "::error::the modified site: $message\n");
    exit(1);
};
$email = 'office@example.com';

if (($argv[1] ?? null) === 'seed') {
    $member = Member::create(['name' => 'Office', 'email' => $email, 'password' => 'office-pass-for-the-archive-1']);
    $member->forceFill(['admin_granted_at' => now()])->save();
    SiteLink::create(['title' => 'The city library', 'url' => 'https://library.example.com/']);
    echo "site probe: a link and an administrator\n";
    exit(0);
}

if (($argv[1] ?? null) === 'page') {
    [, , $path, $text] = $argv;
    Auth::guard('member')->setUser(Member::where('email', $email)->firstOrFail());
    // The panel asks for the password again, in a session that this has none of.
    app()->bind(EnsureAdministrator::class, fn (): object => new class
    {
        public function handle(Request $request, Closure $next): mixed
        {
            return $next($request);
        }
    });
    $response = app(Web::class)->handle(Request::create(config('app.url').$path));
    if ($response->getStatusCode() !== 200) {
        $fail("$path answered {$response->getStatusCode()}: ".($response->exception?->getMessage() ?? $response->headers->get('Location')));
    }
    str_contains((string) $response->getContent(), $text) || $fail("$path does not show \"$text\"");
    echo "$path shows \"$text\"\n";
    exit(0);
}

$ask = static function (string $path, string $text): void {
    // A process of its own for each page, as a web server gives it.
    passthru(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __FILE__, 'page', $path, $text])), $status);
    $status === 0 || exit(1);
};

Artisan::call('openpne:surface-mode', ['mode' => 'classic_default']);
$ask('/our-links', '<a href="https://library.example.com/">The city library</a>');
$ask('/', '/our-links">Our links</a>');
Artisan::call('openpne:surface-mode', ['mode' => 'modern_only']);
// The site before the update has the frontend of the release's archive, without this page.
if (str_contains((string) file_get_contents(public_path('build/manifest.json')), 'pages/site/links.tsx')) {
    $ask('/our-links', 'The city library');
}
$ask('/admin/site-links', 'The city library');

$title = 'Announced '.bin2hex(random_bytes(4));
$code = Artisan::call('site:announce', ['member' => Member::where('email', $email)->value('id'), 'title' => $title]);
($code === 0 && Diary::where('title', $title)->exists()) || $fail('site:announce wrote no entry: '.Artisan::output());
echo "site:announce wrote an entry\n";
