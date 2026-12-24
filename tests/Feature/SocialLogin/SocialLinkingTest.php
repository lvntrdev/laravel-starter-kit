<?php

/*
|--------------------------------------------------------------------------
| Linking and unlinking: who may, when, and what is written about it
|--------------------------------------------------------------------------
*/

use App\Models\User;
use GuzzleHttp\Psr7\Response as ProviderResponse;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Lvntr\StarterKit\Domain\Impersonation\ImpersonationSession;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\LinkSocialAccountAction;
use Lvntr\StarterKit\Domain\SocialLogin\Actions\ReadSocialIdentityAction;
use Lvntr\StarterKit\Domain\SocialLogin\Models\SocialAccount;
use Lvntr\StarterKit\Domain\SocialLogin\SocialLinkIntent;
use Lvntr\StarterKit\Http\Middleware\PreventDuringImpersonation;
use Lvntr\StarterKit\StarterKitServiceProvider;
use Lvntr\StarterKit\Tests\Feature\SocialLogin\SocialLoginHttpTestCase;

require_once __DIR__.'/SocialLoginHttpTestCase.php';

uses(SocialLoginHttpTestCase::class);

/** The callback must refuse the link without asking the provider anything. */
function slkAssertNotLinked(string $consent): void
{
    test()->queueAnswers();

    test()->get(test()->callbackPath($consent))
        ->assertRedirect('/profile')
        ->assertSessionHas('error', test()->message(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED))
        ->assertSessionMissing(SocialLinkIntent::SESSION_KEY);

    expect(SocialAccount::query()->count())->toBe(0)
        ->and(test()->answersLeft())->toBe(2);
}

it('asks for a confirmed password to link and to unlink', function (?int $confirmedAgo): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user, provider: 'github');
    $this->actingAs($user);

    if ($confirmedAgo !== null) {
        $this->withSession(['auth.password_confirmed_at' => time() - $confirmedAgo]);
    }

    $this->postJson('/auth/google/link')->assertStatus(423)->assertSessionMissing(SocialLinkIntent::SESSION_KEY);
    $this->deleteJson('/auth/github/link')->assertStatus(423);

    expect(SocialAccount::query()->count())->toBe(1);
})->with(['never' => [null], 'too long ago' => [20_000]]);

it('does not link on an intent that is not for this user, provider and time', function (string $case): void {
    $user = $this->passkeyUser();
    $consent = $this->startLink($user);

    match ($case) {
        'another user' => $this->actingAs($this->passkeyUser('other@kit.test')),
        'another provider' => SocialLinkIntent::put(session()->driver(), 'github', $user),
        'expired' => $this->travel(SocialLinkIntent::LIFETIME_MINUTES + 1)->minutes(),
    };

    slkAssertNotLinked($consent);
})->with(['another user', 'another provider', 'expired']);

it('refuses a signed-in visitor who never asked to link', function (): void {
    // A guest's trip, finished by someone signed in: the state is good, the wish is missing.
    $consent = $this->consent();
    $this->actingAs($this->passkeyUser());

    slkAssertNotLinked($consent);
});

it('neither signs in nor links a guest who carries an intent', function (): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user);
    $consent = $this->startLink($user);
    auth()->guard()->logout();
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))
        ->assertRedirect(route('login'))
        ->assertSessionHas('status', $this->message(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED));

    $this->assertGuest();
    expect($this->answersLeft())->toBe(2);
});

it('refuses an account that another user linked', function (): void {
    $owner = $this->passkeyUser('owner@kit.test');
    $this->linkedAccount($owner);
    $consent = $this->startLink($this->passkeyUser());
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))
        ->assertRedirect('/profile')
        ->assertSessionHas('error', $this->message(LinkSocialAccountAction::MESSAGE_TAKEN));

    expect(SocialAccount::query()->sole()->user_id)->toBe($owner->getKey());
});

