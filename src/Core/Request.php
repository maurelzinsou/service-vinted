<?php

namespace Vinted\Core;

/**
 * Représente la requête HTTP entrante, normalisée.
 *
 * Sert à la fois de :
 *  - snapshot de l'entrée client (method, path, query, headers, body, files, ip)
 *  - sac de contexte mutable, peuplé par les middlewares (user, espace, membre…)
 *
 * @package Vinted\Core
 */
class Request
{
    /** Méthode HTTP (GET, POST, PUT, PATCH, DELETE…). */
    public string $method;

    /** Chemin normalisé, sans le base path d'installation (ex: /api/users/42). */
    public string $path;

    /** Paramètres de query string. */
    public array $query = [];

    /** Headers HTTP, clés en minuscules. */
    public array $headers = [];

    /** Paramètres d'URL extraits par le routeur (ex: ['id' => '42']). */
    public array $params = [];

    /**
     * Body décodé.
     *  - JSON : tableau associatif
     *  - form-urlencoded / multipart : équivalent de $_POST
     *  - null si absent ou invalide
     */
    public ?array $body = null;

    /**
     * Fichiers uploadés, normalisés depuis $_FILES.
     * Structure identique à $_FILES (name, type, tmp_name, error, size).
     */
    public array $files = [];

    // --- Contexte peuplé par les middlewares -----------------------------

    /** Utilisateur authentifié (peuplé par Auth). */
    public ?array $user = null;

    // --- Capture ---------------------------------------------------------

    /**
     * Construit une Request à partir des superglobales.
     */
    public static function capture(): self
    {
        $req = new self();
        $req->method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $req->path    = self::extractPath();
        $req->query   = self::extractQuery();
        $req->headers = self::captureHeaders();

        $contentType = strtolower($req->header('content-type') ?? '');

        $req->body  = self::extractBody($contentType);
        $req->files = self::extractFiles($contentType);

        return $req;
    }

    /**
     * Extrait le chemin de l'URI en retirant le base path d'installation.
     */
    private static function extractPath(): string
    {
        $uri  = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        $script   = parse_url($_SERVER['SCRIPT_NAME'] ?? '/', PHP_URL_PATH) ?: '/';
        $basePath = rtrim(dirname($script), '/');
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }

        return '/' . ltrim($path, '/');
    }

    /** Extrait et parse la query string. */
    private static function extractQuery(): array
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        parse_str(parse_url($uri, PHP_URL_QUERY) ?? '', $query);
        return $query;
    }

    /**
     * Extrait le body selon le Content-Type.
     *
     *  - JSON             → php://input + json_decode
     *  - form-urlencoded  → $_POST
     *  - multipart        → $_POST (les fichiers sont dans extractFiles())
     *  - autre            → tentative JSON, sinon null
     */
    private static function extractBody(string $contentType): ?array
    {
        // multipart et urlencoded : PHP a déjà parsé dans $_POST
        if (str_contains($contentType, 'multipart/form-data')
            || str_contains($contentType, 'application/x-www-form-urlencoded')) {
            return !empty($_POST) ? $_POST : null;
        }

        // JSON et dérivés (application/json, application/ld+json, +json…)
        if (str_contains($contentType, 'json') || $contentType === '') {
            $raw = file_get_contents('php://input');
            if ($raw === '' || $raw === false) {
                return null;
            }
            $decoded = json_decode($raw, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }

        // Fallback : on tente JSON pour ne pas casser les clients existants
        $raw = file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * Extrait les fichiers uploadés. Uniquement pour multipart/form-data.
     */
    private static function extractFiles(string $contentType): array
    {
        if (!str_contains($contentType, 'multipart/form-data')) {
            return [];
        }
        return $_FILES ?? [];
    }

    /**
     * Récupère les headers en minuscules.
     * Fallback sur $_SERVER pour Authorization (non transmis par certains SAPIs).
     */
    private static function captureHeaders(): array
    {
        $raw = function_exists('getallheaders') ? getallheaders() : [];
        $out = [];
        foreach ($raw as $k => $v) {
            $out[strtolower($k)] = $v;
        }

        if (!isset($out['authorization'])) {
            $auth = $_SERVER['HTTP_AUTHORIZATION']
                 ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                 ?? null;
            if ($auth !== null) {
                $out['authorization'] = $auth;
            }
        }

        return $out;
    }

    // --- Accesseurs ------------------------------------------------------

    /** Retourne un header (insensible à la casse). */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Lit une valeur du body puis de la query string.
     */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /**
     * Retourne un fichier uploadé (structure $_FILES) ou null.
     */
    public function file(string $key): ?array
    {
        return $this->files[$key] ?? null;
    }

    /** Vérifie la présence d'un fichier uploadé. */
    public function hasFile(string $key): bool
    {
        return isset($this->files[$key])
            && ($this->files[$key]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }

    /** Vérifie la méthode HTTP. */
    public function isMethod(string $method): bool
    {
        return strtoupper($method) === $this->method;
    }

    /** Extrait le token Bearer du header Authorization, ou null. */
    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        return $auth && str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : null;
    }

    /**
     * IP réelle du client, en tenant compte des proxys/CDN (Cloudflare, X-Forwarded-For).
     */
    public static function ip(): string
    {
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            return $_SERVER['HTTP_CF_CONNECTING_IP'];
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}