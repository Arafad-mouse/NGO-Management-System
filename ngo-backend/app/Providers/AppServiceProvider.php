<?php

namespace App\Providers;

use App\Models\User;
use App\Support\OrganizationContext;
use Clerk\Backend\Helpers\Jwks\AuthenticateRequest;
use Clerk\Backend\Helpers\Jwks\AuthenticateRequestOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
                $state = AuthenticateRequest::authenticateRequest(
                    $request,
                    new AuthenticateRequestOptions(
                        secretKey: $secretKey,
                        jwtKey: $jwtKey,
                        authorizedParties: $authorizedParties,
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
                || ! in_array($authorizedParty, $authorizedParties, true)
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

                if (! $user && is_string($email)) {
                    $user = tap(User::where('email', $email)->first(), fn (?User $existing) => $existing?->update(['clerk_user_id' => $clerkUserId]));
                }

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
