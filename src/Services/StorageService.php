<?php

namespace Vinted\Services;

use Aws\Exception\AwsException;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Stockage de fichiers sur Cloudflare R2 (API compatible S3), en deux espaces.
 *
 *  - ESPACE_PUBLIC : photos d'annonces, avatars... Le bucket a une URL publique ;
 *                    les fichiers sont servis directement par Cloudflare (url()).
 *  - ESPACE_PRIVE  : pieces d'identite (CIP) et tout document sensible. Le bucket n'a
 *                    AUCUNE URL publique ; acces uniquement via diffuser() / lire()
 *                    (apres controle des droits cote PHP) ou urlTemporaire().
 *
 * Constantes attendues dans config.php :
 *   STORAGE_ACCESS, STORAGE_SECRET
 *   STORAGE_ENDPOINT      'https://<ACCOUNT_ID>.r2.cloudflarestorage.com' (sans nom de bucket)
 *   STORAGE_BUCKET        bucket PUBLIC
 *   STORAGE_PUBLIC_URL    URL publique du bucket public (domaine personnalise de preference)
 *   STORAGE_BUCKET_PRIVE  bucket PRIVE (obligatoire pour l'espace prive, different du public)
 *
 * Gestion des erreurs :
 *   - InvalidArgumentException : donnees refusees (type, taille, chemin) -> 422 ;
 *   - RuntimeException         : probleme de stockage ou de configuration -> 500/502.
 */
class StorageService
{
    public const ESPACE_PUBLIC = 'public';
    public const ESPACE_PRIVE  = 'prive';

    /** Types acceptes dans l'espace public par defaut (images uniquement). */
    private const MIMES_IMAGES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    /** Ensemble des types connus du service (espace prive par defaut). */
    private const MIMES = [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];

    private const TAILLE_MAX_DEFAUT = 10_485_760; // 10 Mo
    private const URL_MIN_MINUTES   = 1;
    private const URL_MAX_MINUTES   = 60;
    private const SUPPRESSION_LOT   = 1000;       // limite de DeleteObjects

    private const CACHE_PUBLIC = 'public, max-age=31536000, immutable'; // cles uniques (UUID), jamais reecrites
    private const CACHE_PRIVE  = 'private, no-store';

    private static ?S3Client $client = null;

    // =====================================================================
    //  UPLOAD
    // =====================================================================

    /**
     * Envoie un contenu (chaine binaire). Le nom du fichier est genere (UUID) :
     * le nom fourni par l'utilisateur n'est jamais utilise.
     *
     * @param string   $contenu         Contenu du fichier.
     * @param string   $dossier         Dossier logique, ex. 'annonces/photos' ou 'identites'.
     * @param string   $espace          ESPACE_PUBLIC ou ESPACE_PRIVE (par defaut : prive).
     * @param string[] $mimesAutorises  MIME acceptes. Vide = images pour le public, images + pdf pour le prive.
     * @param int      $tailleMax       Taille maximale en octets.
     * @param array    $metadonnees     Metadonnees S3 optionnelles (cle => valeur texte).
     *
     * @return array{cle: string, espace: string, url: ?string, mime: string, extension: string, taille: int}
     */
    public function uploadContenu(
        string $contenu,
        string $dossier,
        string $espace = self::ESPACE_PRIVE,
        array $mimesAutorises = [],
        int $tailleMax = self::TAILLE_MAX_DEFAUT,
        array $metadonnees = []
    ): array {
        $taille = strlen($contenu);
        $this->verifierTaille($taille, $tailleMax);

        $mime      = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contenu);
        $extension = $this->extensionPour($mime, $mimesAutorises, $espace);
        $cle       = $this->genererCle($dossier, $extension);

        $this->envoyer($cle, ['Body' => $contenu], $mime, $metadonnees, $espace);

        return $this->resultat($cle, $espace, $mime, $extension, $taille);
    }

    /**
     * Envoie un fichier local (ex. $_FILES['fichier']['tmp_name']).
     * Le type est determine par le contenu reel du fichier, pas par son extension.
     *
     * @return array{cle: string, espace: string, url: ?string, mime: string, extension: string, taille: int}
     */
    public function uploadFichier(
        string $cheminLocal,
        string $dossier,
        string $espace = self::ESPACE_PRIVE,
        array $mimesAutorises = [],
        int $tailleMax = self::TAILLE_MAX_DEFAUT,
        array $metadonnees = []
    ): array {
        if (!is_file($cheminLocal) || !is_readable($cheminLocal)) {
            throw new InvalidArgumentException('Fichier introuvable ou illisible.');
        }

        $taille = (int) filesize($cheminLocal);
        $this->verifierTaille($taille, $tailleMax);

        $mime      = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($cheminLocal);
        $extension = $this->extensionPour($mime, $mimesAutorises, $espace);
        $cle       = $this->genererCle($dossier, $extension);

        $flux = fopen($cheminLocal, 'rb');
        if ($flux === false) {
            throw new RuntimeException('Impossible de lire le fichier a envoyer.');
        }

        try {
            $this->envoyer($cle, ['Body' => $flux], $mime, $metadonnees, $espace);
        } finally {
            if (is_resource($flux)) {
                fclose($flux);
            }
        }

        return $this->resultat($cle, $espace, $mime, $extension, $taille);
    }

    // =====================================================================
    //  URL PUBLIQUE (espace public uniquement)
    // =====================================================================

    /**
     * URL publique d'un fichier de l'espace public.
     * En base, stocke la CLE (pas l'URL) : si le domaine change, rien a migrer.
     */
    public function url(string $cle): string
    {
        $this->validerCle($cle);

        return rtrim($this->constante('STORAGE_PUBLIC_URL'), '/') . '/' . $cle;
    }

    /**
     * Retrouve la cle a partir d'une URL publique de ce bucket (null si l'URL n'en vient pas).
     * Remplace StringUtils::extraireKey().
     */
    public function cleDepuisUrl(string $url): ?string
    {
        $base = rtrim($this->constante('STORAGE_PUBLIC_URL'), '/') . '/';
        if (!str_starts_with($url, $base)) {
            return null;
        }

        $cle = explode('?', substr($url, strlen($base)), 2)[0];

        try {
            $this->validerCle($cle);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $cle;
    }

    // =====================================================================
    //  LECTURE
    // =====================================================================

    /** Indique si un fichier existe. */
    public function existe(string $cle, string $espace = self::ESPACE_PRIVE): bool
    {
        $this->validerCle($cle);

        try {
            $this->client()->headObject(['Bucket' => $this->bucket($espace), 'Key' => $cle]);
            return true;
        } catch (AwsException $e) {
            if ($this->estIntrouvable($e)) {
                return false;
            }
            $this->journaliser('existe', $cle, $e);
            throw new RuntimeException('Verification du fichier impossible.', 0, $e);
        }
    }

    /**
     * Retourne le contenu complet d'un fichier, ou null s'il n'existe pas.
     * A reserver aux petits fichiers : pour les renvoyer au client, preferer diffuser().
     */
    public function lire(string $cle, string $espace = self::ESPACE_PRIVE): ?string
    {
        $this->validerCle($cle);

        try {
            $resultat = $this->client()->getObject(['Bucket' => $this->bucket($espace), 'Key' => $cle]);
            return (string) $resultat['Body'];
        } catch (AwsException $e) {
            if ($this->estIntrouvable($e)) {
                return null;
            }
            $this->journaliser('lire', $cle, $e);
            throw new RuntimeException('Lecture du fichier impossible.', 0, $e);
        }
    }

    /**
     * Envoie le fichier au navigateur en flux, APRES que le controleur a verifie les droits.
     * Concu pour l'espace prive (ex. consultation d'une CIP par un moderateur).
     *
     * - Retourne false (sans rien afficher) si le fichier n'existe pas : repondre 404 ensuite.
     * - Si le fichier existe, envoie les en-tetes et le contenu puis TERMINE le script.
     *
     * @param string|null $nomTelechargement Nom propose au navigateur (nettoye).
     * @param bool        $enLigne           true = affichage dans le navigateur, false = telechargement.
     */
    public function diffuser(
        string $cle,
        ?string $nomTelechargement = null,
        bool $enLigne = true,
        string $espace = self::ESPACE_PRIVE
    ): bool {
        $this->validerCle($cle);

        try {
            $resultat = $this->client()->getObject(['Bucket' => $this->bucket($espace), 'Key' => $cle]);
        } catch (AwsException $e) {
            if ($this->estIntrouvable($e)) {
                return false;
            }
            $this->journaliser('diffuser', $cle, $e);
            throw new RuntimeException('Lecture du fichier impossible.', 0, $e);
        }

        $mime = (string) ($resultat['ContentType'] ?? '');
        if (!isset(self::MIMES[$mime])) {
            $mime = 'application/octet-stream';
        }

        $nom = $this->nettoyerNomFichier($nomTelechargement ?? basename($cle));

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . ($enLigne ? 'inline' : 'attachment') . '; filename="' . $nom . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: ' . self::CACHE_PRIVE);
        if (isset($resultat['ContentLength'])) {
            header('Content-Length: ' . (int) $resultat['ContentLength']);
        }
        http_response_code(200);

        $corps = $resultat['Body'];
        while (!$corps->eof()) {
            echo $corps->read(8192);
            flush();
        }

        exit;
    }

    /**
     * URL signee temporaire (lecture seule) pour un fichier de l'espace prive.
     * Elle ne verifie pas l'existence du fichier et reste valable pour quiconque la possede
     * jusqu'a son expiration : duree courte, et jamais stockee en base.
     *
     * @param int $minutes Validite en minutes (1 a 60).
     */
    public function urlTemporaire(
        string $cle,
        int $minutes = 10,
        ?string $nomTelechargement = null,
        bool $enLigne = true,
        string $espace = self::ESPACE_PRIVE
    ): string {
        $this->validerCle($cle);
        $minutes = max(self::URL_MIN_MINUTES, min(self::URL_MAX_MINUTES, $minutes));

        $parametres = ['Bucket' => $this->bucket($espace), 'Key' => $cle];
        if ($nomTelechargement !== null) {
            $parametres['ResponseContentDisposition'] =
                ($enLigne ? 'inline' : 'attachment') . '; filename="' . $this->nettoyerNomFichier($nomTelechargement) . '"';
        }

        try {
            $commande = $this->client()->getCommand('GetObject', $parametres);
            $requete  = $this->client()->createPresignedRequest($commande, "+{$minutes} minutes");
        } catch (AwsException $e) {
            $this->journaliser('urlTemporaire', $cle, $e);
            throw new RuntimeException("Generation de l'URL impossible.", 0, $e);
        }

        return (string) $requete->getUri();
    }

    /**
     * Genere une URL presignee PutObject pour upload direct depuis le navigateur vers R2.
     *
     * @return array{cle: string, url: string, expire_le: string}
     */
    public function urlUploadTemporaire(
        string $dossier,
        string $extension = 'mp4',
        string $contentType = 'video/mp4',
        int $minutes = 10,
        string $espace = self::ESPACE_PUBLIC
    ): array {
        $extension = strtolower(trim($extension));
        if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
            throw new InvalidArgumentException('Extension de fichier invalide.');
        }

        $cle     = $this->genererCle($dossier, $extension);
        $minutes = max(self::URL_MIN_MINUTES, min(self::URL_MAX_MINUTES, $minutes));

        try {
            $commande = $this->client()->getCommand('PutObject', [
                'Bucket'       => $this->bucket($espace),
                'Key'          => $cle,
                'ContentType'  => $contentType,
                'CacheControl' => $espace === self::ESPACE_PUBLIC ? self::CACHE_PUBLIC : self::CACHE_PRIVE,
            ]);
            $requete = $this->client()->createPresignedRequest($commande, "+{$minutes} minutes");
        } catch (AwsException $e) {
            $this->journaliser('urlUploadTemporaire', $cle, $e);
            throw new RuntimeException("Generation de l'URL d'envoi impossible.", 0, $e);
        }

        return [
            'cle'       => $cle,
            'url'       => (string) $requete->getUri(),
            'expire_le' => date('Y-m-d H:i:s', time() + ($minutes * 60)),
        ];
    }

    /**
     * Telecharge un objet R2 en streaming vers un fichier temporaire local (a supprimer apres usage).
     */
    public function telechargerVersTemp(string $cle, string $espace = self::ESPACE_PUBLIC): ?string
    {
        $this->validerCle($cle);

        $tmpPath = tempnam(sys_get_temp_dir(), 'vinted_media_');
        if ($tmpPath === false) {
            throw new RuntimeException('Impossible de creer un fichier temporaire.');
        }

        try {
            $this->client()->getObject([
                'Bucket' => $this->bucket($espace),
                'Key'    => $cle,
                'SaveAs' => $tmpPath,
            ]);

            return $tmpPath;
        } catch (AwsException $e) {
            @unlink($tmpPath);
            if ($this->estIntrouvable($e)) {
                return null;
            }
            $this->journaliser('telechargerVersTemp', $cle, $e);
            throw new RuntimeException('Lecture du fichier impossible.', 0, $e);
        }
    }

    // =====================================================================
    //  SUPPRESSION
    // =====================================================================

    /**
     * Supprime un fichier. Idempotent : supprimer un fichier absent retourne true.
     * Dans l'espace public, une copie peut rester dans le cache Cloudflare jusqu'a son expiration.
     */
    public function supprimer(string $cle, string $espace = self::ESPACE_PRIVE): bool
    {
        $this->validerCle($cle);

        try {
            $this->client()->deleteObject(['Bucket' => $this->bucket($espace), 'Key' => $cle]);
            return true;
        } catch (AwsException $e) {
            $this->journaliser('supprimer', $cle, $e);
            return false;
        }
    }

    /**
     * Supprime plusieurs fichiers d'un meme espace (par lots de 1000).
     *
     * @param string[] $cles
     * @return int Nombre de fichiers effectivement supprimes.
     */
    public function supprimerPlusieurs(array $cles, string $espace = self::ESPACE_PRIVE): int
    {
        $cles = array_values(array_unique($cles));
        foreach ($cles as $cle) {
            $this->validerCle((string) $cle);
        }

        $bucket    = $this->bucket($espace);
        $supprimes = 0;

        foreach (array_chunk($cles, self::SUPPRESSION_LOT) as $lot) {
            try {
                $resultat = $this->client()->deleteObjects([
                    'Bucket' => $bucket,
                    'Delete' => [
                        'Objects' => array_map(static fn (string $c): array => ['Key' => $c], $lot),
                        'Quiet'   => true,
                    ],
                ]);
                $erreurs = $resultat['Errors'] ?? [];
                $supprimes += count($lot) - count($erreurs);
                foreach ($erreurs as $erreur) {
                    log_error('Storage : echec de suppression', [
                        'cle'  => $erreur['Key'] ?? null,
                        'code' => $erreur['Code'] ?? null,
                    ]);
                }
            } catch (AwsException $e) {
                $this->journaliser('supprimerPlusieurs', '(lot)', $e);
            }
        }

        return $supprimes;
    }

    // =====================================================================
    //  INTERNE
    // =====================================================================

    /** Lit une constante de configuration obligatoire. */
    private function constante(string $nom): string
    {
        if (!defined($nom) || (string) constant($nom) === '') {
            throw new RuntimeException("Configuration du stockage incomplete : {$nom} est manquante.");
        }

        return (string) constant($nom);
    }

    /**
     * Nom du bucket d'un espace.
     * Garde-fou : l'espace prive ne doit jamais pointer vers le bucket public.
     */
    private function bucket(string $espace): string
    {
        if ($espace === self::ESPACE_PUBLIC) {
            return $this->constante('STORAGE_BUCKET');
        }

        if ($espace === self::ESPACE_PRIVE) {
            $prive = $this->constante('STORAGE_BUCKET_PRIVE');
            if (defined('STORAGE_BUCKET') && $prive === (string) STORAGE_BUCKET) {
                throw new RuntimeException('STORAGE_BUCKET_PRIVE doit etre different du bucket public.');
            }

            return $prive;
        }

        throw new InvalidArgumentException('Espace de stockage inconnu.');
    }

    /** Client S3 partage, cree au premier usage. */
    private function client(): S3Client
    {
        if (self::$client !== null) {
            return self::$client;
        }

        return self::$client = new S3Client([
            'version'                      => 'latest',
            'region'                       => 'auto',
            'endpoint'                     => rtrim($this->constante('STORAGE_ENDPOINT'), '/'),
            'use_path_style_endpoint'      => true,
            'credentials'                  => [
                'key'    => $this->constante('STORAGE_ACCESS'),
                'secret' => $this->constante('STORAGE_SECRET'),
            ],
            // Evite des checksums supplementaires que R2 gere mal avec les SDK recents.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ]);
    }

    /** Ecriture effective dans le bucket de l'espace demande. */
    private function envoyer(string $cle, array $source, string $mime, array $metadonnees, string $espace): void
    {
        try {
            $this->client()->putObject($source + [
                'Bucket'       => $this->bucket($espace),
                'Key'          => $cle,
                'ContentType'  => $mime,
                'CacheControl' => $espace === self::ESPACE_PUBLIC ? self::CACHE_PUBLIC : self::CACHE_PRIVE,
                'Metadata'     => $this->nettoyerMetadonnees($metadonnees),
            ]);
        } catch (AwsException $e) {
            $this->journaliser('envoyer', $cle, $e);
            throw new RuntimeException('Enregistrement du fichier impossible.', 0, $e);
        }
    }

    private function resultat(string $cle, string $espace, string $mime, string $extension, int $taille): array
    {
        return [
            'cle'       => $cle,
            'espace'    => $espace,
            'url'       => $espace === self::ESPACE_PUBLIC ? $this->url($cle) : null,
            'mime'      => $mime,
            'extension' => $extension,
            'taille'    => $taille,
        ];
    }

    /** Cle unique : dossier/AAAA/MM/uuid.extension */
    private function genererCle(string $dossier, string $extension): string
    {
        $dossier = trim($dossier, '/');
        if (!preg_match('#^[a-z0-9_-]+(/[a-z0-9_-]+)*$#', $dossier)) {
            throw new InvalidArgumentException('Dossier de stockage invalide.');
        }

        return sprintf('%s/%s/%s.%s', $dossier, date('Y/m'), Uuid::uuid4()->toString(), $extension);
    }

    /** Refuse les cles pouvant sortir du dossier prevu ou contenir des caracteres douteux. */
    private function validerCle(string $cle): void
    {
        if (
            $cle === ''
            || strlen($cle) > 512
            || str_contains($cle, '..')
            || str_contains($cle, '//')
            || !preg_match('#^[A-Za-z0-9][A-Za-z0-9/_.\-]*$#', $cle)
        ) {
            throw new InvalidArgumentException('Cle de fichier invalide.');
        }
    }

    private function verifierTaille(int $taille, int $tailleMax): void
    {
        if ($taille <= 0) {
            throw new InvalidArgumentException('Le fichier est vide.');
        }
        if ($taille > $tailleMax) {
            throw new InvalidArgumentException('Le fichier depasse la taille maximale autorisee.');
        }
    }

    /** Extension correspondant a un MIME autorise pour l'espace, sinon refus. */
    private function extensionPour(string $mime, array $mimesAutorises, string $espace): string
    {
        if ($espace !== self::ESPACE_PUBLIC && $espace !== self::ESPACE_PRIVE) {
            throw new InvalidArgumentException('Espace de stockage inconnu.');
        }

        if ($mimesAutorises === []) {
            $autorises = $espace === self::ESPACE_PUBLIC ? self::MIMES_IMAGES : self::MIMES;
        } else {
            $autorises = array_intersect_key(self::MIMES, array_flip($mimesAutorises));
        }

        if (!isset($autorises[$mime])) {
            throw new InvalidArgumentException('Type de fichier non autorise.');
        }

        return $autorises[$mime];
    }

    private function nettoyerNomFichier(string $nom): string
    {
        $nom = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($nom)) ?? '';

        return $nom !== '' ? $nom : 'fichier';
    }

    /** S3 n'accepte que des metadonnees texte ASCII. */
    private function nettoyerMetadonnees(array $metadonnees): array
    {
        $propres = [];
        foreach ($metadonnees as $nom => $valeur) {
            $nom = strtolower(preg_replace('/[^A-Za-z0-9-]/', '-', (string) $nom) ?? '');
            if ($nom !== '' && is_scalar($valeur)) {
                $propres[$nom] = preg_replace('/[^\x20-\x7E]/', '', (string) $valeur) ?? '';
            }
        }

        return $propres;
    }

    private function estIntrouvable(AwsException $e): bool
    {
        return $e instanceof S3Exception
            && ($e->getStatusCode() === 404 || in_array($e->getAwsErrorCode(), ['NoSuchKey', 'NotFound'], true));
    }

    private function journaliser(string $operation, string $cle, AwsException $e): void
    {
        log_error('Storage : echec ' . $operation, [
            'cle'     => $cle,
            'code'    => $e->getAwsErrorCode(),
            'statut'  => $e->getStatusCode(),
            'message' => $e->getAwsErrorMessage(),
        ]);
    }
}