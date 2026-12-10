<?php

namespace Vinted\Migrations;

use PDO;
use Vinted\Core\Client;

class Migrator
{
    public static function run(): void
    {
        Client::query('CREATE TABLE IF NOT EXISTS migrations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(250) NOT NULL UNIQUE,
            run_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )');

        // FETCH_COLUMN : une liste simple de noms, et non des lignes associatives
        $dejaExecutees = array_flip(
            Client::query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN)
        );

        foreach (Migrations::all() as $name => $migrate) {
            if (isset($dejaExecutees[$name])) {
                continue;
            }
            $migrate();
            Client::query('INSERT IGNORE INTO migrations (migration) VALUES (?)', [$name]);
        }
    }

    public static function drop(): void
    {
        $tables = Client::query(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchAll(PDO::FETCH_COLUMN);

        Client::query('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($tables as $table) {
                $quotedTable = '`' . str_replace('`', '``', $table) . '`';
                Client::query('DROP TABLE IF EXISTS ' . $quotedTable);
            }
        } finally {
            Client::query('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
