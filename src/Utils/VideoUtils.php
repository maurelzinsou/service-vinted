<?php

namespace Vinted\Utils;

use finfo;
use getID3;
use InvalidArgumentException;

class VideoUtils
{
    /**
     * Analyse un fichier MP4 local via getID3 et valide sa signature, son poids,
     * sa durée et son format vertical (hauteur > largeur).
     *
     * @return array{
     *     mime: string,
     *     duree_secondes: int,
     *     poids: int,
     *     largeur: int,
     *     hauteur: int
     * }
     */
    public static function analyserEtValiderMp4(
        string $filePath,
        int $poidsMaxOctets,
        int $dureeMaxSecondes
    ): array {
        if (!is_file($filePath)) {
            throw new InvalidArgumentException('Fichier vidéo introuvable.', 422);
        }

        $poids = (int) filesize($filePath);
        if ($poids <= 0) {
            throw new InvalidArgumentException('Le fichier vidéo est vide.', 422);
        }

        if ($poids > $poidsMaxOctets) {
            throw new InvalidArgumentException(
                sprintf('Le poids réel de la vidéo dépasse la limite autorisée (%.1f Mo).', $poidsMaxOctets / 1_048_576),
                422
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($filePath);
        if ($mime !== 'video/mp4') {
            throw new InvalidArgumentException('Signature invalide : seul le format MP4 (video/mp4) est accepté.', 422);
        }

        $getID3 = new getID3();
        $info   = $getID3->analyze($filePath);

        if (!empty($info['error'])) {
            throw new InvalidArgumentException('Fichier MP4 corrompu ou illisible.', 422);
        }

        $fileFormat = (string) ($info['fileformat'] ?? '');
        if ($fileFormat !== 'mp4' && $fileFormat !== 'quicktime') {
            throw new InvalidArgumentException('Conteneur vidéo invalide : format MP4 requis.', 422);
        }

        $dureeFloat = (float) ($info['playtime_seconds'] ?? 0);
        if ($dureeFloat <= 0) {
            throw new InvalidArgumentException('Impossible de déterminer la durée de la vidéo.', 422);
        }

        $duree = (int) ceil($dureeFloat);
        if ($duree > $dureeMaxSecondes) {
            throw new InvalidArgumentException(
                "La durée de la vidéo ({$duree}s) dépasse le maximum autorisé ({$dureeMaxSecondes}s).",
                422
            );
        }

        $largeur = (int) ($info['video']['resolution_x'] ?? 0);
        $hauteur = (int) ($info['video']['resolution_y'] ?? 0);
        if ($largeur <= 0 || $hauteur <= 0) {
            throw new InvalidArgumentException('Impossible de déterminer les dimensions de la vidéo.', 422);
        }

        if ($hauteur <= $largeur) {
            throw new InvalidArgumentException(
                "Format vertical obligatoire : la hauteur ({$hauteur}px) doit être supérieure à la largeur ({$largeur}px).",
                422
            );
        }

        return [
            'mime'           => 'video/mp4',
            'duree_secondes' => $duree,
            'poids'          => $poids,
            'largeur'        => $largeur,
            'hauteur'        => $hauteur,
        ];
    }
}
