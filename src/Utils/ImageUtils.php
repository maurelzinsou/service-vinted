<?php

namespace Vinted\Utils;

use finfo;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use InvalidArgumentException;
use Throwable;

class ImageUtils
{
    private const MIMES_AUTORISES = ['image/jpeg', 'image/png', 'image/webp'];
    private const POIDS_MAX_OCTETS = 10_485_760; // 10 Mo
    private const MIN_DIMENSION = 200;
    private const MAX_DIMENSION = 6000;
    private const DETAIL_MAX_SIDE = 1200;
    private const MINIATURE_MAX_SIDE = 480;
    private const WEBP_QUALITE_DETAIL = 82;
    private const WEBP_QUALITE_MINIATURE = 75;

    /**
     * Valide un fichier image uploadé (multipart), corrige l'orientation EXIF,
     * supprime les métadonnées (GPS/EXIF) et génère deux versions WebP (détail et miniature).
     *
     * @param array<string, mixed> $file Entrée $_FILES['...']
     * @return array{
     *     detail: string,
     *     miniature: string,
     *     largeur: int,
     *     hauteur: int,
     *     poids: int
     * }
     */
    public static function traiterUpload(array $file, int $poidsMax = self::POIDS_MAX_OCTETS): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Échec de l\'envoi de l\'image.', 422);
        }

        $tmpPath = $file['tmp_name'] ?? '';
        if (!is_string($tmpPath) || $tmpPath === '' || !is_file($tmpPath)) {
            throw new InvalidArgumentException('Fichier image introuvable.', 422);
        }

        $size = (int) ($file['size'] ?? filesize($tmpPath));
        if ($size <= 0 || $size > $poidsMax) {
            throw new InvalidArgumentException(
                sprintf('Le poids de l\'image doit être compris entre 1 octet et %.1f Mo.', $poidsMax / 1_048_576),
                422
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = (string) $finfo->file($tmpPath);
        if (!in_array($mime, self::MIMES_AUTORISES, true)) {
            throw new InvalidArgumentException('Format d\'image non autorisé. Utilisez JPEG, PNG ou WebP.', 422);
        }

        $raw = file_get_contents($tmpPath);
        if ($raw === false || $raw === '') {
            throw new InvalidArgumentException('Impossible de lire le fichier image.', 422);
        }

        return self::convertirEnWebp($raw);
    }

    /**
     * Traite un binaire image brut : vérifie dimensions, corrige orientation,
     * supprime EXIF/profils et encode détail + miniature en WebP.
     *
     * @return array{
     *     detail: string,
     *     miniature: string,
     *     largeur: int,
     *     hauteur: int,
     *     poids: int
     * }
     */
    public static function convertirEnWebp(string $binary): array
    {
        try {
            $manager = ImageManager::usingDriver(Driver::class);
            $image   = $manager->decodeBinary($binary);
            $image->orient();
            $image->removeProfile();
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Fichier image corrompu ou illisible.', 422, $e);
        }

        $width  = $image->width();
        $height = $image->height();

        if ($width < self::MIN_DIMENSION || $height < self::MIN_DIMENSION) {
            throw new InvalidArgumentException(
                sprintf('Dimensions trop petites (%dx%d). Minimum requis : %dx%d px.', $width, $height, self::MIN_DIMENSION, self::MIN_DIMENSION),
                422
            );
        }

        if ($width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new InvalidArgumentException(
                sprintf('Dimensions trop grandes (%dx%d). Maximum autorisé : %dx%d px.', $width, $height, self::MAX_DIMENSION, self::MAX_DIMENSION),
                422
            );
        }

        $detailImage = clone $image;
        $detailImage->scaleDown(width: self::DETAIL_MAX_SIDE, height: self::DETAIL_MAX_SIDE);
        $detailWebp = (string) $detailImage->encode(new WebpEncoder(quality: self::WEBP_QUALITE_DETAIL));

        $miniImage = clone $image;
        $miniImage->scaleDown(width: self::MINIATURE_MAX_SIDE, height: self::MINIATURE_MAX_SIDE);
        $miniWebp = (string) $miniImage->encode(new WebpEncoder(quality: self::WEBP_QUALITE_MINIATURE));

        return [
            'detail'    => $detailWebp,
            'miniature' => $miniWebp,
            'largeur'   => $detailImage->width(),
            'hauteur'   => $detailImage->height(),
            'poids'     => strlen($detailWebp),
        ];
    }
}
