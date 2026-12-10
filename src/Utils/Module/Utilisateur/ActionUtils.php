<?php

namespace Vinted\Utils\Module\Utilisateur;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

class ActionUtils
{
    /**
     * Crée un nouvel utilisateur en base de données et retourne son UUID.
     *
     * @param array<string, mixed> $data Colonnes de la table `utilisateurs` à insérer.
     * @return string                    UUID v4 de l'utilisateur créé.
     */
    public function create(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('utilisateurs', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * Met à jour les champs d'un utilisateur ciblé par son UUID.
     *
     * @param string               $id   UUID de l'utilisateur.
     * @param array<string, mixed> $data Colonnes à mettre à jour.
     * @return int                       Nombre de lignes affectées.
     */
    public function updateById(string $id, array $data): int
    {
        return Client::updateById('utilisateurs', $id, $data);
    }

    /**
     * Invalide les anciens codes de vérification téléphone actifs d'un utilisateur
     * puis enregistre le nouveau code hashé.
     *
     * @return string UUID de la ligne créée dans `verifications_telephone`.
     */
    public function createPhoneVerification(
        string $utilisateurId,
        string $telephone,
        string $codeHash,
        string $expireLe
    ): string {
        $id = Uuid::uuid4()->toString();

        Client::transaction(function () use ($id, $utilisateurId, $telephone, $codeHash, $expireLe): void {
            Client::query(
                'UPDATE verifications_telephone
                 SET expire_le = NOW()
                 WHERE utilisateur_id = :utilisateur_id
                   AND utilise_le IS NULL
                   AND expire_le > NOW()',
                [':utilisateur_id' => $utilisateurId]
            );

            Client::insert('verifications_telephone', [
                'id'             => $id,
                'utilisateur_id' => $utilisateurId,
                'telephone'      => $telephone,
                'code_hash'      => $codeHash,
                'tentatives'     => 0,
                'expire_le'      => $expireLe,
            ]);
        });

        return $id;
    }

    /**
     * Supprime une demande de vérification téléphone (utilisé si l'envoi du message échoue).
     */
    public function deletePhoneVerification(string $verificationId): int
    {
        return Client::deleteById('verifications_telephone', $verificationId);
    }

    /**
     * Incrémente le compteur de tentatives d'une vérification téléphone.
     * Invalide le code si le seuil maximal est atteint.
     */
    public function registerFailedPhoneAttempt(string $verificationId, int $maxAttempts): int
    {
        return Client::transaction(function () use ($verificationId, $maxAttempts): int {
            Client::increment(
                'verifications_telephone',
                'tentatives',
                1,
                'id = :id',
                ['id' => $verificationId]
            );

            $attempts = (int) Client::scalar(
                'SELECT tentatives FROM verifications_telephone WHERE id = :id LIMIT 1',
                [':id' => $verificationId]
            );

            if ($attempts >= $maxAttempts) {
                Client::query(
                    'UPDATE verifications_telephone SET expire_le = NOW() WHERE id = :id',
                    [':id' => $verificationId]
                );
            }

            return $attempts;
        });
    }

    /**
     * Marque le code comme utilisé et enregistre le numéro vérifié sur l'utilisateur
     * dans une transaction atomique.
     *
     * @return bool False si le code a déjà été utilisé ou expiré entre-temps.
     */
    public function confirmPhoneVerification(string $verificationId, string $utilisateurId, string $telephone): bool
    {
        return Client::transaction(function () use ($verificationId, $utilisateurId, $telephone): bool {
            $affected = Client::query(
                'UPDATE verifications_telephone
                 SET utilise_le = NOW()
                 WHERE id = :id
                   AND utilisateur_id = :utilisateur_id
                   AND utilise_le IS NULL
                   AND expire_le > NOW()',
                [
                    ':id'             => $verificationId,
                    ':utilisateur_id' => $utilisateurId,
                ]
            )->rowCount();

            if ($affected === 0) {
                return false;
            }

            Client::query(
                'UPDATE utilisateurs
                 SET telephone = :telephone,
                     telephone_verifie_le = NOW()
                 WHERE id = :id',
                [
                    ':telephone' => $telephone,
                    ':id'        => $utilisateurId,
                ]
            );

            return true;
        });
    }

    /**
     * Crée une demande de vérification d'identité et retourne son UUID.
     *
     * @param array<string, mixed> $data
     */
    public function createIdentityVerification(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('verifications_identite', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * Valide une demande d'identité et met à jour `identite_verifiee_le` dans une transaction.
     */
    public function approveIdentityVerification(string $verificationId, string $utilisateurId, string $adminId): bool
    {
        return Client::transaction(function () use ($verificationId, $utilisateurId, $adminId): bool {
            $affected = Client::query(
                "UPDATE verifications_identite
                 SET statut = 'VALIDE',
                     motif_rejet = NULL,
                     traite_par = :traite_par,
                     traite_le = NOW()
                 WHERE id = :id
                   AND statut = 'EN_ATTENTE'",
                [
                    ':traite_par' => $adminId,
                    ':id'         => $verificationId,
                ]
            )->rowCount();

            if ($affected === 0) {
                return false;
            }

            Client::query(
                'UPDATE utilisateurs
                 SET identite_verifiee_le = NOW()
                 WHERE id = :id',
                [':id' => $utilisateurId]
            );

            return true;
        });
    }

    /**
     * Rejette une demande de vérification d'identité en enregistrant le motif et l'administrateur.
     */
    public function rejectIdentityVerification(string $verificationId, string $adminId, string $motif): bool
    {
        $affected = Client::query(
            "UPDATE verifications_identite
             SET statut = 'REJETE',
                 motif_rejet = :motif_rejet,
                 traite_par = :traite_par,
                 traite_le = NOW()
             WHERE id = :id
               AND statut = 'EN_ATTENTE'",
            [
                ':motif_rejet' => $motif,
                ':traite_par'  => $adminId,
                ':id'          => $verificationId,
            ]
        )->rowCount();

        return $affected > 0;
    }
}
