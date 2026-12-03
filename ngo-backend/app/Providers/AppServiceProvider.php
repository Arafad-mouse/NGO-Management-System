<?php

namespace App\Providers;

use App\Models\User;
use App\Support\OrganizationContext;
use Clerk\Backend\Helpers\Jwks\AuthenticateRequest;
use Clerk\Backend\Helpers\Jwks\AuthenticateRequestOptions;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(OrganizationContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Transaction-local tenant context: SET LOCAL semantics mean pooled
        // connections can never leak a tenant across checkouts.
        Event::listen(
            TransactionBeginning::class,
            function (TransactionBeginning $event): void {
                if ($event->connection->getDriverName() !== 'pgsql') {
                    return;
                }
                $tenantId = app(OrganizationContext::class)->id();
                $event->connection->statement('SELECT set_config(\'app.tenant_id\', ?, true)', [(string) ($tenantId ?? '')]);
            }
        );

        Auth::viaRequest('clerk', function (Request $request): ?User {
            $secretKey = config('services.clerk.secret_key');
            $jwtKey = $secretKey ? null : config('services.clerk.jwt_key');
            $issuer = config('services.clerk.issuer');
            $authorizedParties = config('services.clerk.authorized_parties', []);

            if (
                (! $secretKey && ! $jwtKey)
                || ! is_string($issuer)
                || $issuer === ''
                || $authorizedParties === []
            ) {
                return null;
            }

            try {
                // The SDK validates azp itself, so loopback relaxation must happen
                // before verification: read the unverified payload only to widen the
                // party list — signature and expiry checks stay with the SDK.
                $effectiveParties = $authorizedParties;
                if (! app()->environment('production')) {
                    $rawClaims = $this->unverifiedJwtPayload($request->bearerToken());
                    $rawAzp = is_array($rawClaims) ? ($rawClaims['azp'] ?? null) : null;
                    if (is_string($rawAzp) && in_array(parse_url($rawAzp, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)) {
                        $effectiveParties = array_values(array_unique([...$authorizedParties, $rawAzp]));
                    }
                }

                $state = AuthenticateRequest::authenticateRequest(
                    $request,
                    new AuthenticateRequestOptions(
                        secretKey: $secretKey,
                        jwtKey: $jwtKey,
                        authorizedParties: $effectiveParties,
                        acceptsToken: ['session_token'],
                    )
                );
            } catch (Throwable $exception) {
                Log::warning('Clerk session verification failed.', [
                    'exception' => $exception::class,
                ]);

                return null;
            }
            $claims = $state->getPayload();
            $clerkUserId = $state->isAuthenticated() ? ($claims->sub ?? null) : null;
            $expiration = $claims->exp ?? null;
            $tokenIssuer = $claims->iss ?? null;
            $authorizedParty = $claims->azp ?? null;

            if (
                ! is_string($clerkUserId)
                || $clerkUserId === ''
                || ! is_int($expiration)
                || $expiration <= time()
                || ! is_string($tokenIssuer)
                || ! hash_equals($issuer, $tokenIssuer)
                || ! is_string($authorizedParty)
                || ! $this->isAuthorizedParty($authorizedParty, $authorizedParties)
            ) {
                return null;
            }

            // Session tokens carry compact org claims (o.id/o.rol/o.slg); expose the long form consumers expect
            if (! isset($claims->org_id) && isset($claims->o->id)) {
                $claims->org_id = $claims->o->id;
                $claims->org_role = isset($claims->o->rol) ? 'org:'.$claims->o->rol : null;
                $claims->org_slug = $claims->o->slg ?? null;
            }
            $request->attributes->set('clerk_claims', $claims);

            $user = User::where('clerk_user_id', $clerkUserId)->first();

            if (! $user || ! $user->email || $user->name === 'Easy MFI user') {
                $profile = $this->clerkUserProfile($secretKey, $clerkUserId);
                $email = $profile['email'] ?? (is_string($claims->email ?? null) ? $claims->email : null);
                $phone = $profile['phone'] ?? (is_string($claims->phone_number ?? null) ? $claims->phone_number : null);
                $name = $profile['name'] ?? (is_string($claims->name ?? null) ? $claims->name : null);

                if ($user) {
                    $dirty = [];
                    if (! $user->email && is_string($email) && ! User::where('email', $email)->exists()) {
                        $dirty['email'] = $email;
                    }
                    if (! $user->phone && is_string($phone) && ! User::where('phone', $phone)->exists()) {
                        $dirty['phone'] = $phone;
                    }
                    if ($user->name === 'Easy MFI user' && ($name || $email)) {
                        $dirty['name'] = $name ?: $email;
                    }
                    if ($dirty !== []) {
                        $user->update($dirty);
                    }
                }

                $user ??= User::create([
                    'clerk_user_id' => $clerkUserId,
                    'name' => $name ?? $email ?? 'Easy MFI user',
                    'email' => is_string($email) && ! User::where('email', $email)->exists() ? $email : null,
                    'phone' => is_string($phone) && ! User::where('phone', $phone)->exists() ? $phone : null,
                    'password' => null,
                    'role' => 'staff',
                    'status' => 'active',
                ]);
            }

            return $user?->status === 'active' ? $user : null;
        });
    }

    /**
     * Base64url-decodes a JWT payload without verifying it — used ONLY to read
     * azp for the loopback party widening above; trust is never derived from this.
     *
     * @return array<string, mixed>|null
     */
    private function unverifiedJwtPayload(?string $token): ?array
    {
        if (! is_string($token)) {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);

        return $decoded === false ? null : (json_decode($decoded, true) ?: null);
    }

    /**
     * Production accepts only the configured parties. Outside production,
     * loopback origins on any port are also accepted — dev servers and preview
     * proxies rotate ports constantly, and pinning them in .env is whack-a-mole.
     */
    private function isAuthorizedParty(string $party, array $authorizedParties): bool
    {
        if (in_array($party, $authorizedParties, true)) {
            return true;
        }
        if (app()->environment('production')) {
            return false;
        }
        $host = parse_url($party, PHP_URL_HOST);

        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /**
     * @return array{name?: string, email?: string, phone?: string}
     */
    private function clerkUserProfile(?string $secretKey, string $clerkUserId): array
    {
        if (! $secretKey) {
            return [];
        }

        try {
            $response = Http::withToken($secretKey)->timeout(5)->get('https://api.clerk.com/v1/users/'.$clerkUserId);
            if (! $response->successful()) {
                return [];
            }
            $data = $response->json();
            $primaryEmail = collect($data['email_addresses'] ?? [])->firstWhere('id', $data['primary_email_address_id'] ?? null);
            $primaryPhone = collect($data['phone_numbers'] ?? [])->firstWhere('id', $data['primary_phone_number_id'] ?? null);
            $name = trim(($data['first_name'] ?? '').' '.($data['last_name'] ?? ''));

            return array_filter([
                'name' => $name !== '' ? $name : null,
                'email' => $primaryEmail['email_address'] ?? null,
                'phone' => $primaryPhone['phone_number'] ?? null,
            ]);
        } catch (Throwable) {
            return [];
        }
    }
}
