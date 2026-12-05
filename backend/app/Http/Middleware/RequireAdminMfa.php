<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Administrators can do a lot of damage with a stolen password, so an
 * administrator account without a second factor may only enrol one (and see
 * who it is, or sign out). Everything else is refused until MFA is confirmed.
 */
class RequireAdminMfa
{
    private const ENROLMENT_ROUTES = ['margin.mfa.setup', 'margin.mfa.confirm'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->mfaEnrolmentRequired() && ! $request->routeIs(...self::ENROLMENT_ROUTES)) {
            return response()->json([
                'message' => 'Administrators must set up multi-factor authentication before doing this.',
                'mfa_enrolment_required' => true,
            ], 403);
        }

        return $next($request);
    }
}
