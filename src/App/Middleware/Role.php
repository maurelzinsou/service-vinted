<?php

namespace Vinted\Middleware;

use Vinted\Core\Client;
use Vinted\Core\Request;
use Vinted\Core\Response;

/**
 * Middleware de contrôle du rôle GLOBAL (plateforme) d'un utilisateur.
 *
 * À ne pas confondre avec Membre::requireRole() qui contrôle le rôle
 * LOCAL (dans un espace donné).
 *
 * Dépendances : Auth (doit avoir peuplé $request->user).
 * Effets : aucun (filtre uniquement).
 *
 */
class Role
{
    /**
     * Lève 403 si le rôle global de l'utilisateur n'est pas dans la liste.
     *
     * @param string|array $roles Rôle(s) autorisé(s), insensible à la casse.
     */
    public static function require(Request $request, string|array $roles): void
    {
        $userId = $request->user['user_id'] ?? null;
        if ($userId === null) {
            Response::error('Utilisateur non authentifié', 401);
        }

        $requiredRoles = array_map('strtoupper', (array) $roles);

        $userRole = Client::query(
            'SELECT r.nom
             FROM utilisateurs u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.id = :id
             LIMIT 1',
            [':id' => $userId]
        )->fetchColumn();

        if ($userRole === false
            || !in_array(strtoupper((string) $userRole), $requiredRoles, true)
        ) {
            Response::error('Accès refusé : vous n\'avez pas accès à cette ressource sur eWizone', 403);
        }
    }
}