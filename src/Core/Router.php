<?php

namespace Vinted\Core;

use Vinted\Middleware\Auth;
use Vinted\Middleware\Role;
use Vinted\Middleware\Statut;
use Vinted\Middleware\Verifie;

/**
 * Routeur HTTP : associe une requête à un contrôleur, après exécution des middlewares.
 *
 * Format d'une route :
 *   [string $method, string $pattern, array $handler, array|string $middlewares]
 * Exemple :
 *   ['GET', '/users/{id}', [UserController::class, 'show'], ['auth', 'role:admin']]
 *
 * @package Vinted\Core
 */
class Router
{
    /**
     * Registre des middlewares connus.
     * Pour en ajouter un : une ligne ici + une classe exposant require(Request).
     *
     * @var array<string, array{class-string, string}>
     */
    private const MIDDLEWARES = [
        'auth'              => [Auth::class,              'require'],
        'statut'            => [Statut::class,            'require'],
        'telephone'         => [Verifie::class,           'telephone'],
        'identite'          => [Verifie::class,           'identite']
    ];

    /** Ordre canonique des middlewares de contexte. */
    private const ORDRE_CANONIQUE = [
        'auth',
        'statut',
    ];

    /** @var array<int, array> Table normalisée des routes. */
    private array $routes;

    /**
     * @param array<int, array> $routes Liste des routes déclarées.
     */
    public function __construct(array $routes)
    {
        $this->routes = $routes;
    }

    /**
     * Point d'entrée : trouve la route, exécute les middlewares, invoque le contrôleur.
     * Émet une erreur JSON 404 (route inconnue) ou 405 (méthode non autorisée).
     */
    public function dispatch(Request $request): void
    {
        [$handler, $params, $middlewares] = $this->match($request);

        $request->params = $params;
        $this->runMiddlewares($middlewares, $request);
        $this->invoke($handler, $request);
    }

    // --- Matching --------------------------------------------------------

    /**
     * Parcourt les routes et retourne [handler, params, middlewares].
     * Distingue 404 (aucun pattern) et 405 (pattern trouvé, méthode non supportée).
     *
     * @return array{0: array, 1: array, 2: array}
     */
    private function match(Request $request)
    {
        $methodMatch = null;

        foreach ($this->routes as $route) {
            [$method, $pattern, $handler] = array_pad($route, 3, null);
            $middlewares = $route[3] ?? [];

            $params = $this->matchPath($pattern, $request->path);
            if ($params === null) {
                continue;
            }

            if ($method === $request->method) {
                return [$handler, $params, $this->normalizeMiddlewares($middlewares)];
            }

            // Pattern OK mais méthode différente : on mémorise pour un 405 éventuel.
            $methodMatch ??= true;
        }

        if ($methodMatch !== null) {
            Response::error('Méthode non autorisée pour cette route', 405);
        }
        Response::error('Route non trouvée', 404);
    }

    /**
     * Convertit un pattern en regex et retourne les paramètres capturés, ou null.
     * Exemple : '/users/{id}' + '/users/42' → ['id' => '42'].
     *
     * @return array<string, string>|null
     */
    private function matchPath(string $pattern, string $path): ?array
    {
        $names = [];
        $regex = '';

        // Découpe le pattern en segments statiques et paramètres {nom}
        $offset = 0;
        if (preg_match_all('/\{([A-Za-z_]\w*)\}/', $pattern, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $i => [$placeholder, $pos]) {
                // Échappe uniquement la partie statique avant le placeholder
                $static = substr($pattern, $offset, $pos - $offset);
                $regex .= preg_quote($static, '#');
                $regex .= '([^/]+)';
                $names[] = $matches[1][$i][0];
                $offset = $pos + strlen($placeholder);
            }
        }

        // Échappe le reste statique après le dernier placeholder
        $regex .= preg_quote(substr($pattern, $offset), '#');

        if (!preg_match('#^' . rtrim($regex, '/') . '/?$#', $path, $m)) {
            return null;
        }

        array_shift($m);
        return array_combine($names, array_map('urldecode', $m)) ?: [];
    }

    /**
     * Normalise la déclaration de middlewares en tableau.
     * Accepte : array, string ('role:admin'), true (raccourci pour ['auth']), null.
     */
    private function normalizeMiddlewares(mixed $middlewares): array
    {
        return match (true) {
            is_array($middlewares)  => $middlewares,
            is_string($middlewares) => [$middlewares],
            $middlewares === true   => ['auth'],
            default                 => [],
        };
    }

    // --- Exécution -------------------------------------------------------

    /**
     * Exécute les middlewares dans l'ordre déclaré.
     * Le préfixe 'role:' est traité à part (paramètre 'admin|moderateur').
     */
    private function runMiddlewares(array $middlewares, Request $request): void
    {
        // Trie les middleware dans l'rdre necessaire
        usort($middlewares, function ($a, $b) {
            $ia = array_search($a, self::ORDRE_CANONIQUE, true);
            $ib = array_search($b, self::ORDRE_CANONIQUE, true);
            return ($ia === false ? PHP_INT_MAX : $ia) <=> ($ib === false ? PHP_INT_MAX : $ib);
        });

        foreach ($middlewares as $middleware) {
            // Préfixes paramétrés
            if (str_starts_with($middleware, 'role:')) {
                Role::require($request, explode('|', substr($middleware, 5)));
                continue;
            }

            $handler = self::MIDDLEWARES[$middleware] ?? null;
            if ($handler === null) {
                Response::error("Middleware inconnu : {$middleware}", 500);
            }

            [$class, $method] = $handler;
            $class::$method($request);
        }
    }

    /**
     * Instancie le contrôleur et appelle l'action avec la requête.
     * Vérifie l'existence de la classe et de la méthode avant appel.
     */
    private function invoke(array $handler, Request $request): void
    {
        [$class, $action] = $handler;

        if (!class_exists($class) || !method_exists($class, $action)) {
            Response::error('Handler de route invalide', 500);
        }

        (new $class())->$action($request);
    }
}
