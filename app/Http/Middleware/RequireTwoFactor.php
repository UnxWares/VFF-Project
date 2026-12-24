<?php

namespace App\Http\Middleware;

use App\Services\Auth\TwoFactor\TwoFactorSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relire et administrer exigent la double authentification quand le réglage auth.two_factor.required_roles
 * l'impose au rôle du compte (aucun rôle par défaut : décision du 24/12/2026). Alias `two-factor`, sur toutes
 * les routes /validate : un compte concerné qui ne l'a pas activée est renvoyé vers son activation (page
 * /profile/two-factor), qui le ramène ensuite à la page demandée. Une requête qui attend du JSON (tuiles et
 * diagnostics du graphe, fetch) reçoit un refus 403.
 *
 * Les autres passent : leurs droits sont vérifiés par les contrôleurs et les politiques, qui appliquent la
 * même règle (User::isReviewer, User::isAdmin).
 * Placé juste après l'authentification dans l'ordre des middlewares (bootstrap/app.php) : avant la
 * limite de débit et la liaison des modèles.
 */
final class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->requiresTwoFactor() || $user->hasTwoFactorEnabled()) {
            return $next($request);
        }

        if ($request->expectsJson() && $request->header('X-Inertia') === null) {
            abort(403, __('two_factor.required.refused'));
        }

        if ($request->isMethod('GET')) {
            $request->session()->put(TwoFactorSession::RETURN_TO, $request->getRequestUri());
        }

        return redirect()->route('two-factor.show')->with('error', __('two_factor.required.redirected'));
    }
}
