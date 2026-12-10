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
                        type ENUM('ENTIER','DECIMAL','TEXTE','BOOLEEN') NOT NULL DEFAULT 'TEXTE'
                            COMMENT 'Type de la valeur, pour la conversion cote PHP',
                        description VARCHAR(255) NULL
                            COMMENT 'Explication du role du parametre pour les administrateurs',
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
                        ['commission_taux_global', '8', 'DECIMAL', 'Taux de commission global en % (valeur de depart a valider)'],
                        ['commission_minimum_global', '100', 'ENTIER', 'Commission minimum en FCFA par transaction'],
                        ['annonce_duree_jours', '60', 'ENTIER', 'Duree de vie d une annonce avant expiration automatique'],
                        ['annonce_photos_max', '8', 'ENTIER', 'Nombre maximum de photos par annonce'],
                        ['video_par_annonce_max', '1', 'ENTIER', 'Nombre maximum de videos par annonce'],
                        ['video_duree_max_secondes', '60', 'ENTIER', 'Duree maximale d une video courte en secondes'],
                        ['video_poids_max_mo', '30', 'ENTIER', 'Poids maximal d une video en Mo'],
                        ['video_lecture_auto', '0', 'BOOLEEN', '1 = lecture automatique (deconseille : budget data limite)'],
                    ];

                    foreach ($parametres as $p) {
                        Client::insert("parametres", [
                            'cle' => $p[0],
                            'valeur' => $p[1],
                            'type' => $p[2],
                            'description' => $p[3]
                        ]);
                    }
                }
            }
        ];
    }
}
