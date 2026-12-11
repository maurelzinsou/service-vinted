<?php

namespace Vinted\Migrations;

use Vinted\Core\Client;

/**
 * Migration Annonce : annonces, images, videos, valeurs d'attributs, imei, mises en avant.
 * Depend de : utilisateurs, categories, attributs_categorie.
 */
class Annonce
{
    public static function run(): array
    {
        $opts = "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $uuid = "CHAR(36) CHARACTER SET ascii COLLATE ascii_bin";

        return [
            "create_annonces_table" => function () use ($uuid): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS annonces (
                        id $uuid NOT NULL
                            COMMENT 'Identifiant UUID v4 de l annonce',
                        utilisateur_id $uuid NOT NULL
                            COMMENT 'Vendeur proprietaire de l annonce',
                        categorie_id $uuid NOT NULL
                            COMMENT 'Categorie de l article',
                        titre VARCHAR(150) NOT NULL
                            COMMENT 'Titre de l annonce',
                        description TEXT NOT NULL
                            COMMENT 'Description detaillee de l article',
                        etat ENUM('NEUF','COMME_NEUF','BON_ETAT','ETAT_CORRECT','A_REPARER') NOT NULL
                            COMMENT 'Etat general de l article',
                        prix_vendeur INT UNSIGNED NOT NULL
                            COMMENT 'Prix fixe par le vendeur en FCFA (montant qu il percoit)',
                        commission_taux DECIMAL(5,2) NOT NULL
                            COMMENT 'Taux de commission applique en % (copie figee au moment de la publication)',
                        commission_montant INT UNSIGNED NOT NULL
                            COMMENT 'Commission en FCFA, calculee cote serveur',
                        prix_affiche INT UNSIGNED NOT NULL
                            COMMENT 'Prix visible par l acheteur = prix_vendeur + commission_montant (hors livraison)',
                        livraison_disponible TINYINT(1) NOT NULL DEFAULT 0
                            COMMENT '1 = le vendeur propose la livraison',
                        frais_livraison INT UNSIGNED NULL
                            COMMENT 'Frais de livraison en FCFA fixes par le vendeur (obligatoire si livraison_disponible = 1)',
                        retrait_disponible TINYINT(1) NOT NULL DEFAULT 1
                            COMMENT '1 = retrait sur place possible',
                        ville VARCHAR(100) NOT NULL
                            COMMENT 'Ville de l article (visible publiquement)',
                        quartier VARCHAR(100) NULL
                            COMMENT 'Quartier de l article (visible publiquement)',
                        lieu_retrait VARCHAR(255) NULL
                            COMMENT 'Adresse ou point de rendez-vous precis. MASQUE jusqu au paiement de la commande',
                        statut ENUM('BROUILLON','EN_ATTENTE','PUBLIEE','EN_PAUSE','RESERVEE','VENDUE','EXPIREE','REFUSEE')
                            NOT NULL DEFAULT 'BROUILLON'
                            COMMENT 'Cycle de vie de l annonce',
                        motif_refus VARCHAR(255) NULL
                            COMMENT 'Motif donne par le moderateur en cas de refus',
                        modere_par $uuid NULL
                            COMMENT 'Moderateur ou administrateur ayant traite l annonce',
                        modere_le DATETIME NULL
                            COMMENT 'Date de la decision de moderation',
                        publiee_le DATETIME NULL
                            COMMENT 'Date de premiere publication',
                        expire_le DATETIME NULL
                            COMMENT 'Date d expiration automatique',
                        vendu_le DATETIME NULL
                            COMMENT 'Date de vente du produit',
                        mise_en_avant_jusqu_le DATETIME NULL
                            COMMENT 'Copie denormalisee de la fin de mise en avant active (NULL = non promue), pour trier sans jointure',
                        a_video TINYINT(1) NOT NULL DEFAULT 0
                            COMMENT '1 = l annonce possede une video validee (icone video dans les listes)',
                        nb_vues INT UNSIGNED NOT NULL DEFAULT 0
                            COMMENT 'Compteur de consultations de la fiche',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date de creation',
                        modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                            COMMENT 'Date de derniere modification',
                        supprime_le DATETIME NULL
                            COMMENT 'Suppression logique : renseigne = annonce supprimee',
                        PRIMARY KEY (id),
                        KEY idx_annonces_statut_publiee (statut, publiee_le),
                        KEY idx_annonces_categorie_statut (categorie_id, statut),
                        KEY idx_annonces_utilisateur_statut (utilisateur_id, statut),
                        KEY idx_annonces_promo (statut, mise_en_avant_jusqu_le),
                        KEY idx_annonces_ville (ville, statut),
                        KEY idx_annonces_expire (statut, expire_le),
                        KEY idx_annonces_modere_par (modere_par),
                        FULLTEXT KEY ft_annonces_recherche (titre, description),
                        CONSTRAINT fk_annonces_utilisateur FOREIGN KEY (utilisateur_id)
                            REFERENCES utilisateurs (id) ON DELETE RESTRICT ON UPDATE CASCADE,
                        CONSTRAINT fk_annonces_categorie FOREIGN KEY (categorie_id)
                            REFERENCES categories (id) ON DELETE RESTRICT ON UPDATE CASCADE,
                        CONSTRAINT fk_annonces_modere_par FOREIGN KEY (modere_par)
                            REFERENCES utilisateurs (id) ON DELETE SET NULL ON UPDATE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    COMMENT='Annonces d articles de seconde main'
                ";

                Client::query($sql);
            },

            "create_annonce_images_table" => function () use ($uuid): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS annonce_images (
                        id $uuid NOT NULL
                            COMMENT 'Identifiant UUID v4 de l image',
                        annonce_id $uuid NOT NULL
                            COMMENT 'Annonce a laquelle appartient la photo',
                        cle_fichier VARCHAR(255) NOT NULL
                            COMMENT 'Cle du fichier WebP dans le bucket public',
                        cle_miniature VARCHAR(255) NULL
                            COMMENT 'Cle de la miniature WebP (listes, faible consommation de data)',
                        ordre TINYINT UNSIGNED NOT NULL DEFAULT 0
                            COMMENT 'Position d affichage dans la galerie',
                        principale TINYINT(1) NOT NULL DEFAULT 0
                            COMMENT '1 = photo de couverture de l annonce',
                        largeur SMALLINT UNSIGNED NULL
                            COMMENT 'Largeur en pixels',
                        hauteur SMALLINT UNSIGNED NULL
                            COMMENT 'Hauteur en pixels',
                        poids INT UNSIGNED NULL
                            COMMENT 'Poids du fichier en octets',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date d envoi',
                        PRIMARY KEY (id),
                        KEY idx_annonce_images_ordre (annonce_id, ordre),
                        CONSTRAINT fk_annonce_images_annonce FOREIGN KEY (annonce_id)
                            REFERENCES annonces (id) ON DELETE CASCADE ON UPDATE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    COMMENT='Photos des annonces (jusqu a 8)'
                ";
                Client::query($sql);
            },

            "create_annonce_videos_table" => function () use ($uuid): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS annonce_videos (
                        id $uuid NOT NULL
                            COMMENT 'Identifiant UUID v4 de la video',
                        annonce_id $uuid NOT NULL
                            COMMENT 'Annonce a laquelle appartient la video',
                        cle_fichier VARCHAR(255) NOT NULL
                            COMMENT 'Cle du fichier MP4 dans le bucket public',
                        cle_miniature VARCHAR(255) NULL
                            COMMENT 'Cle de l image d apercu (poster) affichee avant lecture',
                        duree_secondes SMALLINT UNSIGNED NULL
                            COMMENT 'Duree de la video en secondes (plafond : parametre video_duree_max_secondes)',
                        poids INT UNSIGNED NULL
                            COMMENT 'Poids du fichier en octets (plafond : parametre video_poids_max_mo)',
                        largeur SMALLINT UNSIGNED NULL
                            COMMENT 'Largeur en pixels',
                        hauteur SMALLINT UNSIGNED NULL
                            COMMENT 'Hauteur en pixels (format vertical attendu : hauteur > largeur)',
                        mime VARCHAR(50) NOT NULL DEFAULT 'video/mp4'
                            COMMENT 'Type MIME du fichier (video/mp4 uniquement)',
                        statut ENUM('EN_TRAITEMENT','EN_ATTENTE','VALIDEE','REFUSEE') NOT NULL DEFAULT 'EN_TRAITEMENT'
                            COMMENT 'Moderation de la video, independante de celle de l annonce',
                        motif_refus VARCHAR(255) NULL
                            COMMENT 'Motif du refus de la video',
                        modere_par $uuid NULL
                            COMMENT 'Moderateur ayant traite la video',
                        modere_le DATETIME NULL
                            COMMENT 'Date de la decision de moderation',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date d envoi',
                        PRIMARY KEY (id),
                        KEY idx_annonce_videos_annonce (annonce_id, statut),
                        KEY idx_annonce_videos_statut (statut, cree_le),
                        KEY idx_annonce_videos_modere_par (modere_par),
                        CONSTRAINT fk_annonce_videos_annonce FOREIGN KEY (annonce_id)
                            REFERENCES annonces (id) ON DELETE CASCADE ON UPDATE CASCADE,
                        CONSTRAINT fk_annonce_videos_modere_par FOREIGN KEY (modere_par)
                            REFERENCES utilisateurs (id) ON DELETE SET NULL ON UPDATE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    COMMENT='Videos courtes (format Short/TikTok) des annonces, upload uniquement'
                ";
                Client::query($sql);
            },

            "create_annonce_valeurs_attributs_table" => function () use ($uuid, $opts): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS annonce_valeurs_attributs (
                        id $uuid NOT NULL
                            COMMENT 'Identifiant UUID v4 de la valeur',
                        annonce_id $uuid NOT NULL
                            COMMENT 'Annonce concernee',
                        attribut_id $uuid NOT NULL
                            COMMENT 'Champ de categorie renseigne',
                        valeur TEXT NOT NULL
                            COMMENT 'Valeur brute saisie (chiffree si l attribut est sensible)',
                        valeur_nombre DECIMAL(12,2) NULL
                            COMMENT 'Valeur numerique pour filtrer et trier (attributs de type NOMBRE)',
                        valeur_date DATE NULL
                            COMMENT 'Valeur de date (ex : peremption) pour controles et rappels',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_annonce_attribut (annonce_id, attribut_id),
                        KEY idx_valeurs_filtre (attribut_id, valeur(100)),
                        KEY idx_valeurs_nombre (attribut_id, valeur_nombre),
                        KEY idx_valeurs_date (attribut_id, valeur_date),
                        CONSTRAINT fk_valeurs_annonce FOREIGN KEY (annonce_id)
                            REFERENCES annonces (id) ON DELETE CASCADE ON UPDATE CASCADE,
                        CONSTRAINT fk_valeurs_attribut FOREIGN KEY (attribut_id)
                            REFERENCES attributs_categorie (id) ON DELETE RESTRICT ON UPDATE CASCADE
                    ) $opts COMMENT='Valeurs des champs specifiques saisies pour chaque annonce'
                ";
                Client::query($sql);
            },

            "create_annonce_imei_table" => function () use ($uuid, $opts): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS annonce_imei (
                        id $uuid NOT NULL
                            COMMENT 'Identifiant UUID v4',
                        annonce_id $uuid NOT NULL
                            COMMENT 'Annonce de telephone concernee (une seule ligne par annonce)',
                        imei_chiffre TEXT NOT NULL
                            COMMENT 'IMEI chiffre, jamais expose publiquement',
                        imei_empreinte CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Empreinte SHA-256 de l IMEI (recherche et controle contre la liste des IMEI bloques)',
                        empreinte_active CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Egale a imei_empreinte tant que l annonce est active, NULL sinon. Son unicite interdit un meme IMEI dans deux annonces actives',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date d enregistrement',
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_annonce_imei_annonce (annonce_id),
                        UNIQUE KEY uq_annonce_imei_active (empreinte_active),
                        KEY idx_annonce_imei_empreinte (imei_empreinte),
                        CONSTRAINT fk_annonce_imei_annonce FOREIGN KEY (annonce_id)
                            REFERENCES annonces (id) ON DELETE CASCADE ON UPDATE CASCADE
                    ) $opts COMMENT='IMEI des telephones mis en vente (donnee sensible)'
                ";
                Client::query($sql);
            },

