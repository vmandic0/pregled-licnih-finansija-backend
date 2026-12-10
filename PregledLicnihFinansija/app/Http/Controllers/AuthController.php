<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Administrator;
use App\Models\Klijent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    //Registracija
    public function register(Request $request)
    {
        // Preuzimanje podatak iz request i validacija da li su okej
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'age_confirmed' => 'required|accepted',
        ], [
            'age_confirmed.required' => 'Morate potvrditi da imate najmanje 16 godina.',
            'age_confirmed.accepted' => 'Morate potvrditi da imate najmanje 16 godina.',
        ]);

        //Pravljenje objekta user koji je po defaultu klijent
        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'type' => 'klijent',
            'age_confirmed_at' => now(),
        ]);
        
        Klijent::create([
            'user_id' => $user->id,
            'net_worth' => 0,
            'premium_klijent' => false,
            'preferred_currency' => 'RSD',
        ]);
        //Automatski login za klijenta
        Auth::login($user);
        $request->session()->regenerate();
        $user->load('klijent');
        //Vraća se json sa porukom o uspešnoj registraciji
        return response()->json([
            'message' => 'Uspešna registracija!',
            'user' => $user,
        ], 201);
    }

    //Prijava
    public function login(Request $request)
        {
            $request->validate([
                'email' => 'required|string|email',
                'password' => 'required|string',
            ]);

            if (Auth::attempt(['email' => $request->email, 'password' => $request->password])) {
                $request->session()->regenerate();
                $user = Auth::user();
                if ($user->isAdmin()) {
                    Klijent::firstOrCreate(
                        ['user_id' => $user->id],
                        [
                            'net_worth' => 0,
                            'premium_klijent' => true,
                            'preferred_currency' => 'RSD',
                        ],
                    );
                }
                $user->load('klijent');

                return response()->json([
                    'message' => 'Uspešna prijava!',
                    'user' => $user,
                ]);
            }

            return response()->json([
                'message' => 'Pogrešan email ili lozinka.',
            ], 401);
        }

    //Odjava
   public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        
        return response()->json([
            'message' => 'Uspešno ste se odjavili.',
        ]);
    }

    //Zaboravljena lozinka - slanje linka za reset
    public function zaboravljenaLozinka(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(function ($user, string $token) {
        // FRONTEND_URL treba da bude podešen u .env (npr. https://tvoj-frontend.netlify.app)
        // Link vodi na FRONTEND stranicu sa formom za novu lozinku, ne na API rutu direktno.
        $frontendUrl = rtrim(config('app.frontend_url', 'http://localhost:5173'), '/');
        return $frontendUrl . '/reset-lozinka?token=' . $token . '&email=' . urlencode($user->email);
        });

        \Illuminate\Support\Facades\Password::sendResetLink(
            $request->only('email')
        );

        return response()->json([
            'poruka' => 'Ako nalog sa tim emailom postoji, reset link je poslat.',
        ]);
    }

    //Reset lozinke
    public function resetujLozinku(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $status = \Illuminate\Support\Facades\Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                ])->save();
                $user->tokens()->delete();
            }
        );
       
        if ($status === \Illuminate\Support\Facades\Password::PASSWORD_RESET) {
            return response()->json(['poruka' => 'Lozinka je uspešno promenjena.']);
        }

        return response()->json(['poruka' => 'Greška pri resetovanju lozinke.'], 400);
    }

}
