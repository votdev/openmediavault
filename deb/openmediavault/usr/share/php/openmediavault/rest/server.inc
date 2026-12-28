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
 * Handles REST API requests.
 * @ingroup api
 */
class Server
{
    private $router;

    public function __construct(Router $router)
    {
        $this->router = $router;
    }

    /**
     * Handle the current HTTP request and send the response.
     * @return void
     */
    public function handle(): void
    {
        $method = self::getRequestMethod();
        $rawBody = file_get_contents("php://input");
        if (false === $rawBody) {
            $rawBody = "";
        }
        self::send($this->execute(
            $method,
            self::getRequestPath(),
            $_GET,
            $rawBody
        ));
    }

    /**
     * Get the HTTP method of the current request.
     * @return The upper case HTTP method.
     */
    public static function getRequestMethod(): string
    {
        return strtoupper(strval(array_value(
            $_SERVER,
            "REQUEST_METHOD",
            "GET"
        )));
    }

    /**
     * Send the error response for an exception that was thrown outside
     * of the request execution, e.g. while loading the REST resources.
     * @param e The exception.
     * @return void
     */
    public static function sendError(\Throwable $e): void
    {
        self::send(self::errorResponse(
            $e,
            self::getRequestMethod(),
            self::getRequestPath()
        ));
    }

    /**
     * Execute a REST request and return the response.
     * @param method The HTTP method.
     * @param rawPath The raw request path.
     * @param query The raw query parameters.
     * @param rawBody The raw request body.
     * @return The response with status, headers and body.
     */
    public function execute(
        string $method,
        string $rawPath,
        array $query,
        string $rawBody
    ): array {
        try {
            return $this->dispatch($method, $rawPath, $query, $rawBody);
        } catch (\Throwable $e) {
            $headers = [];
            if ($e instanceof \OMV\HttpErrorException &&
              405 === $e->getHttpStatusCode()) {
                $allowed = $this->router->getAllowedMethods($rawPath);
                if (!empty($allowed)) {
                    $headers['Allow'] = implode(", ", $allowed);
                }
            }
            return self::errorResponse($e, $method, $rawPath, $headers);
        }
    }

    /**
     * Build an error response for the given exception.
     * @param e The exception.
     * @param method The HTTP method of the request, used for the error log.
     * @param rawPath The raw request path, used for the error log.
     * @param headers Additional response headers.
     * @return The response with status, headers and body.
     */
    public static function errorResponse(
        \Throwable $e,
        string $method,
        string $rawPath,
        array $headers = []
    ): array {
        $status = ($e instanceof \OMV\BaseException) ?
            $e->getHttpStatusCode() : 500;
        if ($status >= 500) {
            self::logError($e, $method, $rawPath);
        }
        if ($e instanceof \OMV\BaseException) {
            $error = [
                "code" => $status,
                "message" => $e->getMessage()
            ];
            if ($e instanceof ValidationException) {
                $error['details'] = $e->getDetails();
            }
        } else {
            $error = [
                "code" => 500,
                "message" => "Internal Server Error"
            ];
        }
        $response = [
            "status" => $status,
            "headers" => $headers
        ];
        if ("HEAD" !== strtoupper($method)) {
            $response['body'] = ["error" => $error];
        }
        return $response;
    }

    /**
     * Send the given response.
     * @param response The response with status, headers and optional
     *   body.
     * @return void
     */
    public static function send(array $response): void
    {
        http_response_code($response['status']);
        header("Content-Type: application/json");
        header("Cache-Control: max-age=0, no-cache, no-store, ".
          "must-revalidate");
        header("Pragma: no-cache");
        header("Expires: 0");
        foreach ($response['headers'] as $name => $value) {
            header(sprintf("%s: %s", $name, $value));
        }
        if (array_key_exists("body", $response)) {
            print json_encode_safe($response['body']);
        }
    }

    private function dispatch(
        string $method,
        string $rawPath,
        array $query,
        string $rawBody
    ): array {
        [$route, $pathParams] = $this->router->match($method, $rawPath);
        $session = &\OMV\Session::getInstance();
        if ($session->isAuthenticated()) {
            $session->updateLastAccess();
        }
        if (!$route->isPublic() && !$session->isAuthenticated()) {
            throw new \OMV\HttpErrorException(
                401,
                "Session not authenticated."
            );
        }
        $request = $this->router->createRequest(
            $route,
            $pathParams,
            $query,
            $rawBody
        );
        $value = call_user_func($route->getHandler(), $request);
        $response = [
            "status" => $route->getStatus(),
            "headers" => []
        ];
        if (204 !== $response['status'] && "HEAD" !== strtoupper($method)) {
            $response['body'] = $value;
        }
        return $response;
    }

    private static function logError(
        \Throwable $e,
        string $method,
        string $rawPath
    ): void {
        // The session is not available if the error occurred before it
        // was started.
        $username = "-";
        if (isset($_SESSION)) {
            $session = &\OMV\Session::getInstance();
            if ($session->isAuthenticated()) {
                $username = strval($session->getUsername());
            }
        }
        error_log(sprintf(
            "%s %s (user=%s): %s",
            strtoupper($method),
            $rawPath,
            $username,
            strval($e)
        ));
    }

    private static function getRequestPath(): string
    {
        $rawUri = strval(array_value($_SERVER, "REQUEST_URI", "/"));
        return explode("?", $rawUri, 2)[0];
    }
}
