<?php

namespace Vinted\Utils\Module\Parametre;

use Vinted\Core\Client;

class ActionUtils
{
    /**
     * Exécute une opération atomique de mise à jour de paramètres dans une transaction.
     */
    public function transaction(callable $callback): mixed
    {
        return Client::transaction($callback);
    }

    /**
     * Met à jour la valeur et le modificateur d'un paramètre identifié par sa clé.
     */
    public function updateValeur(string $cle, string $valeur, ?string $modifiePar): int
    {
        return Client::update(
            'parametres',
            [
                'valeur'      => $valeur,
                'modifie_par' => $modifiePar,
            ],
            'cle = :cle',
            ['cle' => trim($cle)]
        );
    }
}
