<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\TwoFactor\TwoFactorSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ferme une session ouverte avant un changement de la double authentification du compte (groupe web).
 *
 * À la connexion, la session retient l'empreinte de l'état de la double authentification
 * (TwoFactorSession::markState). Si le membre l'active ou la désactive ensuite depuis un autre
 * navigateur, l'empreinte change : les sessions ouvertes avant (par exemple celle de quelqu'un qui
 * connaissait le mot de passe avant l'activation) sont déconnectées à leur requête suivante.
 *
 * Une connexion rétablie par le cookie « se souvenir de moi » prend l'état actuel : ce cookie change à
 * chaque activation et désactivation (TwoFactorAuthentication), un cookie encore valable a donc été posé
 * dans l'état actuel. Seules les sessions du site sont vérifiées (pas les jetons d'API).
 */
final class EnsureTwoFactorSessionIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        if (! $request->hasSession() || ! $guard->check()) {
            return $next($request);
        }

        $session = $request->session();
        $user = $guard->user();
        // Compte posé sans session (Auth::setUser) : rien à comparer.
        if (! $user instanceof User || ! $session->has($guard->getName())) {
            return $next($request);
        }

        if ($guard->viaRemember()) {
            TwoFactorSession::markState($request, $user);
        } elseif (! TwoFactorSession::stateIsCurrent($request, $user)) {
            Log::info('Session closed after a two-factor change', ['user_id' => $user->id]);
            $guard->logout();
            $session->invalidate();
            $session->regenerateToken();

            if ($request->expectsJson() && $request->header('X-Inertia') === null) {
                abort(401);
            }

            return redirect()->route('login')->with('success', __('two_factor.session_closed'));
        }

        return $next($request);
    }
}
