<?php

/**
 * This file is part of OpenMediaVault.
 *
 * @license   https://www.gnu.org/licenses/gpl.html GPL Version 3
 * @author    Volker Theile <volker.theile@openmediavault.org>
 * @copyright Copyright (c) 2009-2026 Volker Theile
 *
 * OpenMediaVault is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 *
 * OpenMediaVault is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with OpenMediaVault. If not, see <https://www.gnu.org/licenses/>.
 */

namespace OMV\Rest;

require_once("openmediavault/functions.inc");

/**
 * Matches REST requests to routes and validates the request data.
 * @ingroup api
 */
class Router
{
    public const BASE_PATH = "/api";

    private $routes;

    /**
     * Constructor
     * @param routes The routes to dispatch.
     */
    public function __construct(array $routes)
    {
        $seen = [];
        foreach ($routes as $route) {
            $method = $route->getMethod();
            $path = $route->getPath();
            $pattern = preg_replace("/\{[^}]+\}/", "{}", $path);
            $key = $method . " " . $pattern;
            if (isset($seen[$key])) {
                throw new \OMV\Exception(
                    "The route already exists (method=%s, path=%s).",
                    $method,
                    $path
                );
            }
            $seen[$key] = true;
        }
        $this->routes = $routes;
    }

    /**
     * Match the request to a route.
     * @param method The HTTP method.
     * @param rawPath The raw request path, e.g. `/api/users/alice`.
     * @return An array containing the route and the path parameters.
     * @throw \OMV\HttpErrorException
     */
    public function match(string $method, string $rawPath): array
    {
        $method = strtoupper($method);
        if ("HEAD" === $method) {
            $method = "GET";
        }
        $path = $this->stripBasePath($rawPath);
        $segments = is_null($path) ? null : $this->splitPath($path);
        if (is_null($segments)) {
            throw new \OMV\HttpErrorException(404, "Not found.");
        }
        $allowed = [];
        foreach ($this->routes as $route) {
            $params = $this->matchRoute($route, $segments);
            if (is_null($params)) {
                continue;
            }
            if ($route->getMethod() === $method) {
                return [$route, $params];
            }
            $allowed[] = $route->getMethod();
        }
        if (!empty($allowed)) {
            throw new \OMV\HttpErrorException(405, "Method not allowed.");
        }
        throw new \OMV\HttpErrorException(404, "Not found.");
    }

    /**
     * Get the HTTP methods allowed for the given request path.
     * @param rawPath The raw request path, e.g. `/api/users/alice`.
     * @return The allowed HTTP methods.
     */
    public function getAllowedMethods(string $rawPath): array
    {
        $path = $this->stripBasePath($rawPath);
        $segments = is_null($path) ? null : $this->splitPath($path);
        if (is_null($segments)) {
            return [];
        }
        $methods = [];
        foreach ($this->routes as $route) {
            if (!is_null($this->matchRoute($route, $segments))) {
                $methods[] = $route->getMethod();
            }
        }
        if (in_array("GET", $methods, true)) {
            $methods[] = "HEAD";
        }
        $methods = array_values(array_unique($methods));
        sort($methods);
        return $methods;
    }

    /**
     * Create a validated request from the raw request data.
     * @param route The matched route.
     * @param pathParams The extracted path parameters.
     * @param query The raw query parameters.
     * @param rawBody The raw request body.
     * @return The validated request.
     * @throw \OMV\HttpErrorException
     * @throw ValidationException
     */
    public function createRequest(
        Route $route,
        array $pathParams,
        array $query,
        string $rawBody
    ): Request {
        $path = $this->validatePathParams($route, $pathParams);
        $queryParams = $this->validateQuery($route, $query);
        $bodyParams = $this->validateBody($route, $rawBody);
        return new Request($path + $queryParams + $bodyParams);
    }

    private function stripBasePath(string $rawPath): ?string
    {
        if (self::BASE_PATH === $rawPath) {
            return "";
        }
        if (0 !== strpos($rawPath, self::BASE_PATH . "/")) {
            return null;
        }
        return substr($rawPath, strlen(self::BASE_PATH));
    }

