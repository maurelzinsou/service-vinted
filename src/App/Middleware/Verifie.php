<?php

namespace Vinted\Middleware;

use Vinted\Core\Client;
use Vinted\Core\Request;
use Vinted\Core\Response;

/**
 * Middleware de contrôle de la vérification du compte.
 *
 * Deux contrôles indépendants :
 *   - telephone() : le numéro de téléphone a été validé par OTP ;
 *   - identite()  : l'identité (NPI + CIP) a été validée par un administrateur/modérateur.
 *
 * Les indicateurs sont relus en base à chaque appel (et non depuis $request->user) :
 * une validation ou une révocation prend effet immédiatement, sans attendre le
 * renouvellement du token.
 *
 * Dépendances : Auth (doit avoir peuplé $request->user).
 * Effets : aucun (filtre uniquement).
 *
 * @package Vinted\Middleware
 */
class Verifie
{
    /**
     * Lève 401 si non authentifié, 403 si le téléphone n'est pas vérifié.
     */
    public static function telephone(Request $request): void
    {
        $indicateurs = self::indicateurs($request);

        if ($indicateurs['telephone_verifie_le'] === null) {
            Response::error(
                'Vous devez d\'abord vérifier votre numéro de téléphone.',
                403,
                ['code' => 'telephone_non_verifie']
            );
        }
    }

    /**
     * Lève 401 si non authentifié, 403 si l'identité n'a pas été validée.
     *
     * Le détail renvoie aussi l'état de la dernière demande (EN_ATTENTE, REJETE ou null
     * si aucune) pour que le frontend affiche le bon message.
     */
    public static function identite(Request $request): void
    {
        $indicateurs = self::indicateurs($request);

        if ($indicateurs['identite_verifiee_le'] !== null) {
            return;
        }

        $statutDemande = Client::query(
            'SELECT statut
             FROM verifications_identite
             WHERE utilisateur_id = :id
             ORDER BY cree_le DESC
             LIMIT 1',
            [':id' => $indicateurs['id']]
        )->fetchColumn();

        $message = match ($statutDemande) {
            'EN_ATTENTE' => 'Votre identité est en cours de vérification. Vous pourrez publier dès sa validation.',
            'REJETE'     => 'Votre demande de vérification d\'identité a été rejetée. Veuillez en soumettre une nouvelle.',
            default      => 'Vous devez faire valider votre identité pour effectuer cette action.',
        };

        Response::error($message, 403, [
            'code'           => 'identite_non_verifiee',
            'statut_demande' => $statutDemande === false ? null : $statutDemande,
        ]);
    }

    /**
     * Lit les indicateurs de vérification de l'utilisateur authentifié.
     *
     * @return array{id: string, telephone_verifie_le: ?string, identite_verifiee_le: ?string}
     */
    private static function indicateurs(Request $request): array
    {
        $userId = $request->user['user_id'] ?? null;
        if ($userId === null) {
            Response::error('Utilisateur non authentifié', 401);
        }

        $ligne = Client::one(
            'SELECT id, telephone_verifie_le, identite_verifiee_le
             FROM utilisateurs
             WHERE id = :id AND supprime_le IS NULL
             LIMIT 1',
            [':id' => $userId]
        );

        if (!$ligne) {
            Response::error('Utilisateur non authentifié', 401);
        }

        return $ligne;
    }
}