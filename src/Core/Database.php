<?php
namespace Vinted\Core;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * Couche d'accès à la base de données.
 *
 * Porte l'état PDO et toutes les opérations SQL (lecture, écriture, transactions).
 * Cette classe ne connaît ni S3 ni les appels HTTP : elle est volontairement
 * cantonnée au stockage relationnel.
 *
 * @package Card\Core
 */
class Database
{
    /** Connexion PDO partagée (initialisée au premier appel). */
    private static ?PDO $pdo = null;

    // =====================================================================
    //  CONNEXION
    // =====================================================================

    /**
     * Retourne la connexion PDO partagée, en l'initialisant si nécessaire.
     */
    public static function pdo(): PDO
    {
        if (is_null(self::$pdo)) {
            self::$pdo = self::connect();
        }
        return self::$pdo;
    }

    /**
     * Ouvre la connexion PDO avec les constantes de configuration.
     * Applique le fuseau horaire une seule fois ici, pas à chaque appel.
     */
    private static function connect(): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            DATABASE_HOST,
            DATABASE_PORT ?: '3306',
            DATABASE_NAME
        );

        try {
            $pdo = new PDO($dsn, DATABASE_USERNAME, DATABASE_PASSWORD, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => true,
            ]);

            // Fuseau appliqué une seule fois à la connexion.
            $pdo->exec('SET time_zone = ' . $pdo->quote(TIMEZONE));
            return $pdo;
        } catch (PDOException $e) {
            throw new RuntimeException('Connexion à la base de données impossible.', 0, $e);
        }
    }

    // =====================================================================
    //  LECTURE
    // =====================================================================

    /**
     * Prépare et exécute une requête paramétrée.
     *
     * @param string $sql    Requête SQL avec marqueurs nommés (:name) ou positionnels (?).
     * @param array  $params Paramètres à lier.
     */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    /**
     * Exécute une requête et retourne toutes les lignes.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Exécute une requête et retourne la première ligne, ou null si aucune.
     *
     * @return array<string, mixed>|null
     */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Exécute une requête et retourne la première colonne de la première ligne.
     */
    public static function scalar(string $sql, array $params = []): mixed
    {
        $value = self::query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /**
     * Indique si une requête retourne au moins une ligne.
     */
    public static function exists(string $sql, array $params = []): bool
    {
        return (bool) self::query($sql, $params)->fetchColumn();
    }

    /**
     * Retourne l'ID auto-généré par la dernière insertion.
     */
    public static function lastInsertId(): string
    {
        return self::pdo()->lastInsertId();
    }

    // =====================================================================
    //  INSERTION
    // =====================================================================

    /**
     * Insère une ligne dans une table.
     *
     * @param string               $table Nom de la table.
     * @param array<string, mixed> $data  Colonnes => valeurs.
     * @return string                     ID auto-généré (chaîne vide si pas d'AUTO_INCREMENT).
     */
    public static function insert(string $table, array $data): string
    {
        if (empty($data)) {
            throw new RuntimeException('insert() : aucune donnée fournie.');
        }

        $columns      = array_keys($data);
        $placeholders = array_map(static fn($c) => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::quoteIdentifier($table),
            implode(', ', array_map([self::class, 'quoteIdentifier'], $columns)),
            implode(', ', $placeholders)
        );

        self::query($sql, $data);

        return self::lastInsertId();
    }

    /**
     * Insère plusieurs lignes d'un coup (INSERT multiple).
     *
     * @param string                          $table Nom de la table.
     * @param array<int, array<string, mixed>> $rows  Liste de lignes (mêmes colonnes).
     * @return int                            Nombre de lignes insérées.
     */
    public static function insertMany(string $table, array $rows): int
    {
        if (empty($rows)) {
            return 0;
        }

        $columns = array_keys($rows[0]);
        $colSql  = implode(', ', array_map([self::class, 'quoteIdentifier'], $columns));

        $valuesSql = [];
        $params    = [];

        foreach ($rows as $i => $row) {
            $placeholders = [];
            foreach ($columns as $col) {
                $key            = ':' . $col . '_' . $i;
                $placeholders[] = $key;
                $params[$key]   = $row[$col] ?? null;
            }
            $valuesSql[] = '(' . implode(', ', $placeholders) . ')';
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            self::quoteIdentifier($table),
            $colSql,
            implode(', ', $valuesSql)
        );

        return self::query($sql, $params)->rowCount();
    }

    /**
     * Insère une ligne si elle n'existe pas déjà (selon une colonne unique).
     * Retourne l'ID existant ou nouvellement créé.
     */
    public static function insertIfNotExists(string $table, array $data, string $uniqueCol, string $pk = 'id'): string
    {
        if (!array_key_exists($uniqueCol, $data)) {
            throw new RuntimeException("insertIfNotExists() : la colonne '$uniqueCol' est absente des données.");
        }

        $existing = self::scalar(
            sprintf(
                'SELECT %s FROM %s WHERE %s = ? LIMIT 1',
                self::quoteIdentifier($pk),
                self::quoteIdentifier($table),
                self::quoteIdentifier($uniqueCol)
            ),
            [$data[$uniqueCol]]
        );

        if ($existing !== null) {
            return (string) $existing;
        }

        return self::insert($table, $data);
    }

    // =====================================================================
    //  MISE À JOUR
    // =====================================================================

    /**
     * Met à jour les lignes correspondant à une condition.
     *
     * @return int Nombre de lignes affectées.
     */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if (empty($data)) {
            return 0;
        }

        $set = [];
        foreach (array_keys($data) as $col) {
            $set[] = self::quoteIdentifier($col) . ' = :set_' . $col;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            self::quoteIdentifier($table),
            implode(', ', $set),
            $where
        );

        $params = [];
        foreach ($data as $k => $v) {
            $params['set_' . $k] = $v;
        }
        foreach ($whereParams as $k => $v) {
            $params[$k] = $v;
        }

        return self::query($sql, $params)->rowCount();
    }

    /**
     * Met à jour une ligne par sa clé primaire.
     */
    public static function updateById(string $table, int|string $id, array $data, string $pk = 'id'): int
    {
        return self::update($table, $data, self::quoteIdentifier($pk) . ' = :__pk', ['__pk' => $id]);
    }

    /**
     * Incrémente (ou décrémente) une colonne numérique de manière atomique.
     */
    public static function increment(
        string $table,
        string $column,
        int|float $amount,
        string $where,
        array $params = []
    ): int {
        $sql = sprintf(
            'UPDATE %s SET %s = %s + :__amount WHERE %s',
            self::quoteIdentifier($table),
            self::quoteIdentifier($column),
            self::quoteIdentifier($column),
            $where
        );

        $params['__amount'] = $amount;

        return self::query($sql, $params)->rowCount();
    }

    // =====================================================================
    //  SUPPRESSION
    // =====================================================================

    /**
     * Supprime les lignes correspondant à une condition.
     */
    public static function delete(string $table, string $where, array $params = []): int
    {
        $sql = sprintf(
            'DELETE FROM %s WHERE %s',
            self::quoteIdentifier($table),
            $where
        );

        return self::query($sql, $params)->rowCount();
    }

    /**
     * Supprime une ligne par sa clé primaire.
     */
    public static function deleteById(string $table, int|string $id, string $pk = 'id'): int
    {
        return self::delete($table, self::quoteIdentifier($pk) . ' = :__pk', ['__pk' => $id]);
    }

    // =====================================================================
    //  UPSERT
    // =====================================================================

    /**
     * Insère ou met à jour une ligne selon la clé primaire (MySQL).
     *
     * @return int 1 = insert, 2 = update, 0 = inchangé.
     */
    public static function upsert(string $table, array $data): int
    {
        if (empty($data)) {
            throw new RuntimeException('upsert() : aucune donnée fournie.');
        }

        $columns      = array_keys($data);
        $placeholders = array_map(static fn($c) => ':' . $c, $columns);
        $updates      = [];
        foreach ($columns as $col) {
            $updates[] = self::quoteIdentifier($col) . ' = VALUES(' . self::quoteIdentifier($col) . ')';
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
            self::quoteIdentifier($table),
            implode(', ', array_map([self::class, 'quoteIdentifier'], $columns)),
            implode(', ', $placeholders),
            implode(', ', $updates)
        );

        return self::query($sql, $data)->rowCount();
    }

    // =====================================================================
    //  TRANSACTIONS
    // =====================================================================

    /**
     * Exécute une closure dans une transaction.
     * Rollback automatique en cas d'exception, commit sinon.
     *
     * @template T
     * @param  callable():T $callback
     * @return T
     */
    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $callback();
        }

        $pdo->beginTransaction();

        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // =====================================================================
    //  HELPERS INTERNES
    // =====================================================================

    /**
     * Échappe un identifiant SQL (nom de table ou de colonne).
     */
    private static function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new RuntimeException("Identifiant SQL invalide : '$identifier'.");
        }
        return '`' . $identifier . '`';
    }
}