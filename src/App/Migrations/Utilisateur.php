<?php

namespace Vinted\Migrations;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;
use Vinted\Utils\Enum;
use Vinted\Utils\Models\Role;

/**
 * Migration du module Authentification / Utilisateurs.
 *
 * Dépendance : CoreMigration doit être exécutée AVANT (la table `roles` doit exister
 * pour la clé étrangère de `utilisateurs`).
 *
 * Convention : tous les identifiants sont des CHAR(36) ascii_bin (UUID v4 généré côté PHP
 * avec Ramsey\Uuid). Les colonnes de clé étrangère doivent avoir EXACTEMENT le même type,
 * le même jeu de caractères et la même collation que la colonne référencée.
 */
class Utilisateur
{
    public static function run(): array
    {
        return [

            // ------------------------------------------------------------------
            // 1. utilisateurs
            // ------------------------------------------------------------------
            'create_utilisateurs_table' => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS utilisateurs (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            role_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            firebase_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
                            fournisseur ENUM('google','facebook','email') NOT NULL,
                            email VARCHAR(190) NULL,
                            nom VARCHAR(80) NULL,
                            prenom VARCHAR(80) NULL,
                            photo VARCHAR(255) NULL,
                            password VARCHAR(250) NULL,
                            telephone VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
                            telephone_verifie_le DATETIME NULL,
                            identite_verifiee_le DATETIME NULL,
                            statut ENUM('ACTIF','SUSPENDUE') NOT NULL DEFAULT 'ACTIF',
                            motif_suspension VARCHAR(255) NULL,
                            derniere_connexion_le DATETIME NULL,
                            cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                            supprime_le DATETIME NULL,
                            PRIMARY KEY (id),
                            UNIQUE KEY uq_utilisateurs_firebase_id (firebase_id),
                            UNIQUE KEY uq_utilisateurs_email (email),
                            UNIQUE KEY uq_utilisateurs_telephone (telephone),
                            KEY idx_utilisateurs_role_id (role_id),
                            KEY idx_utilisateurs_statut (statut),
                            CONSTRAINT fk_utilisateurs_role
                                FOREIGN KEY (role_id) REFERENCES roles (id)
                                ON DELETE RESTRICT ON UPDATE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                Client::query($sql);

                $count = (int) Client::query("SELECT COUNT(*) from utilisateurs")->fetchColumn();
                if ($count === 0){
                    Client::insert('utilisateurs', [
                        'id' => Uuid::uuid4()->toString(),
                        'role_id' => Role::id(Enum::ROLES[1]),
                        'email' => ADMIN_INFOS['email'],
                        'fournisseur' => 'email',
                        'nom' => ADMIN_INFOS['nom'],
                        'prenom' => ADMIN_INFOS['prenom'],
                        'password' => password_hash(ADMIN_INFOS['password'], PASSWORD_BCRYPT) 
                    ]);
                }
            },

            // ------------------------------------------------------------------
            // 2. verifications_telephone (codes OTP)
            // ------------------------------------------------------------------
            'create_verifications_telephone_table' => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS verifications_telephone (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            telephone VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            code_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            tentatives TINYINT UNSIGNED NOT NULL DEFAULT 0,
                            expire_le DATETIME NOT NULL,
                            utilise_le DATETIME NULL,
                            cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            PRIMARY KEY (id),
                            KEY idx_verif_tel_utilisateur (utilisateur_id, expire_le),
                            CONSTRAINT fk_verif_tel_utilisateur
                                FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id)
                                ON DELETE CASCADE ON UPDATE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                Client::query($sql);
            },

            // ------------------------------------------------------------------
            // 3. verifications_identite (NPI + fichier CIP)
            // ------------------------------------------------------------------
            'create_verifications_identite_table' => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS verifications_identite (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            npi_chiffre TEXT NOT NULL,
                            npi_empreinte CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            fichier_cip VARCHAR(255) NOT NULL,
                            fichier_type ENUM('IMAGE','PDF') NOT NULL,
                            statut ENUM('EN_ATTENTE','VALIDE','REJETE') NOT NULL DEFAULT 'EN_ATTENTE',
                            motif_rejet VARCHAR(255) NULL,
                            traite_par CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
                            traite_le DATETIME NULL,
                            cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            PRIMARY KEY (id),
                            KEY idx_verif_identite_utilisateur (utilisateur_id, statut),
                            KEY idx_verif_identite_empreinte (npi_empreinte),
                            KEY idx_verif_identite_statut (statut),
                            CONSTRAINT fk_verif_identite_utilisateur
                                FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs (id)
                                ON DELETE CASCADE ON UPDATE CASCADE,
                            CONSTRAINT fk_verif_identite_traite_par
                                FOREIGN KEY (traite_par) REFERENCES utilisateurs (id)
                                ON DELETE SET NULL ON UPDATE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                Client::query($sql);
            },
        ];
    }
}