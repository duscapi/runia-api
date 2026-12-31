<?php
namespace App\Services;
use App\Exceptions\AppRejected;
use Illuminate\Http\Client\{ConnectionException, PendingRequest};
use Illuminate\Support\Facades\{Cache, Http};
/**
 * Whose account is this? Asks the accounts service (Supabase Auth) about the session the app
 * already holds. The session is used once: it is never stored nor written to a log.
 */
final class AppAccounts
{
    public function enabled(): bool { return config('runia.accounts.url') !== '' && config('runia.accounts.key') !== ''; }

    /** The email, only if its owner proved that it is theirs. */
    public function email(#[\SensitiveParameter] string $session): string
    {
        if (!$this->enabled()) throw new AppRejected('accounts', 'Las cuentas todavía no están conectadas.', 424);
        try {
            $answer = $this->http()->withToken($session)->get('/auth/v1/user');
            if (in_array($answer->status(), [400, 401, 403, 404], true)) throw new AppRejected('session', 'Tu sesión venció. Vuelve a entrar con tu cuenta.', 401);
            $user = $answer->successful() ? $answer->json() : null;
            $email = is_array($user) ? strtolower(trim((string) ($user['email'] ?? ''))) : '';
            if ($email === '' && is_array($user)) throw new AppRejected('session', 'Tu cuenta no tiene un correo.', 401);
            if ($email === '') throw $this->unavailable();
            if (!$this->proved($user, $email)) throw new AppRejected('unverified', 'Confirma tu correo para usar tu plan con tu cuenta.', 403);
            return $email;
        } catch (ConnectionException) {
            throw $this->unavailable();
        }
    }

    private function proved(array $user, string $email): bool
    {
        foreach (is_array($user['identities'] ?? null) ? $user['identities'] : [] as $i) {
            $data = $i['identity_data'] ?? [];
            if (($i['provider'] ?? '') === 'google' && ($data['email_verified'] ?? false) === true && strtolower((string) ($data['email'] ?? '')) === $email) return true;
        }
        if (empty($user['email_confirmed_at'])) return false;
        // With automatic confirmation anybody could sign up with somebody else's email.
        $open = Cache::remember('runia:accounts:autoconfirm', 3600, function () {
            $settings = $this->http()->get('/auth/v1/settings');
            if (!$settings->successful() || !is_bool($settings->json('mailer_autoconfirm'))) throw $this->unavailable();
            return $settings->json('mailer_autoconfirm') ? 1 : 0;
        });
        return (int) $open === 0;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim(config('runia.accounts.url'), '/'))->withHeaders(['apikey' => config('runia.accounts.key')])
            ->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(8);
    }
    // 424 and not 503: the app would think that Runia itself is waking up.
    private function unavailable(): AppRejected { return new AppRejected('accounts', 'No se pudo comprobar tu cuenta. Inténtalo en un momento.', 424); }
}
