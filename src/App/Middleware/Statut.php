<?php

namespace Vinted\Middleware;

use Vinted\Core\Client;
use Vinted\Core\Request;
use Vinted\Core\Response;

/**
 * Middleware de contrôle du statut du compte utilisateur.
 *
 * Vérifie que l'utilisateur authentifié a le statut ACTIF.
 * Indépendant de tout espace : s'applique aussi bien aux routes globales
 * qu'aux routes tenant.
 *
 * Dépendances : Auth (doit avoir peuplé $request->user).
 * Effets : aucun (filtre uniquement).
 *
 */
class Statut
{
    /**
     * Lève 401 si non authentifié, 403 si le compte n'est pas actif.
     */
    public static function require(Request $request): void
    {
        $userId = $request->user['user_id'] ?? null;
        if ($userId === null) {
            Response::error('Utilisateur non authentifié', 401);
        }

        $isActive = (bool) Client::scalar(
            'SELECT 1 FROM utilisateurs WHERE id = :id AND statut = "ACTIF" LIMIT 1',
            [':id' => $userId]
        );

        if ($isActive === false) {
            Response::error('Compte inactif', 403);
        }
    }
}