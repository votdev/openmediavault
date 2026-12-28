#!/usr/bin/phpunit -c/etc/openmediavault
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
require_once("openmediavault/autoloader.inc");
require_once("openmediavault/globals.inc");
require_once("openmediavault/functions.inc");
require_once(__DIR__ . "/../../rest/session.inc");
require_once(__DIR__ . "/../../rest/usermgmt.inc");

class RestTestRpcSession extends \OMV\Rpc\ServiceAbstract
{
    public static $login;
    public static $logout;
    public static $calls = [];

    public function getName()
    {
        return "Session";
    }

    public function initialize()
    {
        $this->registerMethod("login");
        $this->registerMethod("logout");
    }

    public function login($params, $context)
    {
        self::$calls[] = ["login", $params, $context];
        return call_user_func(self::$login, $params, $context);
    }

    public function logout($params, $context)
    {
        self::$calls[] = ["logout", $params, $context];
        return call_user_func(self::$logout, $params, $context);
    }
}

class RestTestRpcUserMgmt extends \OMV\Rpc\ServiceAbstract
{
    public static $getUser;
    public static $calls = [];

    public function getName()
    {
        return "UserMgmt";
    }

    public function initialize()
    {
        $this->registerMethod("getUser");
    }

    public function getUser($params, $context)
    {
        self::$calls[] = ["getUser", $params, $context];
        return call_user_func(self::$getUser, $params, $context);
    }
}

