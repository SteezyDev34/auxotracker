<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /** Appareils connectés en même temps au maximum : au-delà, le moins récemment utilisé est déconnecté. */
    private const MAX_SESSIONS = 5;

    /**
     * Connexion de l'utilisateur et génération du token d'authentification
     */
    public function login(Request $request)
    {
        // Validation des données
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        // Tentative de connexion de l'utilisateur
        if (Auth::attempt(['email' => $request->email, 'password' => $request->password])) {
            /** @var \App\Models\User $user */
            $user = Auth::user();
            
            // Créer un nouveau token sans déconnecter les autres appareils
            $token = $user->createToken('auth-token')->plainTextToken;

            $keep = $user->tokens()->orderByRaw('COALESCE(last_used_at, created_at) DESC')
                ->orderByDesc('id')->limit(self::MAX_SESSIONS)->pluck('id');
            $user->tokens()->whereNotIn('id', $keep)->delete();
            
            return response()->json([
                'success' => true,
                'token' => $token,
                'user' => $user
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Identifiants incorrects'], 401);
    }


    /**
     * Inscription d'un nouvel utilisateur
     */
    public function register(Request $request)
    {
        $request->validate([
            'username' => 'required|string|max:255|unique:users',
            'email' => 'required|email|unique:users',
            'password' => 'required|min:8|confirmed',
        ], [
            'username.required' => 'Le nom d\'utilisateur est obligatoire.',
            'email.required' => 'L\'adresse e-mail est obligatoire.',
            'email.email' => 'L\'adresse e-mail doit être valide.',
            'password.required' => 'Le mot de passe est obligatoire.',
            'password.min' => 'Le mot de passe doit contenir au moins 8 caractères.',
            'password.confirmed' => 'Les mots de passe ne correspondent pas.',
        ]);

        $user = User::create([
            'username' => $request->username,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        return response()->json(['message' => 'Inscription réussie'], 201);
    }

    /**
      * Déconnexion de l'utilisateur et suppression du token
      */
     public function logout(Request $request)
     {
         /** @var \App\Models\User $user */
         $user = $request->user();
         if ($user) {
             $user->tokens()->where('id', $user->currentAccessToken()->id)->delete();
         }
         
         return response()->json(['success' => true, 'message' => 'Déconnexion réussie']);
     }

    /**
     * Récupérer les informations de l'utilisateur connecté
     */
    public function user(Request $request)
    {
        return response()->json($request->user());
    }

}
