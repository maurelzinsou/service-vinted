<?php

namespace Vinted\Migrations;

use Vinted\Core\Client;

class Notification
{
    public static function run(): array
    {
        return [
            'create_notifications_table' => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS notifications (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            titre VARCHAR(150) NOT NULL,
                            type ENUM('INFO','SUCCES','ALERTE','ERREUR') NOT NULL DEFAULT 'INFO',
                            content TEXT NULL,
                            read_at DATETIME NULL,
                            notified_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            PRIMARY KEY (id),
                            KEY idx_notif_user_read (utilisateur_id, read_at),
                            KEY idx_notif_date (notified_at),
                            CONSTRAINT fk_notification_utilisateur
                                FOREIGN KEY (utilisateur_id)
                                REFERENCES utilisateurs (id)
                                ON UPDATE CASCADE
                                ON DELETE CASCADE
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
                Client::query($sql);
            },
        ];
    }
}