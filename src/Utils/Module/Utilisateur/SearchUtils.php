<?php

namespace Vinted\Utils\Module\Utilisateur;

use Vinted\Core\Client;
use Vinted\Utils\Enum;

class SearchUtils
{
    /**
     * Vérifie si une adresse email est déjà associée à un compte utilisateur.
     *
     * @param string $email Adresse email à vérifier.
     * @return bool         True si l'email existe déjà, false sinon.
     */
    public function emailExists(string $email): bool
    {
        return Client::exists(
            'SELECT 1 FROM utilisateurs WHERE email = :email LIMIT 1',
            [':email' => mb_strtolower(trim($email), 'UTF-8')]
        );
    }

    /**
     * Vérifie si un identifiant Firebase est déjà associé à un compte utilisateur.
     *
     * @param string $firebaseId UID Firebase à vérifier.
     * @return bool              True si un compte existe déjà, false sinon.
     */
    public function firebaseIdExists(string $firebaseId): bool
    {
        return Client::exists(
            'SELECT 1 FROM utilisateurs WHERE firebase_id = :firebase_id LIMIT 1',
            [':firebase_id' => trim($firebaseId)]
        );
    }

    /**
     * Recherche un utilisateur par son identifiant UUID.
     *
     * @param string $id UUID de l'utilisateur.
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        return Client::one(
            'SELECT id, role_id, firebase_id, fournisseur, email, nom, prenom, photo, telephone, telephone_verifie_le, identite_verifiee_le, statut, motif_suspension, supprime_le
             FROM utilisateurs
             WHERE id = :id
             LIMIT 1',
            [':id' => trim($id)]
        );
    }

    /**
     * Vérifie si un numéro de téléphone confirmé est déjà associé à un utilisateur.
     *
     * @param string $telephone Numéro au format E.164.
     * @return bool             True si déjà utilisé, false sinon.
     */
    public function telephoneExists(string $telephone): bool
    {
        return Client::exists(
            'SELECT 1 FROM utilisateurs WHERE telephone = :telephone LIMIT 1',
            [':telephone' => trim($telephone)]
        );
    }

    /**
     * Retourne le nombre d'envois OTP effectués sur la dernière minute et la dernière heure.
     *
     * @param string $utilisateurId UUID de l'utilisateur.
     * @return array{last_minute: int, last_hour: int}
     */
    public function getPhoneVerificationRateStats(string $utilisateurId): array
    {
        $row = Client::one(
            'SELECT
                COALESCE(SUM(CASE WHEN cree_le >= DATE_SUB(NOW(), INTERVAL 1 MINUTE) THEN 1 ELSE 0 END), 0) AS last_minute,
                COALESCE(SUM(CASE WHEN cree_le >= DATE_SUB(NOW(), INTERVAL 1 HOUR) THEN 1 ELSE 0 END), 0) AS last_hour
             FROM verifications_telephone
             WHERE utilisateur_id = :utilisateur_id
               AND cree_le >= DATE_SUB(NOW(), INTERVAL 1 HOUR)',
            [':utilisateur_id' => trim($utilisateurId)]
        );

        return [
            'last_minute' => (int) ($row['last_minute'] ?? 0),
            'last_hour'   => (int) ($row['last_hour'] ?? 0),
        ];
    }

    /**
     * Récupère la dernière demande de vérification téléphone active (non utilisée et non expirée).
     *
     * @param string $utilisateurId UUID de l'utilisateur.
     * @return array<string, mixed>|null
     */
    public function findLatestActivePhoneVerification(string $utilisateurId): ?array
    {
        return Client::one(
            'SELECT id, utilisateur_id, telephone, code_hash, tentatives, expire_le, utilise_le
             FROM verifications_telephone
             WHERE utilisateur_id = :utilisateur_id
               AND utilise_le IS NULL
               AND expire_le > NOW()
             ORDER BY cree_le DESC
             LIMIT 1',
            [':utilisateur_id' => trim($utilisateurId)]
        );
    }

    /**
     * Recherche un utilisateur par son identifiant Firebase.
     *
     * @param string $firebaseId UID Firebase.
     * @return array<string, mixed>|null
     */
    public function findByFirebaseId(string $firebaseId): ?array
    {
        return Client::one(
            'SELECT id, role_id, firebase_id, fournisseur, email, nom, prenom, photo, statut, motif_suspension, supprime_le
             FROM utilisateurs
             WHERE firebase_id = :firebase_id
             LIMIT 1',
            [':firebase_id' => trim($firebaseId)]
        );
    }

    /**
     * Recherche un utilisateur par son adresse email.
     *
     * @param string $email Adresse email.
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        return Client::one(
            'SELECT id, role_id, firebase_id, fournisseur, email, nom, prenom, photo, password, statut, motif_suspension, supprime_le
             FROM utilisateurs
             WHERE email = :email
             LIMIT 1',
            [':email' => mb_strtolower(trim($email), 'UTF-8')]
        );
    }

    /**
     * Vérifie si l'utilisateur a déjà une demande de vérification d'identité en attente.
     */
    public function hasPendingIdentityVerification(string $utilisateurId): bool
    {
        return Client::exists(
            "SELECT 1
             FROM verifications_identite
             WHERE utilisateur_id = :utilisateur_id
               AND statut = 'EN_ATTENTE'
             LIMIT 1",
            [':utilisateur_id' => trim($utilisateurId)]
        );
    }

