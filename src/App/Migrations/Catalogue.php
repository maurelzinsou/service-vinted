<?php

namespace Vinted\Migrations;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

/**
 * Migration Catalogue : categories, attributs dynamiques, parametres.
 * Ordre : Core -> Utilisateur -> Auth -> Notification -> Catalogue -> Annonce
 */
class Catalogue
{
    public static function run(): array
    {
        return [
            "create_categories_table" => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS categories (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            parent_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                                COMMENT 'Categorie parente (sous-categories). NULL = categorie racine',
                            nom VARCHAR(100) NOT NULL,
                            slug VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                                COMMENT 'Identifiant lisible unique utilise dans les URL',
                            description VARCHAR(255) NULL
                                COMMENT 'Courte description affichee aux utilisateurs',
                            icone VARCHAR(100) NULL
                                COMMENT 'Nom ou cle de l icone associee',
                            ordre SMALLINT NOT NULL DEFAULT 0
                                COMMENT 'Position d affichage (ordre croissant)',
                            actif TINYINT(1) NOT NULL DEFAULT 1
                                COMMENT '1 = visible et utilisable, 0 = masquee sans etre supprimee',
                            commission_taux DECIMAL(5,2) NULL
                                COMMENT 'Taux de commission en % propre a la categorie. NULL = taux global (table parametres)',
                            commission_minimum INT UNSIGNED NULL
                                COMMENT 'Commission minimum en FCFA par transaction pour cette categorie. NULL = minimum global',
                            moderation_prealable TINYINT(1) NOT NULL DEFAULT 0
                                COMMENT '1 = toute annonce doit etre validee manuellement avant publication',
                            photos_min TINYINT UNSIGNED NOT NULL DEFAULT 1
                                COMMENT 'Nombre minimum de photos exigees pour publier',
                            photos_max TINYINT UNSIGNED NOT NULL DEFAULT 8
                                COMMENT 'Nombre maximum de photos autorisees',
                            video_autorisee TINYINT(1) NOT NULL DEFAULT 1
                                COMMENT '1 = les vendeurs peuvent ajouter une video courte dans cette categorie',
                            cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                COMMENT 'Date de creation',
                            modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                                COMMENT 'Date de derniere modification',
                            supprime_le DATETIME NULL
                                COMMENT 'Suppression logique : renseigne = categorie supprimee',
                            PRIMARY KEY (id),
                            UNIQUE KEY uq_categories_slug (slug),
                            KEY idx_categories_parent (parent_id),
                            KEY idx_categories_actif_ordre (actif, ordre),
                            CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id)
                                REFERENCES categories (id) ON DELETE SET NULL ON UPDATE CASCADE
                        )ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci 
                        COMMENT='Categories d articles (extensibles depuis le back-office)'";
                Client::query($sql);

                $count = (int) Client::scalar('SELECT COUNT(*) FROM categories');

                if ($count === 0) {
                    $categories = [
                        ['vetements', 'Vêtements, chaussures et accessoires', 'shirt', 1, 0, 3, 'Habits, chaussures, sacs et accessoires'],
                        ['telephones', 'Téléphones et smartphones', 'smartphone', 2, 1, 2, 'Téléphones mobiles d occasion'],
                        ['electronique', 'Appareils électroniques', 'headphones', 3, 0, 2, 'Montres, écouteurs, enceintes, tablettes'],
                        ['bebe', 'Articles pour bébé', 'baby', 4, 0, 2, 'Vêtements, poussettes, jouets pour bébé'],
                        ['consommables', 'Produits consommables', 'package', 5, 1, 2, 'Produits non périssables, emballage scellé'],
                    ];

                    $values = [];

                    foreach ($categories as [$slug, $nom, $icone, $ordre, $moderation, $photosMin, $desc]) {
                        $values[] = [
                            'id' => Uuid::uuid4()->toString(),
                            'nom' => $nom,
                            'slug' => $slug,
                            'description' => $desc,
                            'icone' => $icone,
                            'ordre' => $ordre,
                            'moderation_prealable' => $moderation,
                            'photos_min' => $photosMin
                        ];
                    }

                    Client::insertMany("categories", $values);
                }
            },

