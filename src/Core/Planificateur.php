<?php

namespace Vinted\Core;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Exécute les tâches dont l'horaire correspond à la minute courante.
 *
 * Fonctionnement SANS ÉTAT : rien n'est stocké. cron.php est appelé chaque minute et
 * le planificateur regarde simplement si la minute actuelle correspond au planning
 * de chaque tâche.
 *
 * Conséquences à connaître :
 *  - une minute manquée (serveur éteint, cron en panne) n'est PAS rattrapée ;
 *  - 'chaque' compte les minutes depuis le 1er janvier 1970 à l'heure locale :
 *    60 donne toujours l'heure pile, 1440 minuit ; un intervalle qui ne divise
 *    pas 1440 (ex : 45) reste régulier mais ne retombe pas aux mêmes heures chaque jour ;
 *  - chaque tâche a son propre verrou : si elle tourne encore à la minute suivante,
 *    ce passage est ignoré pour elle seule, les autres tâches ne sont pas bloquées.
 */
final class Planificateur
{
    private const JOURS = [1 => 'lun', 2 => 'mar', 3 => 'mer', 4 => 'jeu', 5 => 'ven', 6 => 'sam', 7 => 'dim'];

    /** @return int 0 = tout va bien, 1 = au moins une tâche en échec, 2 = erreur de configuration ou d'appel */
    public static function lancer(array $taches, array $args = []): int
    {
        try {
            self::verifier($taches);
        } catch (InvalidArgumentException $e) {
            self::journal('ERREUR', 'Configuration invalide : ' . $e->getMessage());
            return 2;
        }

        $force = null;
        $liste = false;
        foreach ($args as $arg) {
            if ($arg === '--liste') {
                $liste = true;
            } elseif (str_starts_with($arg, '--tache=')) {
                $force = substr($arg, 8);
            }
        }

        if ($liste) {
            self::afficherListe($taches);
            return 0;
        }

        // Une seule lecture de l'heure : toutes les tâches sont jugées sur la même minute.
        $maintenant = new DateTimeImmutable('now');
        $executees  = 0;
        $echecs     = 0;

        foreach ($taches as $t) {
            if ($force !== null) {
                if ($t['nom'] !== $force) {
                    continue;
                }
            } elseif (($t['actif'] ?? true) === false || !self::estDue($t, $maintenant)) {
                continue;
            }

            $executees++;
            if (!self::executer($t)) {
                $echecs++;
            }
        }

        if ($force !== null && $executees === 0) {
            self::journal('ERREUR', "Tâche inconnue : $force");
            return 2;
        }

        // Aucune tâche due : on reste silencieux (le script passe chaque minute).
        return $echecs > 0 ? 1 : 0;
    }

    // ------------------------------------------------------------------ échéance

    private static function estDue(array $t, DateTimeImmutable $maintenant): bool
    {
        if (isset($t['chaque'])) {
            $minute = intdiv($maintenant->getTimestamp() + $maintenant->getOffset(), 60);
            $reste  = (($minute - ($t['decalage'] ?? 0)) % $t['chaque'] + $t['chaque']) % $t['chaque'];
            return $reste === 0;
        }

        $jours = $t['jours'] ?? array_keys(self::JOURS);
        return in_array((int) $maintenant->format('N'), $jours, true)
            && in_array($maintenant->format('H:i'), (array) $t['a'], true);
    }

    // ------------------------------------------------------------------ exécution