            "create_mises_en_avant_table" => function () use ($uuid, $opts): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS mises_en_avant (
                        id $uuid NOT NULL
                            COMMENT 'Identifiant UUID v4 de la mise en avant',
                        annonce_id $uuid NOT NULL
                            COMMENT 'Annonce promue',
                        utilisateur_id $uuid NOT NULL
                            COMMENT 'Utilisateur ayant choisi de promouvoir l annonce',
                        type ENUM('A_LA_UNE','TOP_CATEGORIE','VIDEO_VEDETTE') NOT NULL
                            COMMENT 'Emplacement vise : page d accueil, haut de categorie ou video en vedette',
                        source ENUM('ABONNEMENT','ACHAT_UNITAIRE','ADMIN') NOT NULL
                            COMMENT 'Origine du droit de promouvoir',
                        abonnement_id $uuid NULL
                            COMMENT 'Abonnement ayant donne le droit. Sans cle etrangere tant que le module abonnement n existe pas',
                        debut_le DATETIME NOT NULL
                            COMMENT 'Debut de la periode de mise en avant',
                        fin_le DATETIME NOT NULL
                            COMMENT 'Fin de la periode de mise en avant',
                        statut ENUM('PLANIFIEE','ACTIVE','TERMINEE','ANNULEE') NOT NULL DEFAULT 'PLANIFIEE'
                            COMMENT 'Etat de la mise en avant',
                        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                            COMMENT 'Date de creation',
                        PRIMARY KEY (id),
                        KEY idx_mav_statut_fin (statut, fin_le),
                        KEY idx_mav_utilisateur (utilisateur_id, statut),
                        KEY idx_mav_annonce (annonce_id, statut),
                        KEY idx_mav_emplacement (type, statut, debut_le),
                        CONSTRAINT fk_mav_annonce FOREIGN KEY (annonce_id)
                            REFERENCES annonces (id) ON DELETE CASCADE ON UPDATE CASCADE,
                        CONSTRAINT fk_mav_utilisateur FOREIGN KEY (utilisateur_id)
                            REFERENCES utilisateurs (id) ON DELETE RESTRICT ON UPDATE CASCADE
                    ) $opts COMMENT='Historique des mises en avant d annonces (promotion)'
                ";
                Client::query($sql);
            },
        ];
    }
}