it('refuses a second account of the same provider', function (): void {
    $user = $this->passkeyUser();
    $this->linkedAccount($user, 'synthetic-first-id');
    $consent = $this->startLink($user);
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))
        ->assertRedirect('/profile')
        ->assertSessionHas('error', $this->message(LinkSocialAccountAction::MESSAGE_ALREADY_LINKED));

    expect(SocialAccount::query()->sole()->provider_user_id)->toBe('synthetic-first-id');
});

it('does not link after the password changed while the user was at the provider', function (): void {
    $consent = $this->startLink($this->passkeyUser());
    DB::table('users')->update(['password' => Hash::make('Another-Password-2!')]);
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))
        ->assertRedirect('/profile')
        ->assertSessionHas('error', $this->message(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED));

    expect(SocialAccount::query()->count())->toBe(0);
});

it('does not link on a request made under an older password, though the session is still valid', function (): void {
    $user = $this->passkeyUser();
    $consent = $this->startLink($user);
    // Changed in another tab: the session goes on, with the new password.
    $user->forceFill(['password' => Hash::make('Another-Password-2!')])->save();
    $this->actingAs($user->fresh());
    $this->queueAnswers();

    $this->get($this->callbackPath($consent))
        ->assertSessionHas('error', $this->message(LinkSocialAccountAction::MESSAGE_LINK_EXPIRED));

    expect(SocialAccount::query()->count())->toBe(0);
});

it('removes only the signed-in user\'s own link', function (): void {
    $this->linkedAccount($this->passkeyUser('owner@kit.test'));

    $this->actingAs($this->passkeyUser())
        ->withSession(['auth.password_confirmed_at' => time()])
        ->deleteJson('/auth/google/link')
        ->assertNotFound();

    expect(SocialAccount::query()->count())->toBe(1);
});

it('keeps the profile tab for a linked user after every provider was switched off', function (): void {
    Route::middleware('web')->get('/profile', fn () => Inertia::render('Profile/Index'))->name('profile');
    $linked = $this->passkeyUser('owner@kit.test');
    $this->linkedAccount($linked);
    $other = $this->passkeyUser();

    expect($this->actingAs($other)->socialProp('/profile')['can_manage'])->toBeTrue();

    $this->settings('social_login', ['google_enabled' => '0', 'github_enabled' => '0']);

    expect($this->actingAs($other)->socialProp('/profile')['can_manage'])->toBeFalse()
        ->and($this->actingAs($linked)->socialProp('/profile'))->toMatchArray(['providers' => [], 'can_manage' => true]);

    // An app that has not migrated yet must still open its profile page.
    Schema::drop('sk_social_accounts');
    expect($this->socialProp('/profile')['can_manage'])->toBeFalse();
});

// ── Impersonation ───────────────────────────────────────────────────────────

/**
 * Sign in as `$target` on behalf of a real operator, so the middleware takes
 * its deny-list branch and not the "operator lost the right" one.
 */
function slkImpersonate(User $target): User
{
    // Testbench drops what the provider appended to `web` when the kernel is resolved.
    app(HttpKernel::class);
    $provider = app()->getProvider(StarterKitServiceProvider::class);
    (new ReflectionMethod($provider, 'attachImpersonationGuardMiddleware'))->invoke($provider, app('router'));
    expect(Route::getMiddlewareGroups()['web'])->toContain(PreventDuringImpersonation::class);

    config(['starter-kit.impersonation' => ['enabled' => true, 'roles' => ['system_admin']]]);
    DB::table('roles')->insert(['name' => 'system_admin', 'guard_name' => 'web', 'sort_order' => 1]);

    $operator = test()->passkeyUser('operator@kit.test');
    $operator->assignRole('system_admin');

    test()->actingAs($target)->withSession(['auth.password_confirmed_at' => time()]);
    ImpersonationSession::put($operator, $target->getKey());

    return $operator;
}