    private function splitPath(string $path): ?array
    {
        if ("" === $path) {
            return [];
        }
        if ("/" !== $path[0]) {
            return null;
        }
        $segments = explode("/", substr($path, 1));
        foreach ($segments as $segment) {
            if ("" === $segment) {
                return null;
            }
        }
        return array_map("rawurldecode", $segments);
    }

    private function matchRoute(Route $route, array $segments): ?array
    {
        $pattern = $route->getPath();
        if ("" === $pattern || "/" !== $pattern[0]) {
            return null;
        }
        $patternSegments = explode("/", substr($pattern, 1));
        if (count($patternSegments) !== count($segments)) {
            return null;
        }
        $params = [];
        foreach ($patternSegments as $index => $patternSegment) {
            $length = strlen($patternSegment);
            if ($length > 2 && "{" === $patternSegment[0] &&
              "}" === $patternSegment[$length - 1]) {
                $name = substr($patternSegment, 1, -1);
                $params[$name] = $segments[$index];
            } elseif ($patternSegment !== $segments[$index]) {
                return null;
            }
        }
        return $params;
    }

    private function validatePathParams(Route $route, array $params): array
    {
        if (empty($params)) {
            return [];
        }
        $decls = $route->getPathParams();
        $properties = [];
        foreach (array_keys($params) as $key) {
            $decl = array_value($decls, $key, ["type" => "string"]);
            $decl['required'] = true;
            $properties[$key] = $decl;
        }
        $schema = new Schema([
            "type" => "object",
            "properties" => $properties
        ]);
        $schema->validateRoot((object)$params, "path");
        return $params;
    }

    private function validateQuery(Route $route, array $query): array
    {
        $decls = $route->getQuery();
        if (empty($decls)) {
            return [];
        }
        $properties = [];
        $values = [];
        foreach ($decls as $key => $decl) {
            $prop = $decl;
            unset($prop['default']);
            $properties[$key] = $prop;
            if (array_key_exists($key, $query)) {
                $raw = $query[$key];
                if (!is_string($raw)) {
                    throw new ValidationException([[
                        "loc" => "query." . $key,
                        "msg" => "The value is not a string."
                    ]]);
                }
                $values[$key] = $this->coerceQueryValue(
                    $raw,
                    $decl,
                    "query." . $key
                );
            } elseif (array_key_exists("default", $decl)) {
                $values[$key] = $decl['default'];
            }
        }
        $schema = new Schema([
            "type" => "object",
            "properties" => $properties
        ]);
        $schema->validateRoot((object)$values, "query");
        return $values;
    }

    private function coerceQueryValue(
        string $value,
        array $schema,
        string $loc
    ) {
        $types = array_value($schema, "type", "any");
        if (!is_array($types)) {
            $types = [$types];
        }
        if (in_array("integer", $types, true) &&
          !in_array("string", $types, true)) {
            $int = filter_var($value, FILTER_VALIDATE_INT);
            if (false === $int) {
                throw new ValidationException([[
                    "loc" => $loc,
                    "msg" => sprintf(
                        "The value '%s' is not an integer.",
                        $value
                    )
                ]]);
            }
            return $int;
        }
        return $value;
    }

    private function validateBody(Route $route, string $rawBody): array
    {
        $bodySchema = $route->getBody();
        if (is_null($bodySchema)) {
            return [];
        }
        $json = ("" === $rawBody) ? "{}" : $rawBody;
        $decoded = json_decode_safe($json, false);
        if (JSON_ERROR_NONE !== json_last_error()) {
            throw new \OMV\HttpErrorException(400, "Malformed JSON body.");
        }
        if (!is_object($decoded)) {
            throw new ValidationException([[
                "loc" => "body",
                "msg" => "The value must be an object."
            ]]);
        }
        $schema = new Schema($bodySchema);
        $schema->validateRoot($decoded, "body");
        $assoc = json_decode_safe($json, true);
        return is_array($assoc) ? $assoc : [];
    }
}
