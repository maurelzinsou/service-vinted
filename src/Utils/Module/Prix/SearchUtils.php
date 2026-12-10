<?php

namespace Vinted\Utils\Module\Prix;

use Vinted\Core\Client;

class SearchUtils
{
    /**
     * Récupère les paramètres tarifaires (taux et minimum de commission) d'une catégorie.
     *
     * @return array<string, mixed>|null
     */
    public function findCategorieTarifById(string $categorieId): ?array
    {
        return Client::one(
            'SELECT id, commission_taux, commission_minimum, actif, supprime_le
             FROM categories
             WHERE id = :id
             LIMIT 1',
            [':id' => trim($categorieId)]
        );
    }
}
