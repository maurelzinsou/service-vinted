<?php

namespace Vinted\Utils\Models;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;
use Vinted\Utils\DateUtils;
use Vinted\Utils\StringUtils;

/**
 * Gestion des tokens d'authentification (access + refresh).
 *
 * Les tokens bruts ne sont **jamais** stockés : seule leur empreinte SHA-256
 * est persistée. Un token volé en base est donc inutilisable.
 *
 * Convention :
 *  - `token`               : hash SHA-256 du token d'accès.
 *  - `refresh_token`       : hash SHA-256 du refresh token (nullable).
 *  - `expire_at`           : expiration du token d'accès.
 *  - `refresh_expired_at`  : expiration du refresh token (nullable).
 *  - `revoked`             : 0 = actif, 1 = révoqué.
 */
class AuthToken
{
    /**
     * Crée un nouveau jeu de tokens (Access et Refresh) et les stocke hashés en base de données.
     *
     * @param string $utilisateurId L'identifiant unique de l'utilisateur qui s'authentifie.
     * @param bool   $withRefresh   Indique si un token de rafraîchissement doit également être généré.
     * @return array|false          Un tableau contenant 'token' (brut), 'refresh_token' (brut|null) et 'expires_at', ou False en cas d'erreur.
     */
    public static function createToken(string $utilisateurId, bool $withRefresh = false): array|false
    {
        $rawAccess  = StringUtils::randomCode(64);
        $rawRefresh = $withRefresh ? StringUtils::randomCode(64) : null;
        $accessHash  = hash('sha256', $rawAccess);
        $refreshHash = $withRefresh ? hash('sha256', $rawRefresh) : null;

        try {
            Client::transaction(function () use ($utilisateurId, $accessHash, $refreshHash, $withRefresh): void {
                Client::insert('auth_tokens', [
                    'id'                 => Uuid::uuid4()->toString(),
                    'utilisateur_id'     => $utilisateurId,
                    'token'              => $accessHash,
                    'refresh_token'      => $refreshHash,
                    'ip_address'         => $_SERVER['REMOTE_ADDR'] ?? null,
                    'user_agent'         => $_SERVER['HTTP_USER_AGENT'] ?? null,
                    'expire_at'          => DateUtils::expiryString(EXPIRATION['DEFAULT_ACCESS']),
                    'refresh_expired_at' => $withRefresh
                        ? DateUtils::expiryString(EXPIRATION['DEFAULT_REFRESH'])
                        : null,
                ]);
            });
        } catch (\Throwable $e) {
            return false;
        }

        return [
            'access_token'  => $rawAccess,
            'refresh_token' => $rawRefresh,
            'expires_at'    => DateUtils::expiryString(EXPIRATION['DEFAULT_ACCESS']),
        ];
    }

    /**
     * Rafraîchit une session en révoquant l'ancien token et en générant un nouveau jeu complet.
     *
     * @param string $rawRefreshToken Le token de rafraîchissement brut fourni par le client.
     * @return array|false            Un nouveau jeu de tokens (voir createToken) ou False si le refresh est invalide/expiré.
     */
    public static function refreshToken(string $rawRefreshToken): array|false
    {
        $refreshHash = hash('sha256', $rawRefreshToken);

        $row = Client::one(
            'SELECT id, utilisateur_id FROM auth_tokens
             WHERE refresh_token = ? AND revoked = 0 AND refresh_expired_at > NOW()',
            [$refreshHash]
        );
        if ($row === null) {
            return false;
        }

        Client::update(
            'auth_tokens',
            ['revoked' => 1, 'revoked_at' => date('Y-m-d H:i:s')],
            'id = :id',
            ['id' => $row['id']]
        );

        return self::createToken($row['utilisateur_id'], true);
    }

    /**
     * Vérifie qu'un token d'accès est valide et retourne l'utilisateur associé.
     *
     * Un token est valide s'il existe, n'est pas révoqué et n'est pas expiré.
     *
     * @param string $rawAccessToken Le token d'accès brut envoyé par le client.
     * @return array{id: string, utilisateur_id: string}|null
     */
    public static function verifyToken(string $rawAccessToken): ?array
    {
        return Client::one(
            'SELECT id, utilisateur_id FROM auth_tokens
             WHERE token = ? AND revoked = 0 AND expire_at > NOW()
             LIMIT 1',
            [hash('sha256', $rawAccessToken)]
        );
    }