    /** @return bool false seulement si la tâche a échoué */
    private static function executer(array $t): bool
    {
        $verrou = fopen(sys_get_temp_dir() . '/beninvinted-cron-' . md5($t['nom']) . '.lock', 'c');
        if ($verrou === false || !flock($verrou, LOCK_EX | LOCK_NB)) {
            if ($verrou !== false) {
                fclose($verrou);
            }
            self::journal('IGNOREE', $t['nom'] . ' : l\'exécution précédente est encore en cours');
            return true;
        }

        $chrono = microtime(true);
        try {
            $resultat = ($t['tache'])();
            $ok       = true;
            $message  = is_scalar($resultat) ? (string) $resultat : 'terminée';
        } catch (\Throwable $e) {
            $ok      = false;
            $message = get_class($e) . ' : ' . $e->getMessage();
        }
        $dureeMs = (int) round((microtime(true) - $chrono) * 1000);

        flock($verrou, LOCK_UN);
        fclose($verrou);

        self::journal($ok ? 'OK' : 'ECHEC', "{$t['nom']} ({$dureeMs} ms) : $message");
        return $ok;
    }

    // ------------------------------------------------------------------ affichage

    private static function afficherListe(array $taches): void
    {
        printf("%-26s %s\n", 'TÂCHE', 'PLANNING');
        foreach ($taches as $t) {
            $planning = isset($t['chaque'])
                ? 'toutes les ' . $t['chaque'] . ' min' . (isset($t['decalage']) ? ' (décalage ' . $t['decalage'] . ' min)' : '')
                : self::decrireJours($t['jours'] ?? array_keys(self::JOURS)) . ' à ' . implode(', ', (array) $t['a']);

            printf("%-26s %s%s\n", $t['nom'], $planning, ($t['actif'] ?? true) === false ? '  [désactivée]' : '');
        }
    }

    private static function decrireJours(array $jours): string
    {
        return count($jours) === 7
            ? 'chaque jour'
            : implode(',', array_map(fn ($j) => self::JOURS[$j], $jours));
    }

    private static function journal(string $niveau, string $message): void
    {
        fwrite(STDOUT, sprintf("[%s] %-8s %s\n", date('Y-m-d H:i:s'), $niveau, $message));
    }

    // ------------------------------------------------------------------ validation

    private static function verifier(array $taches): void
    {
        $noms = [];
        foreach ($taches as $i => $t) {
            $nom = $t['nom'] ?? null;
            if (!is_string($nom) || $nom === '') {
                throw new InvalidArgumentException("tâche #$i sans 'nom'");
            }
            if (isset($noms[$nom])) {
                throw new InvalidArgumentException("nom en double : $nom");
            }
            $noms[$nom] = true;

            if (!isset($t['tache']) || !is_callable($t['tache'])) {
                throw new InvalidArgumentException("$nom : 'tache' doit être un callback");
            }

            $aChaque = isset($t['chaque']);
            $aHeure  = isset($t['a']);
            if ($aChaque === $aHeure) {
                throw new InvalidArgumentException("$nom : définir exactement un de 'chaque' ou 'a'");
            }

            if ($aChaque) {
                if (!is_int($t['chaque']) || $t['chaque'] < 1) {
                    throw new InvalidArgumentException("$nom : 'chaque' doit être un entier de minutes >= 1");
                }
                if (isset($t['decalage']) && (!is_int($t['decalage']) || $t['decalage'] < 0 || $t['decalage'] >= $t['chaque'])) {
                    throw new InvalidArgumentException("$nom : 'decalage' doit être un entier entre 0 et 'chaque' - 1");
                }
                if (isset($t['jours'])) {
                    throw new InvalidArgumentException("$nom : 'jours' s'utilise avec 'a' uniquement");
                }
            } else {
                foreach ((array) $t['a'] as $heure) {
                    if (!is_string($heure) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $heure)) {
                        throw new InvalidArgumentException("$nom : 'a' attend des heures au format HH:MM");
                    }
                }
                foreach ((array) ($t['jours'] ?? []) as $jour) {
                    if (!is_int($jour) || $jour < 1 || $jour > 7) {
                        throw new InvalidArgumentException("$nom : 'jours' attend des entiers de 1 à 7");
                    }
                }
                if (isset($t['decalage'])) {
                    throw new InvalidArgumentException("$nom : 'decalage' s'utilise avec 'chaque' uniquement");
                }
            }
        }
    }
}