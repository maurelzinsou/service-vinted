<?php

namespace Vinted\Migrations;

use Vinted\Core\Client;

class Parametre
{
    public static function run(): array
    {
        return [
            "create_parametres_table" => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS parametres (
                        cle VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
                            COMMENT 'Cle unique du parametre',
                        valeur VARCHAR(500) NOT NULL
                            COMMENT 'Valeur du parametre (convertie par le code selon le type)',
                        type VARCHAR(200) NOT NULL
                            COMMENT 'Catégorie de ce paramêtre pour regroupement',
                        description VARCHAR(255) NULL
                            COMMENT 'Explication du role du parametre pour les administrateurs',
                        public TINYINT(1) NOT NULL DEFAULT 0
                            COMMENT '1 = peut etre expose au frontend (limites de saisie), 0 = reserve au serveur',
                        modifie_par CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL
                            COMMENT 'Administrateur ayant fait la derniere modification',
                        modifie_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                            COMMENT 'Date de derniere modification',
                        PRIMARY KEY (cle),
                        KEY idx_parametres_modifie_par (modifie_par),
                        CONSTRAINT fk_parametres_modifie_par FOREIGN KEY (modifie_par)
                            REFERENCES utilisateurs (id) ON DELETE SET NULL ON UPDATE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    COMMENT='Parametres configurables (commission, delais, limites)'";
                Client::query($sql);

                $count = (int)Client::scalar("SELECT COUNT(*) FROM parametres");
                if ($count === 0) {
                    $parametres = [
                        // --- COMMISSION : commission et prix ---
                        [
                            'commission_taux_global',
                            '8',
                            'COMMISSION',
                            0,
                            'Taux de commission global en % (valeur de depart a valider), utilise si la categorie n a pas de taux propre'
                        ],
                        [
                            'commission_minimum_global',
                            '100',
                            'COMMISSION',
                            0,
                            'Commission minimum en FCFA par transaction'
                        ],
                        [
                            'prix_arrondi_multiple',
                            '5',
                            'COMMISSION',
                            0,
                            'La commission est arrondie au multiple superieur de cette valeur (en FCFA)'
                        ],
                        [
                            'prix_vendeur_min',
                            '500',
                            'COMMISSION',
                            1,
                            'Prix minimum qu un vendeur peut fixer pour un article (FCFA)'
                        ],
                        [
                            'prix_vendeur_max',
                            '5000000',
                            'COMMISSION',
                            1,
                            'Prix maximum qu un vendeur peut fixer pour un article (FCFA)'
                        ],

                        // --- ANNONCE ---
                        [
                            'annonce_duree_jours',
                            '60',
                            'ANNONCE',
                            0,
                            'Duree de vie d une annonce avant expiration automatique (jours)'
                        ],
                        [
                            'annonce_photos_max',
                            '8',
                            'ANNONCE',
                            1,
                            'Nombre maximum de photos par annonce (plafond global, une categorie ne peut pas le depasser)'
                        ],

                        // --- VIDEO : videos courtes ---
                        [
                            'video_par_annonce_max',
                            '1',
                            'VIDEO',
                            1,
                            'Nombre maximum de videos par annonce (0 = videos desactivees)'
                        ],
                        [
                            'video_duree_max_secondes',
                            '60',
                            'VIDEO',
                            1,
                            'Duree maximale d une video courte en secondes'
                        ],
                        [
                            'video_poids_max_mo',
                            '30',
                            'VIDEO',
                            1,
                            'Poids maximal d une video en Mo'
                        ],
                        [
                            'video_lecture_auto',
                            '0',
                            'VIDEO',
                            1,
                            '1 = lecture automatique, 0 = non (deconseille : budget data limite)'
                        ],

                        // --- DELAI : utilises par les modules commande et litige ---
                        [
                            'commande_delai_reponse_vendeur_heures',
                            '48',
                            'DELAI',
                            0,
                            'Delai laisse au vendeur pour repondre a une commande avant annulation automatique et remboursement (heures)'
                        ],
                        [
                            'commande_delai_confirmation_heures',
                            '72',
                            'DELAI',
                            0,
                            'Delai de confirmation de reception par l acheteur avant liberation automatique des fonds (heures)'
                        ],
                        [
                            'litige_delai_ouverture_heures',
                            '48',
                            'DELAI',
                            0,
                            'Delai pendant lequel l acheteur peut ouvrir un litige apres reception (heures)'
                        ],
                    ];


                    foreach ($parametres as $p) {
                        Client::insert("parametres", [
                            'cle' => $p[0],
                            'valeur' => $p[1],
                            'type' => $p[2],
                            'public' => $p[3],
                            'description' => $p[4]
                        ]);
                    }
                }
            }
        ];
    }
}
