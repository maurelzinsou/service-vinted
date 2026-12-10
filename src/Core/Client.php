<?php

namespace Vinted\Core;

use PDO;
use PDOStatement;
use Aws\S3\S3Client;

/**
 * Client principal de l'application.
 *
 * Façade d'accès aux ressources partagées :
 *  - Base de données  -> {@see Database}
 *  - Stockage objet   -> S3 (Cloudflare R2)
 *
 * Les méthodes DB sont conservées en délégation pour ne pas casser
 * le code existant (`Client::query(...)`, `Client::all(...)`, etc.).
 *
 * @package Vinted\Core
 */
class Client
{
    /** Client S3 partagé (initialisé au premier appel). */
    private static ?S3Client $storage = null;

    // =====================================================================
    //  BASE DE DONNÉES  (délégation vers Database)
    // =====================================================================

    public static function db(): PDO
    {
        return Database::pdo();
    }

    public static function query(string $sql, array $params = []): PDOStatement
    {
        return Database::query($sql, $params);
    }

    public static function all(string $sql, array $params = []): array
    {
        return Database::all($sql, $params);
    }

    public static function one(string $sql, array $params = []): ?array
    {
        return Database::one($sql, $params);
    }

    public static function scalar(string $sql, array $params = []): mixed
    {
        return Database::scalar($sql, $params);
    }

    public static function exists(string $sql, array $params = []): bool
    {
        return Database::exists($sql, $params);
    }

    public static function lastInsertId(): string
    {
        return Database::lastInsertId();
    }

    public static function transaction(callable $callback): mixed
    {
        return Database::transaction($callback);
    }

    // --- Nouvelles opérations (délégation) ---

    public static function insert(string $table, array $data): string
    {
        return Database::insert($table, $data);
    }

    public static function insertMany(string $table, array $rows): int
    {
        return Database::insertMany($table, $rows);
    }

    public static function insertIfNotExists(string $table, array $data, string $uniqueCol, string $pk = 'id'): string
    {
        return Database::insertIfNotExists($table, $data, $uniqueCol, $pk);
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        return Database::update($table, $data, $where, $whereParams);
    }

    public static function updateById(string $table, int|string $id, array $data, string $pk = 'id'): int
    {
        return Database::updateById($table, $id, $data, $pk);
    }

    public static function increment(
        string $table,
        string $column,
        int|float $amount,
        string $where,
        array $params = []
    ): int {
        return Database::increment($table, $column, $amount, $where, $params);
    }

    public static function delete(string $table, string $where, array $params = []): int
    {
        return Database::delete($table, $where, $params);
    }

    public static function deleteById(string $table, int|string $id, string $pk = 'id'): int
    {
        return Database::deleteById($table, $id, $pk);
    }

    public static function upsert(string $table, array $data): int
    {
        return Database::upsert($table, $data);
    }

    // =====================================================================
    //  STOCKAGE OBJET (Cloudflare R2 / S3)
    // =====================================================================

    public static function storage(): S3Client
    {
        if (is_null(self::$storage)) {
            self::$storage = self::connectStorage();
        }
        return self::$storage;
    }

    private static function connectStorage(): S3Client
    {
        return new S3Client([
            'region'      => 'auto',
            'version'     => 'latest',
            'endpoint'    => STORAGE_ENDPOINT,
            'credentials' => [
                'key'    => STORAGE_ACCESS,
                'secret' => STORAGE_SECRET,
            ],
        ]);
    }
}