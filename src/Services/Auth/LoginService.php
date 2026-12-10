<?php

namespace Vinted\Services\Auth;

use InvalidArgumentException;
use RuntimeException;
use Vinted\Services\FirebaseService;
use Vinted\Utils\Models\AuthToken;
use Vinted\Utils\Module\Utilisateur\ActionUtils;
use Vinted\Utils\Module\Utilisateur\SearchUtils;

class LoginService
{
    /**
     * Hash bcrypt factice utilisé pour égaliser le temps de réponse lorsque
     * le compte est introuvable ou ne possède pas de mot de passe (compte social).
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$1a9G8YBRHT03gTz1oQjEu.SFKfGJ8TWUXBJqbwvfHgHnbfXxkQn2C';

    /** Fournisseurs Firebase autorisés et leur correspondance en base. */
    private const FIREBASE_PROVIDERS = [
        'google.com'   => 'google',
        'facebook.com' => 'facebook',
    ];

    private SearchUtils $searchUtils;
    private ActionUtils $actionUtils;
    private FirebaseService $firebaseService;
    private RegisterService $registerService;

    public function __construct(
        ?SearchUtils $searchUtils = null,
        ?ActionUtils $actionUtils = null,
        ?FirebaseService $firebaseService = null,
        ?RegisterService $registerService = null
    ) {
        $this->searchUtils     = $searchUtils ?? new SearchUtils();
        $this->actionUtils     = $actionUtils ?? new ActionUtils();
        $this->firebaseService = $firebaseService ?? new FirebaseService();
        $this->registerService = $registerService ?? new RegisterService($this->searchUtils, $this->actionUtils);
    }

    /**
     * Authentifie un utilisateur via email et mot de passe.
     *
     * Utilise un `password_verify` factice si le compte est inconnu ou sans mot de passe
     * pour éviter les attaques temporelles, vérifie le statut du compte, rehache le mot de passe
     * si nécessaire, met à jour `derniere_connexion_le` et génère les tokens (access + refresh).
     *
     * @return array{access_token: string, expires_at: string, email: string|null, is_new: bool}
     */
    public function loginWithEmail(string $email, string $password): array
    {
        $email = mb_strtolower(trim($email), 'UTF-8');
        if ($email === '' || $password === '') {
            throw new InvalidArgumentException('Email et mot de passe requis.', 422);
        }

        $user = $this->searchUtils->findByEmail($email);

        $hasPassword = $user !== null
            && $user['supprime_le'] === null
            && !empty($user['password']);

        $hash = $hasPassword ? $user['password'] : self::DUMMY_PASSWORD_HASH;
        $isValidPassword = password_verify($password, $hash);

        if (!$hasPassword || !$isValidPassword) {
            throw new RuntimeException('Email ou mot de passe incorrect.', 401);
        }

        $this->ensureAccountIsActive($user);

        $updates = ['derniere_connexion_le' => date('Y-m-d H:i:s')];
        if (password_needs_rehash($user['password'], PASSWORD_BCRYPT)) {
            $updates['password'] = password_hash($password, PASSWORD_BCRYPT);
        }
        $this->actionUtils->updateById($user['id'], $updates);

        return $this->issueSessionTokens($user['id'], $user['email'], false);
    }

    /**
     * Authentifie un utilisateur via un ID Token Firebase (Google ou Facebook uniquement).
     *
     * Vérifie le token via FirebaseService, recherche l'utilisateur par `firebase_id`,
     * ou délègue à `RegisterService::createFromFirebase` en dernier recours.
     *
     * @return array{access_token: string, expires_at: string, email: string|null, is_new: bool}
     */
    public function loginWithFirebase(string $idToken): array
    {
        $idToken = trim($idToken);
        if ($idToken === '') {
            throw new InvalidArgumentException('Token Firebase requis.', 422);
        }

        $verification = $this->firebaseService->verifyToken($idToken);
        if (empty($verification['valid']) || !is_array($verification['claims'])) {
            throw new RuntimeException('Token Firebase invalide ou expiré.', 401);
        }

        $claims = $verification['claims'];
        $fournisseur = $this->resolveFirebaseProvider($claims);

        $rawFirebaseId = $claims['sub'] ?? $claims['user_id'] ?? null;
        $firebaseId = is_string($rawFirebaseId) ? trim($rawFirebaseId) : '';
        if ($firebaseId === '') {
            throw new InvalidArgumentException('Identifiant Firebase manquant dans le token.', 422);
        }

        $user = $this->searchUtils->findByFirebaseId($firebaseId);
        if ($user === null) {
            return $this->registerService->createFromFirebase($claims, $fournisseur);
        }

        $this->ensureAccountIsActive($user);

        $this->actionUtils->updateById($user['id'], [
            'derniere_connexion_le' => date('Y-m-d H:i:s'),
        ]);

        return $this->issueSessionTokens($user['id'], $user['email'], false);
    }

