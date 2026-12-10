<?php

namespace Vinted\Migrations;

use Vinted\Core\Client;

class Auth
{
    public static function run(): array
    {
        return [
            'create_auth_tokens_table' => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS auth_tokens(
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            utilisateur_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            refresh_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                            ip_address VARCHAR(45) NULL,
                            user_agent VARCHAR(1000) NULL,
                            expire_at TIMESTAMP NOT NULL,
                            refresh_expired_at TIMESTAMP NULL,
                            revoked BOOLEAN NOT NULL DEFAULT FALSE,
                            revoked_at TIMESTAMP NULL,
                            last_used_at TIMESTAMP NULL,
                            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (id),
                        UNIQUE KEY uq_auth_tokens_token (token),
                        UNIQUE KEY uq_auth_tokens_refresh_token (refresh_token),
                        KEY idx_auth_tokens_utilisateur_id (utilisateur_id),
                        KEY idx_auth_tokens_expire_at (expire_at),
                        KEY idx_auth_tokens_revoked (revoked),
                        KEY idx_auth_tokens_valid (utilisateur_id, revoked, expire_at),
                        CONSTRAINT fk_auth_tokens_utilisateur
                            FOREIGN KEY (utilisateur_id)
                            REFERENCES utilisateurs (id)
                            ON UPDATE CASCADE
                            ON DELETE CASCADE
                    ) ENGINE=InnoDB;";
                Client::query($sql);
            },
        ];
    }
}