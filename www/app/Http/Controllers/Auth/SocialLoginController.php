<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SocialIdentity;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\User as SocialUser;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;

class SocialLoginController extends Controller
{
    public const PROVIDERS = ['google', 'apple', 'huawei'];

    public const LABELS = ['google' => 'Google', 'apple' => 'Apple', 'huawei' => 'Huawei ID'];

    /**
     * Client ID'si tanımlı sağlayıcılar; giriş sayfası yalnızca bunları gösterir.
     *
     * @return array<string>
     */
    public static function enabledProviders(): array
    {
        return array_values(array_filter(self::PROVIDERS, fn (string $provider) => filled(config("services.{$provider}.client_id"))));
    }

    public function redirect(string $provider): SymfonyRedirect
    {
        abort_unless(in_array($provider, self::enabledProviders(), true), 404);

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Apple, e-posta/isim istendiğinde callback'i cross-site form_post (POST) ile yapar. SameSite=Lax
     * oturum çerezi bu istekte gönderilmediği için state doğrulaması burada yapılamaz. Bu route oturum
     * middleware'i olmadan çalışır (yeni boş oturum çerezi gerçek oturumu ezmesin) ve parametreleri
     * GET callback'e taşır; top-level GET yönlendirmede Lax çerez gönderilir, state normal doğrulanır.
     */
    public function appleFormPost(Request $request): RedirectResponse
    {
        $query = http_build_query($request->only(['code', 'state', 'user', 'error']));

        return redirect()->to(route('social.callback', 'apple').'?'.$query, 303);
    }

    public function callback(string $provider): RedirectResponse
    {
        $socialUser = Socialite::driver($provider)->user();

        $user = DB::transaction(fn () => $this->resolveUser($provider, $socialUser));

        Auth::login($user, remember: true);

        // MCP OAuth akışından gelindiyse Passport authorize sayfasına geri döner.
        return redirect()->intended('/app');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function resolveUser(string $provider, SocialUser $socialUser): User
    {
        $identity = SocialIdentity::query()
            ->where('provider', $provider)
            ->where('provider_user_id', $socialUser->getId())
            ->first();

        $tokens = [
            'email' => $socialUser->getEmail(),
            'token' => $socialUser->token ?? null,
            'refresh_token' => $socialUser->refreshToken ?? null,
            'token_expires_at' => isset($socialUser->expiresIn) ? now()->addSeconds($socialUser->expiresIn) : null,
        ];

        if ($identity) {
            $identity->update(array_filter($tokens));

            return $identity->user;
        }

        $verifiedEmail = $this->verifiedEmail($provider, $socialUser);
        $user = $verifiedEmail !== null
            ? User::where('email', $verifiedEmail)->first()
            : null;

        $user ??= $this->createUser($provider, $socialUser, $verifiedEmail);

        $user->socialIdentities()->create([
            'provider' => $provider,
            'provider_user_id' => $socialUser->getId(),
            ...$tokens,
        ]);

        return $user;
    }

    private function verifiedEmail(string $provider, SocialUser $socialUser): ?string
    {
        $email = $socialUser->getEmail();
        $claims = $socialUser instanceof AbstractUser ? $socialUser->getRaw() : [];

        if (blank($email) || ! in_array($claims['email_verified'] ?? null, [true, 'true'], true)) {
            return null;
        }

        // Google can report a verified external email even after ownership of the address changes.
        if ($provider === 'google' && ! str_ends_with(strtolower($email), '@gmail.com') && blank($claims['hd'] ?? null)) {
            return null;
        }

        return $email;
    }

    private function createUser(string $provider, SocialUser $socialUser, ?string $verifiedEmail): User
    {
        $name = $socialUser->getName() ?: str($socialUser->getEmail() ?? 'Kullanıcı')->before('@')->toString();

        $user = User::create([
            'name' => $name,
            'email' => $verifiedEmail ?? hash('sha256', $provider.':'.$socialUser->getId()).'@users.invalid',
            'avatar_url' => $socialUser->getAvatar(),
        ]);

        if ($verifiedEmail !== null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        $workspace = Workspace::create(['name' => $name, 'owner_id' => $user->id]);
        $workspace->users()->attach($user->id, ['role' => 'owner']);

        return $user;
    }
}