class test_openmediavault_rest_server extends \PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
        $_SERVER = [];
        RestTestRpcSession::$login = function () {};
        RestTestRpcSession::$logout = function () {
            return null;
        };
        RestTestRpcSession::$calls = [];
        RestTestRpcUserMgmt::$getUser = function () {
            return [];
        };
        RestTestRpcUserMgmt::$calls = [];
        $mngr = &\OMV\Rpc\ServiceManager::getInstance();
        $mngr->initializeServices();
    }

    private function authenticate(): void
    {
        $_SESSION = [
            "authenticated" => true,
            "username" => "root",
            "role" => OMV_ROLE_ADMINISTRATOR
        ];
    }

    private function createServer(): \OMV\Rest\Server
    {
        $routes = array_merge(
            (new \OMV\Rest\Resource\Session())->routes(),
            (new \OMV\Rest\Resource\UserMgmt())->routes()
        );
        return new \OMV\Rest\Server(new \OMV\Rest\Router($routes));
    }

    private function captureErrorLog(callable $callback): array
    {
        $oldLog = ini_get("error_log");
        $tmp = tempnam(sys_get_temp_dir(), "omvrest");
        ini_set("error_log", $tmp);
        try {
            $result = $callback();
        } finally {
            ini_set("error_log", $oldLog);
        }
        $logged = file_get_contents($tmp);
        unlink($tmp);
        return [$result, $logged];
    }

    private function createSimpleServer(array $routes): \OMV\Rest\Server
    {
        return new \OMV\Rest\Server(new \OMV\Rest\Router($routes));
    }

    public function testPublicRouteWithoutSession()
    {
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "POST", "/public", function (\OMV\Rest\Request $request) {
                    return $request->params();
                }, 200,
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "value" => ["type" => "string", "required" => true]
                    ]
                ],
                public: true
            )
        ]);
        $response = $server->execute(
            "POST",
            "/api/public",
            [],
            '{"value":"x"}'
        );
        $this->assertSame(200, $response['status']);
        $this->assertSame(["value" => "x"], $response['body']);
    }

    public function testProtectedRouteChecksAuthBeforeValidation()
    {
        $called = 0;
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "GET", "/protected/{name}",
                function () use (&$called) {
                    $called++;
                    return [];
                }, 200,
                pathParams: [
                    "name" => [
                        "type" => "string",
                        "format" => "username"
                    ]
                ]
            )
        ]);
        $response = $server->execute(
            "GET",
            "/api/protected/Bad%20Name",
            [],
            ""
        );
        $this->assertSame(401, $response['status']);
        $this->assertSame(401, $response['body']['error']['code']);
        $this->assertSame(0, $called);
    }

    public function testStatuses()
    {
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "GET", "/thing", function () {
                    return ["ok" => true];
                }, 200
            ),
            new \OMV\Rest\Route(
                "POST", "/thing", function () {
                    return ["id" => 1];
                }, 201
            ),
            new \OMV\Rest\Route(
                "DELETE", "/thing", function () {
                    return ["ignored" => true];
                }, 204
            )
        ]);
        $this->authenticate();
        $response = $server->execute("GET", "/api/thing", [], "");
        $this->assertSame(200, $response['status']);
        $this->assertSame(["ok" => true], $response['body']);
        $response = $server->execute("POST", "/api/thing", [], "");
        $this->assertSame(201, $response['status']);
        $this->assertSame(["id" => 1], $response['body']);
        $response = $server->execute("DELETE", "/api/thing", [], "");
        $this->assertSame(204, $response['status']);
        $this->assertArrayNotHasKey("body", $response);
    }

    public function testHead()
    {
        $called = 0;
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "GET", "/thing", function () use (&$called) {
                    $called++;
                    return ["ok" => true];
                }
            )
        ]);
        $this->authenticate();
        $response = $server->execute("HEAD", "/api/thing", [], "");
        $this->assertSame(200, $response['status']);
        $this->assertArrayNotHasKey("body", $response);
        $this->assertSame(1, $called);
        $response = $server->execute("HEAD", "/api/missing", [], "");
        $this->assertSame(404, $response['status']);
        $this->assertArrayNotHasKey("body", $response);
    }

    public function testErrorResponses()
    {
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "GET", "/forbidden", function () {
                    throw new \OMV\HttpErrorException(403, "Denied.");
                }
            ),
            new \OMV\Rest\Route(
                "GET", "/invalid", function () {
                    throw new \OMV\Rest\ValidationException([[
                        "loc" => "body.email",
                        "msg" => "The value is not an email."
                    ]]);
                }
            ),
            new \OMV\Rest\Route(
                "GET", "/boom", function () {
                    throw new \RuntimeException("secret");
                }
            )
        ]);
        $this->authenticate();
        $response = $server->execute("GET", "/api/forbidden", [], "");
        $this->assertSame(["error" => [
            "code" => 403,
            "message" => "Denied."
        ]], $response['body']);
        $response = $server->execute("GET", "/api/invalid", [], "");
        $this->assertSame(422, $response['status']);
        $this->assertSame(
            "body.email",
            $response['body']['error']['details'][0]['loc']
        );
        [$response, $logged] = $this->captureErrorLog(
            function () use ($server) {
                return $server->execute("GET", "/api/boom", [], "");
            }
        );
        $this->assertSame(500, $response['status']);
        $this->assertSame(["error" => [
            "code" => 500,
            "message" => "Internal Server Error"
        ]], $response['body']);
        $encoded = json_encode_safe($response['body']);
        $this->assertStringNotContainsString("secret", $encoded);
        $this->assertStringNotContainsString("trace", $encoded);
        $this->assertStringContainsString(
            "GET /api/boom (user=root): ",
            $logged
        );
        $this->assertStringContainsString("secret", $logged);
    }

    public function testErrorLogging()
    {
        unset($_SESSION);
        [$response, $logged] = $this->captureErrorLog(function () {
            return \OMV\Rest\Server::errorResponse(
                new \RuntimeException("early"),
                "post",
                "/api/session"
            );
        });
        $this->assertSame(500, $response['status']);
        $this->assertStringContainsString(
            "POST /api/session (user=-): ",
            $logged
        );

        // Server errors that are reported with their message are logged
        // too, client errors are not.
        [$response, $logged] = $this->captureErrorLog(function () {
            return \OMV\Rest\Server::errorResponse(
                new \OMV\Exception("The route already exists."),
                "GET",
                "/api/x"
            );
        });
        $this->assertSame(500, $response['status']);
        $this->assertSame(
            "The route already exists.",
            $response['body']['error']['message']
        );
        $this->assertStringContainsString(
            "The route already exists.",
            $logged
        );
        [$response, $logged] = $this->captureErrorLog(function () {
            return \OMV\Rest\Server::errorResponse(
                new \OMV\HttpErrorException(404, "Not found."),
                "GET",
                "/api/x"
            );
        });
        $this->assertSame(404, $response['status']);
        $this->assertSame("", $logged);
    }

    public function testNotFoundAndMethodNotAllowed()
    {
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "GET", "/only", function () {
                    return null;
                }
            )
        ]);
        $this->authenticate();
        $response = $server->execute("GET", "/api/missing", [], "");
        $this->assertSame(404, $response['status']);
        $this->assertSame("Not found.", $response['body']['error']['message']);
        $response = $server->execute("POST", "/api/only", [], "");
        $this->assertSame(405, $response['status']);
        $this->assertSame("GET, HEAD", $response['headers']['Allow']);
        $this->assertSame(405, $response['body']['error']['code']);
    }

    public function testInvalidRequestDoesNotInvokeHandler()
    {
        $called = 0;
        $server = $this->createSimpleServer([
            new \OMV\Rest\Route(
                "PUT", "/items/{id}", function () use (&$called) {
                    $called++;
                    return [];
                }, 200,
                pathParams: [
                    "id" => ["type" => "string"]
                ],
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "name" => ["type" => "string", "required" => true]
                    ]
                ]
            )
        ]);
        $this->authenticate();
        $response = $server->execute("PUT", "/api/items/1", [], "{}");
        $this->assertSame(422, $response['status']);
        $this->assertSame(
            "body.name",
            $response['body']['error']['details'][0]['loc']
        );
        $response = $server->execute("PUT", "/api/items/1", [], "{");
        $this->assertSame(400, $response['status']);
        $this->assertSame(0, $called);
    }

    public function testSessionLoginErrors()
    {
        $server = $this->createServer();
        RestTestRpcSession::$login = function () {
            throw new \OMV\HttpErrorException(
                400,
                "Incorrect username or password."
            );
        };
        $response = $server->execute(
            "POST",
            "/api/session",
            [],
            '{"username":"admin","password":"wrong"}'
        );
        $this->assertSame(401, $response['status']);
        $this->assertSame(
            "Incorrect username or password.",
            $response['body']['error']['message']
        );
        $this->assertArrayNotHasKey("details", $response['body']['error']);

        RestTestRpcSession::$calls = [];
        $this->authenticate();
        $response = $server->execute(
            "POST",
            "/api/session",
            [],
            '{"username":"admin","password":"secret"}'
        );
        $this->assertSame(409, $response['status']);
        $this->assertSame([], RestTestRpcSession::$calls);

        $_SESSION = [];
        RestTestRpcSession::$login = function () {
            throw new \OMV\HttpErrorException(
                429,
                "Too many failed verification attempts. ".
                "Please try again later."
            );
        };
        $response = $server->execute(
            "POST",
            "/api/session",
            [],
            '{"username":"admin","password":"secret"}'
        );
        $this->assertSame(429, $response['status']);
    }

    public function testSessionLoginSuccess()
    {
        $server = $this->createServer();
        RestTestRpcSession::$login = function ($params) {
            return [
                "status" => "authenticated",
                "username" => $params['username'],
                "permissions" => ["role" => "admin"],
                "sessionid" => "session-id"
            ];
        };
        $response = $server->execute(
            "POST",
            "/api/session",
            [],
            '{"username":"admin","password":"secret"}'
        );
        $this->assertSame(200, $response['status']);
        $this->assertSame("session-id", $response['body']['sessionid']);
        $this->assertCount(1, RestTestRpcSession::$calls);
    }

    public function testSessionLogout()
    {
        $server = $this->createServer();
        $response = $server->execute("DELETE", "/api/session", [], "");
        $this->assertSame(401, $response['status']);
        $this->assertSame([], RestTestRpcSession::$calls);

        $this->authenticate();
        $response = $server->execute("DELETE", "/api/session", [], "");
        $this->assertSame(204, $response['status']);
        $this->assertArrayNotHasKey("body", $response);
        $this->assertCount(1, RestTestRpcSession::$calls);
        $this->assertSame("logout", RestTestRpcSession::$calls[0][0]);
    }

    public function testUserMissingReturns404()
    {
        $server = $this->createServer();
        $this->authenticate();
        RestTestRpcUserMgmt::$getUser = function ($params) {
            throw new \OMV\HttpErrorException(
                500,
                sprintf("The user '%s' does not exist.", $params['name'])
            );
        };
        $response = $server->execute(
            "GET",
            "/api/users/no_such_user_omv_test",
            [],
            ""
        );
        $this->assertSame(404, $response['status']);
        $this->assertSame(
            "The user 'no_such_user_omv_test' does not exist.",
            $response['body']['error']['message']
        );
    }

    public function testUserErrorsPassThrough()
    {
        $server = $this->createServer();
        $this->authenticate();
        RestTestRpcUserMgmt::$getUser = function () {
            throw new \OMV\HttpErrorException(403, "Invalid context role.");
        };
        $response = $server->execute("GET", "/api/users/root", [], "");
        $this->assertSame(403, $response['status']);
        $this->assertSame(
            "Invalid context role.",
            $response['body']['error']['message']
        );

        RestTestRpcUserMgmt::$getUser = function () {
            throw new \OMV\HttpErrorException(500, "Internal failure.");
        };
        [$response, $logged] = $this->captureErrorLog(
            function () use ($server) {
                return $server->execute("GET", "/api/users/root", [], "");
            }
        );
        $this->assertSame(500, $response['status']);
        $this->assertSame(
            "Internal failure.",
            $response['body']['error']['message']
        );
        $this->assertStringContainsString("Internal failure.", $logged);
    }

    public function testUserSuccess()
    {
        $server = $this->createServer();
        $this->authenticate();
        RestTestRpcUserMgmt::$getUser = function ($params) {
            return ["name" => $params['name'], "uid" => 0];
        };
        $response = $server->execute("GET", "/api/users/root", [], "");
        $this->assertSame(200, $response['status']);
        $this->assertSame(
            ["name" => "root", "uid" => 0],
            $response['body']
        );
    }
}
