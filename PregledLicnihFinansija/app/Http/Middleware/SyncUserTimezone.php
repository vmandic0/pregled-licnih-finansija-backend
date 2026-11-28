<?php

namespace App\Http\Middleware;

use Closure;
use DateTimeZone;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SyncUserTimezone
{
    /**
     * Pamti vremensku zonu browsera, da je server zna i van zahteva (npr. u komandi za naplatu).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $zone = $request->header('X-Timezone');
        $user = $request->user();

        // ALL_WITH_BC: neki browseri salju starije nazive, npr. "Asia/Calcutta".
        if ($user && $zone && $zone !== $user->timezone
            && in_array($zone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            $user->forceFill(['timezone' => $zone])->save();
        }

        return $next($request);
    }
}