            "create_attributs_categorie_table" => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS attributs_categorie (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            categorie_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                                COMMENT 'Categorie a laquelle appartient ce champ',
                            code VARCHAR(60) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                                COMMENT 'Code technique du champ (ex : taille, imei, date_peremption), unique par categorie',
                            libelle VARCHAR(100) NOT NULL
                                COMMENT 'Libelle affiche dans les formulaires et les fiches',
                            type ENUM('TEXTE','NOMBRE','LISTE','BOOLEEN','DATE') NOT NULL DEFAULT 'TEXTE'
                                COMMENT 'Type de donnee attendu pour la valeur',
                            options JSON NULL
                                COMMENT 'Valeurs possibles quand type = LISTE (tableau JSON)',
                            unite VARCHAR(20) NULL
                                COMMENT 'Unite eventuelle affichee apres la valeur (Go, mois...)',
                            obligatoire TINYINT(1) NOT NULL DEFAULT 0
                                COMMENT '1 = champ requis pour publier une annonce de cette categorie',
                            filtrable TINYINT(1) NOT NULL DEFAULT 0
                                COMMENT '1 = utilisable comme filtre dans la recherche',
                            public TINYINT(1) NOT NULL DEFAULT 1
                                COMMENT '0 = jamais affiche publiquement (ex : IMEI)',
                            sensible TINYINT(1) NOT NULL DEFAULT 0
                                COMMENT '1 = valeur chiffree au stockage',
                            regles JSON NULL
                                COMMENT 'Regles de validation (ex : {\"min\":0} ou {\"validite_min_jours\":30})',
                            ordre SMALLINT NOT NULL DEFAULT 0
                                COMMENT 'Position d affichage dans le formulaire',
                            cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                COMMENT 'Date de creation',
                            modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                                COMMENT 'Date de derniere modification',
                            PRIMARY KEY (id),
                            UNIQUE KEY uq_attributs_categorie_code (categorie_id, code),
                            KEY idx_attributs_categorie_ordre (categorie_id, ordre),
                            CONSTRAINT fk_attributs_categorie FOREIGN KEY (categorie_id)
                                REFERENCES categories (id) ON DELETE CASCADE ON UPDATE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                        COMMENT='Champs dynamiques propres a chaque categorie'";

                Client::query($sql);

                // [code, libelle, type, options, unite, obligatoire, filtrable, public, sensible, regles]
                $attributs = [
                    'vetements' => [
                        ['taille', 'Taille', 'LISTE', ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'Enfant', 'Pointure'], null, 1, 1, 1, 0, null],
                        ['marque', 'Marque', 'TEXTE', null, null, 0, 1, 1, 0, null],
                        ['couleur', 'Couleur', 'TEXTE', null, null, 1, 1, 1, 0, null],
                        ['matiere', 'Matière', 'TEXTE', null, null, 0, 0, 1, 0, null],
                        ['genre', 'Genre / âge', 'LISTE', ['Femme', 'Homme', 'Garçon', 'Fille', 'Mixte'], null, 1, 1, 1, 0, null],
                    ],
                    'telephones' => [
                        ['marque', 'Marque', 'TEXTE', null, null, 1, 1, 1, 0, null],
                        ['modele', 'Modèle', 'TEXTE', null, null, 1, 0, 1, 0, null],
                        ['stockage', 'Stockage', 'NOMBRE', null, 'Go', 1, 1, 1, 0, ['min' => 1]],
                        ['couleur', 'Couleur', 'TEXTE', null, null, 0, 0, 1, 0, null],
                        ['batterie', 'État de la batterie', 'NOMBRE', null, '%', 0, 0, 1, 0, ['min' => 0, 'max' => 100]],
                        ['ecran', 'État de l écran', 'LISTE', ['Parfait', 'Rayures légères', 'Fissuré'], null, 1, 0, 1, 0, null],
                        ['accessoires', 'Accessoires inclus', 'TEXTE', null, null, 0, 0, 1, 0, null],
                        ['debloque', 'Débloqué tout réseau', 'BOOLEEN', null, null, 1, 1, 1, 0, null],
                        ['compte_verrouille', 'Compte verrouillé (iCloud/Google)', 'BOOLEEN', null, null, 1, 0, 1, 0, null],
                        ['imei', 'Numéro IMEI', 'TEXTE', null, null, 1, 0, 0, 1, ['longueur' => 15]],
                    ],
                    'electronique' => [
                        ['marque', 'Marque', 'TEXTE', null, null, 1, 1, 1, 0, null],
                        ['modele', 'Modèle', 'TEXTE', null, null, 1, 0, 1, 0, null],
                        ['fonctionnement', 'État de fonctionnement', 'LISTE', ['Fonctionne parfaitement', 'Fonctionne avec défauts', 'Pour pièces'], null, 1, 1, 1, 0, null],
                        ['accessoires', 'Accessoires inclus', 'TEXTE', null, null, 0, 0, 1, 0, null],
                        ['facture', 'Facture / garantie disponible', 'BOOLEEN', null, null, 0, 1, 1, 0, null],
                        ['numero_serie', 'Numéro de série', 'TEXTE', null, null, 0, 0, 0, 1, null],
                    ],
                    'bebe' => [
                        ['tranche_age', 'Tranche d âge', 'LISTE', ['0-3 mois', '3-6 mois', '6-12 mois', '1-2 ans', '2-4 ans', '4 ans et +'], null, 1, 1, 1, 0, null],
                        ['marque', 'Marque', 'TEXTE', null, null, 0, 1, 1, 0, null],
                        ['nettoye', 'Nettoyage effectué', 'BOOLEEN', null, null, 1, 0, 1, 0, null],
                    ],
                    'consommables' => [
                        ['marque', 'Marque', 'TEXTE', null, null, 1, 1, 1, 0, null],
                        ['date_peremption', 'Date limite de consommation', 'DATE', null, null, 1, 0, 1, 0, ['validite_min_jours' => 30]],
                        ['emballage_scelle', 'Emballage d origine scellé', 'BOOLEEN', null, null, 1, 0, 1, 0, ['doit_etre_vrai' => true]],
                        ['quantite', 'Quantité / poids', 'TEXTE', null, null, 1, 0, 1, 0, null],
                    ],
                ];