    /**
     * Renouvelle la session à partir d'un refresh token et revérifie que le compte est actif.
     *
     * @return array{access_token: string, expires_at: string, email: string|null}
     */
    public function refresh(string $refreshToken): array
    {
        $refreshToken = trim($refreshToken);
        if ($refreshToken === '') {
            throw new InvalidArgumentException('Refresh token manquant.', 401);
        }

        $tokens = AuthToken::refreshToken($refreshToken);
        if ($tokens === false || empty($tokens['refresh_token'])) {
            AuthToken::clearRefreshCookie();
            throw new RuntimeException('Session expirée ou invalide. Veuillez vous reconnecter.', 401);
        }

        $tokenRecord = AuthToken::verifyToken($tokens['access_token']);
        $user = $tokenRecord !== null
            ? $this->searchUtils->findById($tokenRecord['utilisateur_id'])
            : null;

        if ($user === null || $user['supprime_le'] !== null) {
            AuthToken::revokeToken($tokens['access_token']);
            AuthToken::clearRefreshCookie();
            throw new RuntimeException('Compte utilisateur introuvable.', 401);
        }

        if (($user['statut'] ?? '') !== 'ACTIF') {
            AuthToken::revokeToken($tokens['access_token']);
            AuthToken::clearRefreshCookie();
            throw new RuntimeException($this->buildSuspensionMessage($user), 403);
        }

        AuthToken::setRefreshCookie($tokens['refresh_token']);

        return [
            'access_token' => $tokens['access_token'],
            'expires_at'   => $tokens['expires_at'],
            'email'        => $user['email'],
        ];
    }

    /**
     * Déconnecte l'utilisateur en révoquant ses tokens et en supprimant le cookie refresh_token.
     */
    public function logout(?string $accessToken = null, ?string $refreshToken = null): void
    {
        if ($accessToken !== null && trim($accessToken) !== '') {
            AuthToken::revokeToken(trim($accessToken));
        }

        $effectiveRefresh = $refreshToken ?? ($_COOKIE['refresh_token'] ?? null);
        if (is_string($effectiveRefresh) && trim($effectiveRefresh) !== '') {
            AuthToken::revokeRefreshToken(trim($effectiveRefresh));
        }

        AuthToken::clearRefreshCookie();
    }

    /**
     * Extrait et valide le fournisseur Firebase autorisé ('google.com' ou 'facebook.com').
     *
     * @param array<string, mixed> $claims
     */
    private function resolveFirebaseProvider(array $claims): string
    {
        $firebaseClaim = $claims['firebase'] ?? null;
        $signInProvider = is_array($firebaseClaim)
            ? ($firebaseClaim['sign_in_provider'] ?? null)
            : (is_object($firebaseClaim) ? ($firebaseClaim->sign_in_provider ?? null) : null);

        if (!is_string($signInProvider) || !isset(self::FIREBASE_PROVIDERS[$signInProvider])) {
            throw new InvalidArgumentException(
                'Fournisseur Firebase non autorisé. Seuls google.com et facebook.com sont acceptés.',
                422
            );
        }

        return self::FIREBASE_PROVIDERS[$signInProvider];
    }

    /**
     * Vérifie que le compte n'est ni supprimé ni suspendu.
     *
     * @param array<string, mixed> $user
     */
    private function ensureAccountIsActive(array $user): void
    {
        if ($user['supprime_le'] !== null) {
            throw new RuntimeException('Ce compte a été supprimé.', 403);
        }

        if (($user['statut'] ?? '') !== 'ACTIF') {
            throw new RuntimeException($this->buildSuspensionMessage($user), 403);
        }
    }

    /**
     * Formate le message d'erreur pour un compte suspendu en incluant le motif.
     *
     * @param array<string, mixed> $user
     */
    private function buildSuspensionMessage(array $user): string
    {
        return !empty($user['motif_suspension'])
            ? 'Votre compte est suspendu : ' . $user['motif_suspension']
            : 'Votre compte est suspendu.';
    }

    /**
     * Génère les tokens d'authentification, dépose le cookie refresh et formate la réponse.
     *
     * @return array{access_token: string, expires_at: string, email: string|null, is_new: bool}
     */
    private function issueSessionTokens(string $userId, ?string $email, bool $isNew): array
    {
        $tokens = AuthToken::createToken($userId, true);
        if ($tokens === false || empty($tokens['refresh_token'])) {
            throw new RuntimeException('Impossible de générer les tokens d\'authentification.', 500);
        }

        AuthToken::setRefreshCookie($tokens['refresh_token']);

        return [
            'access_token' => $tokens['access_token'],
            'expires_at'   => $tokens['expires_at'],
            'email'        => $email,
            'is_new'       => $isNew,
        ];
    }
}
