<?php
if (!function_exists('log_error')) {
    /**
     * La fonction suivante est global
     * Permet d'enregistrer un log dans un fichier log poser a la racine
     * @param string $message
     * @param ?array $details
     */
    function log_error(string $message, ?array $details = null, ?string $fichier = 'error.log'): void
    {
        $line = sprintf(
            '[%s] %s%s' . PHP_EOL,
            date('Y-m-d H:i:s'),
            $message,
            $details !== null ? ' | ' . json_encode($details, JSON_UNESCAPED_UNICODE) : ''
        );

        file_put_contents(ROOT_PATH . '/' . $fichier, $line, FILE_APPEND | LOCK_EX);
    }
}

if (!function_exists('isAllowedImage')) {
    /**
     * Valide une entree de $_FILES : upload sans erreur, extension autorisee,
     * MIME reel (via finfo, pas l'extension declaree par le client) et taille max.
     */
    function isAllowedImage(
        array $file,
        array $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'],
        int $maxBytes = 2_097_152
    ): bool {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return false;
        }

        if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxBytes) {
            return false;
        }

        $extension = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        if (!in_array($extension, $allowedExtensions, true)) {
            return false;
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $allowedMimeTypes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        ];

        return $mimeType === ($allowedMimeTypes[$extension] ?? null);
    }
}

if (!function_exists('isAllowedPDF')) {
    function isAllowedPDF(string $content, int $maxBytes = 5_242_880): bool
    {
        if ($content === '' || strlen($content) > $maxBytes) {
            return false;
        }

        // Vérifier la signature PDF (magic bytes)
        if (substr($content, 0, 5) !== '%PDF-') {
            return false;
        }

        // Vérifier la présence du marqueur EOF
        if (strpos(substr($content, -1024), '%%EOF') === false) {
            return false;
        }

        return true;
    }
}


if (!function_exists('handleCors')) {
    function handleCors(): void
    {
        // Domaines autorisés manuellement
        $allowed_origins = [
            'http://localhost:3000',
            'http://localhost:5000',
        ];

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        // Vérifier les domaines définis statiquement
        $isAllowed = in_array($origin, $allowed_origins, true);

        // Autoriser uniquement les origines reconnues
        if ($isAllowed) {
            header("Access-Control-Allow-Origin: $origin");
            header("Vary: Origin");
            header("Access-Control-Allow-Credentials: true");
        }

        header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
        header("Access-Control-Allow-Headers: Content-Type, Authorization");

        // Gestion du preflight
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            if (!$isAllowed) {
                http_response_code(403);
                exit;
            }

            http_response_code(204);
            exit;
        }
    }
}
