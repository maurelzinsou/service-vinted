<?php

namespace Vinted\Utils\Models;

use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

/**
 * Acces a la table `notifications` (notifications internes a l'application).
 *
 * Toutes les methodes qui agissent sur UNE notification exigent aussi l'id de
 * l'utilisateur : un utilisateur ne peut ainsi jamais lire, modifier ou supprimer
 * la notification d'un autre.
 */
class Notification
{
    /** Doit correspondre a l'ENUM de la migration. */
    public const TYPES = ['INFO', 'SUCCES', 'ALERTE', 'ERREUR'];

    private const TITRE_MAX    = 150;
    private const PAR_PAGE_MAX = 100;
    private const LOT_INSERT   = 500;

    // =====================================================================
    //  AJOUT
    // =====================================================================

    /**
     * Ajoute une notification a un utilisateur.
     *
     * @return string Identifiant (UUID) de la notification creee.
     */
    public static function ajouter(
        string $utilisateurId,
        string $titre,
        ?string $contenu = null,
        string $type = 'INFO'
    ): string {
        $id = Uuid::uuid4()->toString();

        Client::insert('notifications', self::ligne($id, $utilisateurId, $titre, $contenu, $type));

        return $id;
    }

    /**
     * Ajoute la meme notification a plusieurs utilisateurs (ex. annonce a tous les moderateurs).
     *
     * @param string[] $utilisateurIds
     * @return int Nombre de notifications creees.
     */
    public static function ajouterPourPlusieurs(
        array $utilisateurIds,
        string $titre,
        ?string $contenu = null,
        string $type = 'INFO'
    ): int {
        $utilisateurIds = array_values(array_unique($utilisateurIds));
        $total = 0;

        foreach (array_chunk($utilisateurIds, self::LOT_INSERT) as $lot) {
            $lignes = array_map(
                static fn (string $uid): array => self::ligne(Uuid::uuid4()->toString(), $uid, $titre, $contenu, $type),
                $lot
            );
            $total += Client::insertMany('notifications', $lignes);
        }

        return $total;
    }

    // =====================================================================
    //  LECTURE
    // =====================================================================

    /**
     * Liste les notifications d'un utilisateur, de la plus recente a la plus ancienne.
     *
     * @param bool $nonLuesSeulement true = uniquement les non lues.
     * @return array<int, array> Chaque ligne contient aussi 'lue' (bool).
     */
    public static function lister(
        string $utilisateurId,
        int $page = 1,
        int $parPage = 20,
        bool $nonLuesSeulement = false
    ): array {
        $parPage = max(1, min(self::PAR_PAGE_MAX, $parPage));
        $offset  = (max(1, $page) - 1) * $parPage;

        // LIMIT/OFFSET sont des entiers castes : injectes directement (sans risque),
        // car un parametre lie serait envoye comme une chaine et ferait echouer la requete.
        $sql = 'SELECT id, titre, type, content, read_at, notified_at
                FROM notifications
                WHERE utilisateur_id = :uid'
            . ($nonLuesSeulement ? ' AND read_at IS NULL' : '')
            . ' ORDER BY notified_at DESC, id DESC'
            . ' LIMIT ' . (int) $parPage . ' OFFSET ' . (int) $offset;

        return array_map([self::class, 'formater'], Client::all($sql, [':uid' => $utilisateurId]));
    }

    /** Retourne une notification de l'utilisateur, ou null. */
    public static function trouver(string $id, string $utilisateurId): ?array
    {
        $ligne = Client::one(
            'SELECT id, titre, type, content, read_at, notified_at
             FROM notifications
             WHERE id = :id AND utilisateur_id = :uid
             LIMIT 1',
            [':id' => $id, ':uid' => $utilisateurId]
        );

        return $ligne === null ? null : self::formater($ligne);
    }

    /** Nombre de notifications non lues (pastille de la cloche). */
    public static function compterNonLues(string $utilisateurId): int
    {
        return (int) Client::scalar(
            'SELECT COUNT(*) FROM notifications WHERE utilisateur_id = :uid AND read_at IS NULL',
            [':uid' => $utilisateurId]
        );
    }

    // =====================================================================
    //  MISE A JOUR
    // =====================================================================

    /** Marque une notification comme lue. Retourne false si elle n'existe pas ou etait deja lue. */
    public static function marquerLue(string $id, string $utilisateurId): bool
    {
        return Client::query(
            'UPDATE notifications SET read_at = NOW()
             WHERE id = :id AND utilisateur_id = :uid AND read_at IS NULL',
            [':id' => $id, ':uid' => $utilisateurId]
        )->rowCount() > 0;
    }

    /** Marque toutes les notifications non lues comme lues. Retourne leur nombre. */
    public static function marquerToutesLues(string $utilisateurId): int
    {
        return Client::query(
            'UPDATE notifications SET read_at = NOW()
             WHERE utilisateur_id = :uid AND read_at IS NULL',
            [':uid' => $utilisateurId]
        )->rowCount();
    }

    // =====================================================================
    //  SUPPRESSION
    // =====================================================================

    /** Supprime une notification de l'utilisateur. */
    public static function supprimer(string $id, string $utilisateurId): bool
    {
        return Client::delete(
            'notifications',
            'id = :id AND utilisateur_id = :uid',
            [':id' => $id, ':uid' => $utilisateurId]
        ) > 0;
    }

    /** Supprime toutes les notifications lues d'un utilisateur. Retourne leur nombre. */
    public static function supprimerLues(string $utilisateurId): int
    {
        return Client::delete(
            'notifications',
            'utilisateur_id = :uid AND read_at IS NOT NULL',
            [':uid' => $utilisateurId]
        );
    }

    /**
     * Nettoyage (cron) : supprime les notifications LUES plus vieilles que $jours jours.
     *
     * @return int Nombre de lignes supprimees.
     */
    public static function purgerAnciennes(int $jours = 90): int
    {
        return Client::delete(
            'notifications',
            'read_at IS NOT NULL AND notified_at < (NOW() - INTERVAL ' . max(1, $jours) . ' DAY)'
        );
    }

    // =====================================================================
    //  INTERNE
    // =====================================================================

    /** Construit une ligne a inserer en validant le type et en limitant le titre. */
    private static function ligne(string $id, string $utilisateurId, string $titre, ?string $contenu, string $type): array
    {
        $type = strtoupper($type);
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Type de notification invalide : {$type}");
        }

        $titre = trim($titre);
        if ($titre === '') {
            throw new InvalidArgumentException('Le titre de la notification est obligatoire.');
        }

        return [
            'id'             => $id,
            'utilisateur_id' => $utilisateurId,
            'titre'          => mb_substr($titre, 0, self::TITRE_MAX),
            'type'           => $type,
            'content'        => $contenu,
        ];
    }

    /** Ajoute l'indicateur booleen 'lue' pour simplifier le frontend. */
    private static function formater(array $ligne): array
    {
        $ligne['lue'] = $ligne['read_at'] !== null;

        return $ligne;
    }
}