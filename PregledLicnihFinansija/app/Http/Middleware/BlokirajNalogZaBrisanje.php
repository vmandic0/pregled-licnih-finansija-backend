<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Dok traje rok za brisanje, nalog moze samo da se vrati, izveze podatke ili odjavi.
class BlokirajNalogZaBrisanje
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->zakazano_brisanje_at
            && !$request->is('api/user', 'api/logout', 'api/nalog/vrati', 'api/profil/izvoz')) {
            return response()->json(['message' => 'Nalog je zakazan za brisanje. Vratite ga da biste nastavili.'], 423);
        }

        return $next($request);
    }
}