    /**
     * Vérifie si une empreinte NPI est déjà associée à un autre compte validé.
     */
    public function hasValidatedIdentityByFingerprint(string $empreinte, string $excludeUtilisateurId): bool
    {
        return Client::exists(
            "SELECT 1
             FROM verifications_identite v
             INNER JOIN utilisateurs u ON u.id = v.utilisateur_id
             WHERE v.npi_empreinte = :empreinte
               AND v.statut = 'VALIDE'
               AND v.utilisateur_id <> :utilisateur_id
               AND u.supprime_le IS NULL
             LIMIT 1",
            [
                ':empreinte'      => $empreinte,
                ':utilisateur_id' => trim($excludeUtilisateurId),
            ]
        );
    }

    /**
     * Retourne la dernière demande de vérification d'identité d'un utilisateur.
     *
     * @return array<string, mixed>|null
     */
    public function findLatestIdentityVerificationByUser(string $utilisateurId): ?array
    {
        return Client::one(
            'SELECT id, utilisateur_id, fichier_type, statut, motif_rejet, traite_par, traite_le, cree_le
             FROM verifications_identite
             WHERE utilisateur_id = :utilisateur_id
             ORDER BY cree_le DESC
             LIMIT 1',
            [':utilisateur_id' => trim($utilisateurId)]
        );
    }

    /**
     * Retourne une demande de vérification d'identité avec les infos de l'utilisateur.
     *
     * @return array<string, mixed>|null
     */
    public function findIdentityVerificationById(string $verificationId): ?array
    {
        return Client::one(
            'SELECT
                v.id,
                v.utilisateur_id,
                v.npi_chiffre,
                v.npi_empreinte,
                v.fichier_cip,
                v.fichier_type,
                v.statut,
                v.motif_rejet,
                v.traite_par,
                v.traite_le,
                v.cree_le,
                u.nom,
                u.prenom,
                u.email,
                u.telephone,
                u.photo,
                u.identite_verifiee_le
             FROM verifications_identite v
             INNER JOIN utilisateurs u ON u.id = v.utilisateur_id
             WHERE v.id = :id
             LIMIT 1',
            [':id' => trim($verificationId)]
        );
    }

    /**
     * Liste paginée des demandes de vérification d'identité par statut.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, par_page: int}
     */
    public function listIdentityVerifications(string $statut = 'EN_ATTENTE', int $page = 1, int $parPage = 20): array
    {
        $parPage = max(1, min(100, $parPage));
        $page    = max(1, $page);
        $offset  = ($page - 1) * $parPage;

        $total = (int) Client::scalar(
            'SELECT COUNT(*) FROM verifications_identite WHERE statut = :statut',
            [':statut' => $statut]
        );

        $items = Client::all(
            'SELECT
                v.id,
                v.utilisateur_id,
                v.fichier_type,
                v.statut,
                v.motif_rejet,
                v.traite_par,
                v.traite_le,
                v.cree_le,
                u.nom,
                u.prenom,
                u.email,
                u.telephone
             FROM verifications_identite v
             INNER JOIN utilisateurs u ON u.id = v.utilisateur_id
             WHERE v.statut = :statut
             ORDER BY v.cree_le ASC
             LIMIT ' . (int) $parPage . ' OFFSET ' . (int) $offset,
            [':statut' => $statut]
        );

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'par_page' => $parPage,
        ];
    }

    /**
     * Retourne les UUID des administrateurs actifs de la plateforme.
     *
     * @return string[]
     */
    public function findActiveAdminIds(): array
    {
        $rows = Client::all(
            "SELECT u.id
             FROM utilisateurs u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE UPPER(r.nom) = UPPER(:role_nom)
               AND u.statut = 'ACTIF'
               AND u.supprime_le IS NULL",
            [':role_nom' => Enum::ROLES[1]]
        );

        return array_column($rows, 'id');
    }

    /**
     * Vérifie si une adresse email est déjà utilisée par un autre utilisateur.
     */
    public function emailExistsForOtherUser(string $email, string $excludeUtilisateurId): bool
    {
        return Client::exists(
            'SELECT 1 FROM utilisateurs WHERE email = :email AND id <> :id LIMIT 1',
            [
                ':email' => mb_strtolower(trim($email), 'UTF-8'),
                ':id'    => trim($excludeUtilisateurId),
            ]
        );
    }

    /**
     * Récupère les informations de sécurité (présence de mot de passe) d'un utilisateur.
     *
     * @return array<string, mixed>|null
     */
    public function findSecurityStateById(string $id): ?array
    {
        return Client::one(
            'SELECT id, fournisseur, password, statut, supprime_le
             FROM utilisateurs
             WHERE id = :id
             LIMIT 1',
            [':id' => trim($id)]
        );
    }
}
