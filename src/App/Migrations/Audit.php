<?php
namespace Vinted\Migrations;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

class Audit
{
    public static function run(): array
    {
        return [
            "create_audits_table" => function (): void {
                $sql = "
                    CREATE TABLE IF NOT EXISTS audits (
                        id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                        utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
                        action VARCHAR(250) NOT NULL,
                        detail json NULL,
                        type enum('CREATION', 'UPDATE', 'DELETE', 'NORMAL', 'ALERTE', 'PARAMETRES') DEFAULT 'NORMAL',
                        ip_adress VARCHAR(50) NULL,
                        user_agent VARCHAR(100) NULL,
                        date_ajout TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        KEY idx_audits_utilisateur_id (utilisateur_id),
                        CONSTRAINT fk_audits_utilisateur
                            FOREIGN KEY (utilisateur_id)
                            REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE
                            ON DELETE CASCADE
                    ) ENGINE=InnoDB;
                ";

                Client::query($sql);
                $count = (int)Client::scalar("SELECT COUNT(*) FROM audits");
                if ($count === 0) {
                    Client::insert("audits", [
                        'id' => Uuid::uuid4()->toString(),
                        'action' => 'construction de la base de données'
                    ]);
                }

            }
        ];
    }
}