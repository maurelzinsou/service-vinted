<?php

namespace Vinted\Controllers;

use Throwable;
use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Middleware\Auth;
use Vinted\Services\Auth\CompletionService;
use Vinted\Services\Auth\LoginService;
use Vinted\Services\Auth\RegisterService;

class AuthController
{
    private RegisterService $registerService;
    private LoginService $loginService;
    private CompletionService $completionService;

    public function __construct(
        ?RegisterService $registerService = null,
        ?LoginService $loginService = null,
        ?CompletionService $completionService = null
    ) {
        $this->registerService   = $registerService ?? new RegisterService();
        $this->loginService      = $loginService ?? new LoginService();
        $this->completionService = $completionService ?? new CompletionService();
    }

    /**
     * POST /auth/register — Inscription par email et mot de passe.
     */
    public function register(Request $request): void
    {
        try {
            $result = $this->registerService->registerWithEmail($request->body ?? []);
            Response::success($result, 'Inscription réussie', 201);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /auth/login — Connexion par email et mot de passe.
     */
    public function login(Request $request): void
    {
        try {
            $email = $request->input('email', '');
            $password = $request->input('password', '');

            if (!is_string($email) || !is_string($password)) {
                Response::error('Email et mot de passe invalides.', 422);
            }

            $result = $this->loginService->loginWithEmail($email, $password);
            Response::success($result, 'Connexion réussie', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /auth/social — Connexion ou inscription via Firebase (Google / Facebook).
     */
    public function social(Request $request): void
    {
        try {
            $idToken = $request->input('id_token', '');
            if (!is_string($idToken)) {
                Response::error('Token Firebase invalide.', 422);
            }

            $result = $this->loginService->loginWithFirebase($idToken);
            $isNew = !empty($result['is_new']);

            Response::success(
                $result,
                $isNew ? 'Inscription réussie' : 'Connexion réussie',
                $isNew ? 201 : 200
            );
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /auth/refresh — Renouvelle la session à partir du refresh token.
     */
    public function refresh(Request $request): void
    {
        try {
            $refreshToken = $_COOKIE['refresh_token'] ?? $request->input('refresh_token', '');
            if (!is_string($refreshToken)) {
                Response::error('Refresh token invalide.', 401);
            }

            $result = $this->loginService->refresh($refreshToken);
            Response::success($result, 'Session renouvelée', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /auth/logout — Révoque les tokens de session et supprime le cookie.
     */
    public function logout(Request $request): void
    {
        try {
            $refreshToken = $_COOKIE['refresh_token'] ?? $request->input('refresh_token');

            $this->loginService->logout(
                $request->bearerToken(),
                is_string($refreshToken) ? $refreshToken : null
            );

            Response::success(null, 'Déconnexion réussie', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }
    /**
     * POST /auth/is-connected — Révoque les tokens de session et supprime le cookie.
     */
    public function isConnected(Request $request): void
    {
        try {
            $check = Auth::check($request);
            Response::success(['is_connected' => $check]);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /auth/is-complete — Vérifie si le profil utilisateur (email, nom, prénom) est complet.
     */
    public function isComplete(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->completionService->isComplete($userId);
            Response::success($result, 'Statut de complétion du profil', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /auth/complete — Complète les informations manquantes du profil utilisateur.
     */
    public function complete(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->completionService->complete($userId, $request->body ?? []);
            Response::success($result, 'Profil complété avec succès', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * GET /auth/is-secure — Vérifie si le compte dispose déjà d'un mot de passe.
     */
    public function isSecure(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->completionService->isSecure($userId);
            Response::success($result, 'Statut de sécurité du compte', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    /**
     * POST /auth/secure — Ajoute un mot de passe à un compte social sans mot de passe.
     */
    public function secure(Request $request): void
    {
        try {
            $userId = $this->requireAuthenticatedUserId($request);
            $result = $this->completionService->secure($userId, $request->body ?? []);
            Response::success($result, 'Mot de passe ajouté avec succès', 200);
        } catch (Throwable $e) {
            $this->handleException($e);
        }
    }

    private function requireAuthenticatedUserId(Request $request): string
    {
        $userId = $request->user['user_id'] ?? null;
        if (!is_string($userId) || trim($userId) === '') {
            Response::error('Authentification requise.', 401);
        }

        return $userId;
    }

    /**
     * Traduit les exceptions métier/validation en réponse JSON HTTP appropriée.
     *
     * @return never
     */
    private function handleException(Throwable $e): void
    {
        $code = $e->getCode();
        $status = is_int($code) && $code >= 400 && $code < 600 ? $code : 500;

        if ($status >= 500) {
            log_error('[AuthController] Error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            Response::error('Une erreur interne est survenue.', 500);
        }

        Response::error($e->getMessage(), $status);
    }
}
