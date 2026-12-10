<?php

namespace Vinted\Middleware;

use Vinted\Core\Client;
use Vinted\Core\Request;
use Vinted\Core\Response;

/**
 * Middleware d'authentification.
 *
 * Vérifie le token Bearer, charge l'utilisateur associé et l'attache à la requête.
 * Le token n'est PAS scopé à un espace : le choix de l'espace se fait via le
 * middleware Espace (header X-EWizone-Espace ou slug d'URL).
 *
 * Dépendances : aucune. Doit être le premier middleware de toute route protégée.
 * Effets : $request->user est peuplé.
 *
 * @package Vinted\Middleware
 */
class Auth
{
    /**
     * Vérifie silencieusement la validité d'un token, sans lever d'erreur.
     * Utile pour des routes publiques qui veulent savoir si un user est connecté.
     */
    public static function check(Request $request): bool
    {
        return self::resolveUser($request) !== null;
    }

    /**
     * Vérifie le token, charge l'utilisateur et l'attache à la requête.
     * Lève 401 si le token est absent, expiré, révoqué ou inconnu.
     *
     * @return array Données utilisateur (user_id, nom_utilisateur, email, role_id)
     */
    public static function require(Request $request): array
    {
        if ($request->user !== null) {
            return $request->user;
        }

        $user = self::resolveUser($request);
        if ($user === null) {
            Response::error('Session expirée ou invalide. Veuillez vous reconnecter.', 401);
        }

        // Trace d'usage : on met à jour last_used_at une seule fois par requête.
        Client::query('UPDATE auth_tokens SET last_used_at = NOW() WHERE id = ?',
            [$user['token_id']]
        );

        $request->user = $user;
        return $user;
    }

    /**
     * Extrait le token Bearer du header Authorization.
     * Retourne null si absent ou mal formé.
     */
    public static function bearerToken(Request $request): ?string
    {
        $header = $request->header('Authorization');
        if ($header !== null && preg_match('/Bearer\s+(\S+)/i', $header, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Cœur de la résolution : hash le token, interroge auth_tokens + utilisateurs.
     * Retourne null si le token est invalide (pas d'exception ici, cf. require()).
     */
    private static function resolveUser(Request $request): ?array
    {
        $token = self::bearerToken($request);
        if ($token === null) {
            return null;
        }

        $hash = hash('sha256', $token);

        $user = Client::one('
            SELECT
                a.id          AS token_id,
                a.last_used_at,
                u.id          AS user_id,
                u.nom,
                u.prenom,
                u.statut,
                u.telephone_verifie_le,
                u.identite_verifiee_le,
                u.email,
                u.role_id
            FROM auth_tokens a
            INNER JOIN utilisateurs u ON u.id = a.utilisateur_id
            WHERE a.token = :token
              AND a.revoked = 0
              AND a.expire_at > NOW()
              AND u.supprime_le IS NULL
        ', [':token' => $hash]);
        return $user ?: null;
    }
}