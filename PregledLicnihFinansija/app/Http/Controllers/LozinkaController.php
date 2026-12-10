<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class LozinkaController extends Controller
{
    private const VAZI_MINUTA = 2;

    // Jednokratni token za stranicu za promenu lozinke. Kad dodamo mejl servis, link se salje mejlom.
    public function link(Request $request)
    {
        if ($request->user()->is_demo) {
            return response()->json(['message' => 'Lozinka demo naloga ne može da se menja.'], 403);
        }

        $token = Str::random(64);
        Cache::put($this->kljuc($request), hash('sha256', $token), now()->addMinutes(self::VAZI_MINUTA));

        return response()->json(['token' => $token, 'vazi_sekundi' => self::VAZI_MINUTA * 60]);
    }

    public function promeni(Request $request)
    {
        $user = $request->user();

        if ($user->is_demo) {
            return response()->json(['message' => 'Lozinka demo naloga ne može da se menja.'], 403);
        }

        $validated = $request->validate([
            'token' => 'required|string',
            'trenutna_lozinka' => 'required|string',
            'password' => ['required', 'string', 'confirmed', 'different:trenutna_lozinka', Password::defaults()],
        ]);

        $sacuvan = Cache::get($this->kljuc($request));

        if (!$sacuvan || !hash_equals($sacuvan, hash('sha256', $validated['token']))) {
            return response()->json(['message' => 'Link je istekao. Zatražite novi.'], 410);
        }

        if (!Hash::check($validated['trenutna_lozinka'], $user->password)) {
            return response()->json([
                'message' => 'Trenutna lozinka nije tačna.',
                'errors' => ['trenutna_lozinka' => ['Trenutna lozinka nije tačna.']],
            ], 422);
        }

        Cache::forget($this->kljuc($request));

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        // Ostali uredjaji se odjavljuju, trenutna sesija ostaje.
        $user->tokens()->delete();
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->where('id', '!=', $request->session()->getId())
                    ->delete();
            }
        }

        return response()->json(['message' => 'Lozinka je uspešno promenjena.']);
    }

    private function kljuc(Request $request): string
    {
        return 'promena-lozinke:'.$request->user()->id;
    }
}