    /**
     * Révoque immédiatement un token d'accès spécifique (déconnexion).
     *
     * @param string $rawAccessToken Le token d'accès brut à invalider.
     * @return bool                  True si la révocation a été effectuée, False en cas d'erreur SQL.
     */
    public static function revokeToken(string $rawAccessToken): bool
    {
        return self::revokeBy('token', hash('sha256', $rawAccessToken));
    }

    /**
     * Révoque immédiatement un token de rafraîchissement spécifique.
     *
     * @param string $rawRefreshToken Le token de rafraîchissement brut à invalider.
     * @return bool                   True si la révocation a été effectuée, False en cas d'erreur SQL.
     */
    public static function revokeRefreshToken(string $rawRefreshToken): bool
    {
        return self::revokeBy('refresh_token', hash('sha256', $rawRefreshToken));
    }

    /**
     * Met à jour l'horodatage de dernière utilisation pour le suivi d'activité.
     *
     * @param string $tokenId L'identifiant UUID du token en base de données.
     */
    public static function updateLastUsed(string $tokenId): void
    {
        Client::update(
            'auth_tokens',
            ['last_used_at' => date('Y-m-d H:i:s')],
            'id = :id AND revoked = 0',
            ['id' => $tokenId]
        );
    }

    /**
     * Révoque toutes les sessions dont le token de rafraîchissement a expiré.
     *
     * Une seule requête UPDATE : plus de race condition entre SELECT et UPDATE.
     *
     * @return int Le nombre de sessions révoquées.
     */
    public static function revokeExpiredTokens(): int
    {
        return Client::update(
            'auth_tokens',
            ['revoked' => 1, 'revoked_at' => date('Y-m-d H:i:s')],
            'revoked = 0 AND refresh_expired_at IS NOT NULL AND refresh_expired_at < NOW()'
        );
    }

    /**
     * Révoque les sessions inactives :
     *  - refresh expiré, ou
     *  - pas de refresh et access expiré.
     *
     * Une seule requête UPDATE, comme revokeExpiredTokens().
     *
     * @return int Le nombre de sessions révoquées.
     */
    public static function revokeInactiveSessions(): int
    {
        return Client::update(
            'auth_tokens',
            ['revoked' => 1, 'revoked_at' => date('Y-m-d H:i:s')],
            'revoked = 0 AND (
                (refresh_expired_at IS NOT NULL AND refresh_expired_at < NOW())
                OR (refresh_expired_at IS NULL AND expire_at < NOW())
            )'
        );
    }

    /**
     * Méthode interne : révoque les lignes correspondant à une colonne hashée.
     *
     * @param string $column 'token' ou 'refresh_token'.
     * @param string $hash   Empreinte SHA-256 du token brut.
     * @return bool
     */
    private static function revokeBy(string $column, string $hash): bool
    {
        try {
            Client::update(
                'auth_tokens',
                ['revoked' => 1, 'revoked_at' => date('Y-m-d H:i:s')],
                self::quoteIdentifier($column) . ' = :hash AND revoked = 0',
                ['hash' => $hash]
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Dépose le refresh token dans un cookie HttpOnly pour la réauthentification automatique.
     */
    public static function setRefreshCookie(string $refreshToken): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(
            'refresh_token',
            $refreshToken,
            self::refreshCookieOptions(time() + (EXPIRATION['DEFAULT_REFRESH'] * 60))
        );
    }

    /**
     * Supprime le cookie du refresh token côté client.
     */
    public static function clearRefreshCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie('refresh_token', '', self::refreshCookieOptions(time() - 3600));
    }

    /**
     * Construit les options communes du cookie `refresh_token`.
     *
     * @return array{expires: int, domain: string, path: string, secure: bool, httponly: bool, samesite: string}
     */
    private static function refreshCookieOptions(int $expires): array
    {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        return [
            'expires'  => $expires,
            'domain'   => 'test.com', // A remplacer
            'path'     => '/',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * Échappe un identifiant SQL (colonne) — copie locale de la logique de Database.
     */
    private static function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new \RuntimeException("Identifiant SQL invalide : '$identifier'.");
        }
        return '`' . $identifier . '`';
    }
}