it('blocks starting, finishing, linking and unlinking while impersonating', function (): void {
    $target = $this->passkeyUser();
    $this->linkedAccount($target, provider: 'github');
    // The target's own, valid link attempt: only the block stands in its way.
    $callback = $this->callbackPath($this->startLink($target));
    $this->queueAnswers();
    $operator = slkImpersonate($target);
    $blocked = (string) __(PreventDuringImpersonation::MESSAGE_KEY);
    expect($blocked)->not->toBe(PreventDuringImpersonation::MESSAGE_KEY);

    $this->get('/auth/google/redirect')->assertStatus(303)->assertSessionHas('error', $blocked);
    session()->forget('error');
    $this->get($callback)->assertStatus(303)->assertSessionHas('error', $blocked);
    $this->postJson('/auth/google/link')->assertForbidden()->assertJsonPath('message', $blocked);
    $this->deleteJson('/auth/github/link')->assertForbidden()->assertJsonPath('message', $blocked);
    // Reading the list stays open.
    $this->getJson('/social-accounts')->assertOk();

    expect(SocialAccount::query()->pluck('provider')->all())->toBe(['github'])
        ->and($this->answersLeft())->toBe(2)
        ->and(session(ImpersonationSession::IMPERSONATOR_ID))->toBe($operator->getKey());
    $this->assertAuthenticatedAs($target);
});

// ── What gets written down ──────────────────────────────────────────────────

it('keeps secrets, codes, tokens and provider ids out of logs, audit rows and pages', function (): void {
    DB::table('activity_log')->delete();
    $seen = [];

    // A failed code exchange whose error answer quotes everything.
    $consent = $this->consent();
    $this->socialite()->http->append(new ProviderResponse(400, [], (string) json_encode([
        'error' => 'invalid_grant',
        'error_description' => 'sentinel-client-secret sentinel-code sentinel-access-token sentinel-provider-id',
    ])));
    $this->get($this->callbackPath($consent))
        ->assertSessionHas('status', $this->message(ReadSocialIdentityAction::MESSAGE_FAILED));
    $seen[] = session('status');

    // A refused consent with a crafted error parameter.
    $this->get('/auth/google/callback?error=sentinel-code')->assertRedirect(route('login'));
    $seen[] = session('status');

    // Register and link, then sign in again.
    $this->trip()->assertRedirect(route('register'));
    $seen[] = $prop = $this->socialProp('/register');
    $this->register($prop['pending']['token'])->assertSessionHasNoErrors();
    auth()->guard()->logout();
    $this->travel(61)->seconds();
    $this->trip()->assertRedirect('/dashboard');
    auth()->guard()->logout();

    // Someone else asks for the same account, then its owner unlinks it.
    $consent = $this->startLink($this->passkeyUser('other@kit.test'));
    $this->queueAnswers();
    $this->get($this->callbackPath($consent))->assertRedirect('/profile');
    $seen[] = session('error');

    $owner = User::query()->where('email', 'ada@kit.test')->sole();
    // The panel routes below ask for a verified address.
    $owner->forceFill(['email_verified_at' => now()])->save();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    $seen[] = $this->getJson('/social-accounts')->assertOk()->json();
    $this->deleteJson('/auth/google/link')->assertNoContent();
    auth()->guard()->logout();

    // A registration whose link fails: the identity gets an owner before the form is sent.
    $this->travel(61)->seconds();
    $this->trip()->assertRedirect(route('register'));
    $seen[] = $prop = $this->socialProp('/register');
    $this->linkedAccount($owner);
    $this->register($prop['pending']['token'], 'late@kit.test')->assertSessionHasNoErrors();
    auth()->guard()->logout();
    $seen[] = $this->socialProp('/login');

    $audit = DB::table('activity_log')->get();

    // The paths above did write something to look at.
    expect(array_column($this->logs, 'message'))->toContain(
        'starter-kit: social login failed.',
        'starter-kit: the provider refused a social login.',
        'starter-kit: a new user was registered without the social account.',
    )->and($audit->where('log_name', 'audit')->pluck('event')->all())->toContain('created', 'deleted');

    // print_r, not JSON: an object in a log context would encode as `{}`.
    expect(print_r([$this->logs, $audit->all(), $seen], true))
        ->toContain('starter-kit: social login failed.')
        ->not->toContain('sentinel-');
});