                foreach ($attributs as $slug => $liste) {
                    $ids = [];
                    foreach (Client::all('SELECT slug, id FROM categories') as $row) {
                        $ids[$row['slug']] = $row['id'];
                    }

                    $exists = (int) Client::scalar(
                        'SELECT COUNT(*) FROM attributs_categorie WHERE categorie_id = ?',
                        [$ids[$slug]]
                    );
                    if ($exists > 0) continue;

                    foreach ($liste as $i => [$code, $libelle, $type, $options, $unite, $obl, $fil, $pub, $sens, $regles]) {
                        Client::insert('attributs_categorie', [
                            'id'           => Uuid::uuid4()->toString(),
                            'categorie_id' => $ids[$slug],
                            'code'         => $code,
                            'libelle'      => $libelle,
                            'type'         => $type,
                            'options'      => $options === null ? null : json_encode($options, JSON_UNESCAPED_UNICODE),
                            'unite'        => $unite,
                            'obligatoire'  => $obl,
                            'filtrable'    => $fil,
                            'public'       => $pub,
                            'sensible'     => $sens,
                            'regles'       => $regles === null ? null : json_encode($regles, JSON_UNESCAPED_UNICODE),
                            'ordre'        => $i + 1,
                        ]);
                    }
                }
            }
        ];
    }
}
