<?php

namespace Vinted\Migrations;

/**
 * Migrations de l'application : cle => callback. Pour en ajouter une nouvelle,
 * ajouter une entree a la fin du tableau. Ne jamais renommer/supprimer une cle
 * existante : elle sert d'identifiant dans la table `migrations`.
 */
class Migrations
{
    public static function all(): array
    {
        return array_merge(
            Core::run(),
            Utilisateur::run(),
            Auth::run(),
            Notification::run(),
            Catalogue::run(),
            Parametre::run(),
            Annonce::run(),
            Audit::run(),
            Portefeuille::run()
        );
    }
}
