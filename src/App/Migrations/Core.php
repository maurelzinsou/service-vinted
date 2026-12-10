<?php

namespace Vinted\Migrations;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;
use Vinted\Utils\Enum;

class Core
{
    public static function run(): array
    {
        return [
            'create_roles_table' => function (): void {
                $sql = "CREATE TABLE IF NOT EXISTS roles (
                            id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                            nom VARCHAR(100) NOT NULL,
                            PRIMARY KEY (id),
                            UNIQUE KEY uq_roles_nom (nom)
                    ) ENGINE=InnoDB";
                Client::query($sql);
                $roles = Client::scalar("SELECT COUNT(*) FROM roles");
                if ($roles === 0) {
                    $rows = [];
                    foreach (Enum::ROLES as $nom) {
                        $rows[] = [
                            'id'  => Uuid::uuid4()->toString(),
                            'nom' => $nom,
                        ];
                    }
                    if (!empty($rows)) {
                        Client::insertMany('roles', $rows);
                    }
                }
            }
        ];
    }
}
