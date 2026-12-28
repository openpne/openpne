<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\RequiresReauth;
use App\Http\Requests\Concerns\ClaimsReauthGrant;
use App\Http\Requests\Member\ReauthConfirmRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A member's password is checked in the files listed here and nowhere else, so a new step-up cannot
 * skip the seam's second factor and locked-row verdict (docs/internals/security.md,
 * "Member re-authentication").
 */
class MemberReauthSeamTest extends TestCase
{
    private const PASSWORD_RULE = [
        'app/Auth/Reauth/RequiresReauth.php',
        'app/Http/Requests/Member/ReauthConfirmRequest.php',
    ];

    private const HASH_CHECK = [
        'app/Actions/Fortify/AuthenticateMember.php',
        // The token of a mailed link, not a password.
        'app/Auth/PasswordResetLink.php',
        'app/Auth/PasswordScheme.php',
        'app/Auth/Reauth/VerifiesReauthProof.php',
    ];

    public function test_the_member_password_rule_is_written_by_the_seam_alone(): void
    {
        $this->assertSame(self::PASSWORD_RULE, $this->filesMatching('/[\'"]current_password:member[\'"]/'));
    }

    public function test_a_raw_password_check_stays_in_the_listed_files(): void
    {
        $this->assertSame(self::HASH_CHECK, $this->filesMatching('/Hash::(driver\([^)]*\)->)?check\(|password_verify\(|->check\(\$[a-zA-Z>-]*[pP]assword/'));
    }

    public function test_every_purpose_is_asked_on_one_path(): void
    {
        $asked = $claimed = [];
        foreach ((new Finder)->files()->in(app_path('Http/Requests'))->name('*.php') as $file) {
            $class = 'App\\Http\\Requests\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! is_subclass_of($class, FormRequest::class)) {
                continue;
            }
            $traits = class_uses_recursive($class);
            if (in_array(RequiresReauth::class, $traits, true)) {
                $asked[] = (new $class)->reauthPurpose()->value;
            }
            if (in_array(ClaimsReauthGrant::class, $traits, true)) {
                $claimed[] = (new $class)->reauthPurpose()->value;
            }
        }

        $spent = [];
        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            preg_match_all('/ReauthGrants::claim\([^;]*?ReauthPurpose::(\w+)/', $file->getContents(), $matches);
            foreach ($matches[1] as $case) {
                $spent[] = constant(ReauthPurpose::class.'::'.$case)->value;
            }
        }

        foreach (ReauthPurpose::cases() as $purpose) {
            $granted = $purpose->grantSeconds() !== null;
            $this->assertSame($granted ? [] : [$purpose->value], array_values(array_unique(array_intersect($asked, [$purpose->value]))), "{$purpose->value} on the proof path");
            $this->assertSame($granted ? [$purpose->value] : [], array_values(array_unique(array_intersect($claimed, [$purpose->value]))), "{$purpose->value} carrying a grant");
            $this->assertSame($granted, in_array($purpose->value, $spent, true), "{$purpose->value} claimed by an action");
        }
    }

    public function test_the_check_that_runs_an_operation_sends_it_to_a_request_asking_for_that_purpose(): void
    {
        foreach (array_filter(ReauthPurpose::cases(), fn (ReauthPurpose $purpose): bool => $purpose->runsOnCheck()) as $purpose) {
            $operation = $purpose->operation(match ($purpose) {
                ReauthPurpose::PasswordHelpGive => '1-123456',
                ReauthPurpose::ExternalAccountConnect => 'google',
                default => '1',
            });
            $this->assertNotNull($operation, $purpose->value);
            $route = Route::getRoutes()->match(Request::create($operation['url'], strtoupper($operation['method'])));
            [$class, $method] = explode('@', (string) $route->getAction('uses'));

            $requests = array_values(array_filter(
                array_map(fn ($parameter): ?string => $parameter->getType() instanceof ReflectionNamedType ? $parameter->getType()->getName() : null, (new ReflectionMethod($class, $method))->getParameters()),
                fn (?string $type): bool => $type !== null && class_exists($type) && in_array(RequiresReauth::class, class_uses_recursive($type), true),
            ));
            $this->assertCount(1, $requests, $purpose->value);
            $request = new $requests[0];
            $this->assertSame($purpose, $request->reauthPurpose());
            // The Action verifies a target-bound proof after it found the target.
            if ($purpose->takesSubject()) {
                $this->assertTrue((new ReflectionMethod($request, 'verifiesReauthInAction'))->invoke($request), $purpose->value);
            }
        }
    }

    public function test_every_route_that_asks_for_a_proof_is_throttled(): void
    {
        $unthrottled = [];
        foreach (Route::getRoutes() as $route) {
            $action = $route->getAction('uses');
            if (! is_string($action) || ! str_contains($action, '@')) {
                continue;
            }
            [$class, $method] = explode('@', $action);
            foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()
                    && ($type->getName() === ReauthConfirmRequest::class || in_array(RequiresReauth::class, class_uses_recursive($type->getName()), true))
                    && ! collect($route->gatherMiddleware())->contains(fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle:'))) {
                    $unthrottled[] = $route->uri();
                }
            }
        }

        $this->assertSame([], $unthrottled);
    }

    /** @return list<string> */
    private function filesMatching(string $pattern): array
    {
        $found = [];
        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php')->contains($pattern) as $file) {
            $found[] = str_replace(base_path().'/', '', $file->getRealPath());
        }
        sort($found);

        return $found;
    }
}
