<?php

declare(strict_types=1);

/**
 * Point d'entrée unique des tâches planifiées de BeninVinted.
 *
 * CRONTAB : une seule ligne, appelée CHAQUE MINUTE.
 *   * * * * * php /chemin/vers/cron.php >> /chemin/vers/logs/cron.log 2>&1
 *
 * TEST MANUEL :
 *   php cron.php --liste             affiche le planning de toutes les tâches
 *   php cron.php --tache=nom         force UNE tâche maintenant (ex : annonces:expirer)
 */

use Vinted\Core\Planificateur;
use Vinted\App\Cron\{
    ExpirerAnnonces,
    NettoyerVideosOrphelines,
    PurgerMedias,
    PurgerBrouillons,
    PurgerNotifications
};

// Jamais exécutable depuis le web.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/src/autoload.php';
date_default_timezone_set("Africa/Porto-Novo");

/*
 * PLANNING DES TÂCHES
 * -------------------
 * Chaque tâche a un 'nom' unique et un callback 'tache'. Le callback peut renvoyer
 * un court texte de résumé (ex : "12 annonces expirées"), affiché dans le journal.
 * Si le callback lève une exception, elle est journalisée et les autres tâches continuent.
 *
 * Deux modes de déclenchement, un seul par tâche :
 *
 *   'chaque'   => 60            par temps écoulé : toutes les 60 minutes
 *   'decalage' => 15            (facultatif, avec 'chaque') décale de 15 min : 00:15, 01:15...
 *                                utile pour ne pas lancer toutes les tâches à la même minute
 *
 *   'a'        => '03:30'       à heure fixe : chaque jour à 03:30
 *   'a'        => ['06:00', '18:00']   plusieurs heures possibles
 *   'jours'    => [1, 4]        (facultatif, avec 'a') jours ISO : 1 = lundi ... 7 = dimanche
 *
 *   'actif'    => false         (facultatif) désactive la tâche sans la supprimer
 */
$taches = [
    [
        'nom' => 'test:cron',
        'chaque' => 60,
        'tache' => function () {
            echo 'Nouveaute dans la jungle';
        }
    ]

    // // --- Par temps écoulé ---------------------------------------------------
    // [
    //     'nom'    => 'annonces:expirer',            // PUBLIEE / EN_PAUSE échues -> EXPIREE
    //     'chaque' => 60,
    //     'tache'  => fn () => (new ExpirerAnnonces())->run(),
    // ],
    // [
    //     'nom'      => 'videos:nettoyer',           // envois vidéo abandonnés (> 2 h)
    //     'chaque'   => 60,
    //     'decalage' => 15,
    //     'tache'    => fn () => (new NettoyerVideosOrphelines())->run(),
    // ],

    // // --- À heure fixe -------------------------------------------------------
    // [
    //     'nom'   => 'medias:purger',                // fichiers R2 des annonces supprimées / vidéos refusées (> 30 j)
    //     'a'     => '03:00',
    //     'tache' => fn () => (new PurgerMedias())->run(),
    // ],
    // [
    //     'nom'   => 'brouillons:purger',            // brouillons inactifs depuis > 90 j
    //     'a'     => '03:30',
    //     'tache' => fn () => (new PurgerBrouillons())->run(),
    // ],
    // [
    //     'nom'   => 'notifications:purger',         // anciennes notifications
    //     'a'     => '04:00',
    //     'tache' => fn () => (new PurgerNotifications())->run(),
    // ],
];
Planificateur::lancer($taches, array_slice($argv, 1));
exit;
