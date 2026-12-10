<?php

namespace Vinted\Utils\Module\Categories;

use Ramsey\Uuid\Uuid;
use Vinted\Core\Client;

class ActionUtils
{
    /**
     * Insère une nouvelle catégorie et retourne son UUID.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('categories', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * Met à jour une catégorie par son UUID.
     *
     * @param array<string, mixed> $data
     */
    public function updateById(string $id, array $data): int
    {
        return Client::updateById('categories', $id, $data);
    }

    /**
     * Active ou désactive une catégorie.
     */
    public function updateStatus(string $id, bool $actif): int
    {
        return Client::updateById('categories', $id, ['actif' => $actif ? 1 : 0]);
    }

    /**
     * Applique l'ordre d'affichage sur la liste d'identifiants dans une transaction.
     *
     * @param string[] $ids
     */
    public function reorder(array $ids): void
    {
        Client::transaction(function () use ($ids): void {
            foreach (array_values($ids) as $index => $id) {
                Client::updateById('categories', $id, ['ordre' => $index + 1]);
            }
        });
    }

    /**
     * Suppression logique d'une catégorie (`supprime_le = NOW()`, `actif = 0`).
     */
    public function softDelete(string $id): int
    {
        return Client::query(
            'UPDATE categories
             SET supprime_le = NOW(),
                 actif = 0
             WHERE id = :id
               AND supprime_le IS NULL',
            [':id' => trim($id)]
        )->rowCount();
    }

    /**
     * Insère un attribut de catégorie et retourne son UUID.
     *
     * @param array<string, mixed> $data
     */
    public function createAttribut(array $data): string
    {
        $id = $data['id'] ?? Uuid::uuid4()->toString();

        Client::insert('attributs_categorie', array_merge($data, ['id' => $id]));

        return $id;
    }

    /**
     * Met à jour un attribut de catégorie par son UUID.
     *
     * @param array<string, mixed> $data
     */
    public function updateAttributById(string $id, array $data): int
    {
        return Client::updateById('attributs_categorie', $id, $data);
    }

    /**
     * Réorganise l'ordre des attributs d'une catégorie dans une transaction.
     *
     * @param string[] $ids
     */
    public function reorderAttributs(string $categorieId, array $ids): void
    {
        Client::transaction(function () use ($categorieId, $ids): void {
            foreach (array_values($ids) as $index => $id) {
                Client::update(
                    'attributs_categorie',
                    ['ordre' => $index + 1],
                    'id = :id AND categorie_id = :categorie_id',
                    ['id' => $id, 'categorie_id' => $categorieId]
                );
            }
        });
    }

    /**
     * Supprime physiquement un attribut de catégorie par son UUID.
     */
    public function deleteAttributById(string $id): int
    {
        return Client::deleteById('attributs_categorie', $id);
    }
}
