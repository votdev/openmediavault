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

class test_openmediavault_rest_router extends \PHPUnit\Framework\TestCase
{
    private function createRouter(): \OMV\Rest\Router
    {
        return new \OMV\Rest\Router([
            new \OMV\Rest\Route(
                "GET", "/items", function () {}, 200,
                query: [
                    "start" => [
                        "type" => "integer",
                        "default" => 0
                    ],
                    "limit" => [
                        "type" => ["integer", "null"],
                        "default" => null
                    ],
                    "sortfield" => [
                        "type" => ["string", "null"],
                        "default" => null
                    ],
                    "sortdir" => [
                        "type" => ["string", "null"],
                        "default" => null,
                        "enum" => ["asc", "ASC", "desc", "DESC", null]
                    ],
                    "search" => [
                        "type" => ["string", "integer", "null"],
                        "default" => null
                    ],
                    "detail" => [
                        "type" => "string",
                        "default" => "basic",
                        "enum" => ["basic", "full"]
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "GET", "/users/{name}", function () {}, 200,
                pathParams: [
                    "name" => [
                        "type" => "string",
                        "format" => "username"
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "PUT", "/users/{name}", function () {}, 200,
                pathParams: [
                    "name" => [
                        "type" => "string",
                        "format" => "username"
                    ]
                ],
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "groups" => [
                            "type" => "array",
                            "items" => ["type" => "string"],
                            "required" => true
                        ],
                        "password" => ["type" => "string"],
                        "email" => [
                            "type" => "string",
                            "oneOf" => [[
                                "type" => "string",
                                "format" => "email"
                            ], [
                                "type" => "string",
                                "maxLength" => 0
                            ]],
                            "required" => true
                        ],
                        "comment" => ["type" => "string"],
                        "shell" => ["type" => "string"],
                        "disallowusermod" => [
                            "type" => "boolean",
                            "required" => true
                        ],
                        "sshpubkeys" => [
                            "type" => "array",
                            "items" => ["type" => "string"],
                            "required" => true
                        ]
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "POST", "/optional", function () {}, 200,
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "flag" => ["type" => "boolean"]
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "POST", "/nested", function () {}, 200,
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "nested" => [
                            "type" => "object",
                            "additionalProperties" => false,
                            "properties" => [
                                "value" => [
                                    "type" => "string",
                                    "required" => true
                                ]
                            ]
                        ]
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "GET", "/a/{x}/b", function () {}, 200
            ),
            new \OMV\Rest\Route(
                "DELETE", "/users/{name}", function () {}, 204,
                pathParams: [
                    "name" => [
                        "type" => "string",
                        "format" => "username"
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "POST", "/users/{name}", function () {}, 200,
                pathParams: [
                    "name" => [
                        "type" => "string",
                        "format" => "username"
                    ]
                ]
            ),
            new \OMV\Rest\Route(
                "GET", "/plain", function () {}, 200
            )
        ]);
    }

    private function createRequest(
        \OMV\Rest\Router $router,
        string $method,
        string $rawPath,
        array $query = [],
        string $rawBody = ""
    ): \OMV\Rest\Request {
        [$route, $pathParams] = $router->match($method, $rawPath);
        return $router->createRequest($route, $pathParams, $query, $rawBody);
    }

    private function assertValidationError(
        callable $callback,
        string $loc
    ): void {
        try {
            $callback();
            $this->fail("Expected a validation exception.");
        } catch (\OMV\Rest\ValidationException $e) {
            $this->assertSame(422, $e->getHttpStatusCode());
            $details = $e->getDetails();
            $this->assertNotEmpty($details);
            $this->assertSame($loc, $details[0]['loc']);
            $this->assertNotEmpty($details[0]['msg']);
        }
    }

    public function testResourceDiscovery()
    {
        $classes = get_declared_subclasses("\OMV\Rest\ResourceAbstract");
        $this->assertContains("OMV\Rest\Resource\Session", $classes);
        $this->assertContains("OMV\Rest\Resource\UserMgmt", $classes);
    }

    public function testResourceRoutes()
    {
        $session = new \OMV\Rest\Resource\Session();
        $routes = $session->routes();
        $this->assertCount(2, $routes);
        $this->assertSame("POST", $routes[0]->getMethod());
        $this->assertSame("/session", $routes[0]->getPath());
        $this->assertTrue($routes[0]->isPublic());
        $this->assertSame("DELETE", $routes[1]->getMethod());
        $this->assertSame(204, $routes[1]->getStatus());
        $this->assertFalse($routes[1]->isPublic());
        $usermgmt = new \OMV\Rest\Resource\UserMgmt();
        $routes = $usermgmt->routes();
        $this->assertCount(1, $routes);
        $this->assertSame("GET", $routes[0]->getMethod());
        $this->assertSame("/users/{name}", $routes[0]->getPath());
        $this->assertFalse($routes[0]->isPublic());
    }

    public function testMatch()
    {
        $router = $this->createRouter();
        [$route, $params] = $router->match("GET", "/api/users/alice");
        $this->assertSame("/users/{name}", $route->getPath());
        $this->assertSame(["name" => "alice"], $params);
        [$route, $params] = $router->match("get", "/api/users/alice");
        $this->assertSame("GET", $route->getMethod());
        // The query string is stripped before the router is called.
        try {
            $router->match("GET", "/api/items?x=1");
            $this->fail("Expected 404.");
        } catch (\OMV\HttpErrorException $e) {
            $this->assertSame(404, $e->getHttpStatusCode());
        }
    }

    public function testHeadMatchesGet()
    {
        $router = $this->createRouter();
        [$route, $params] = $router->match("HEAD", "/api/users/alice");
        $this->assertSame("GET", $route->getMethod());
        $this->assertSame(["name" => "alice"], $params);
    }

    public function testDuplicateRoutes()
    {
        $route = new \OMV\Rest\Route("GET", "/x", function () {});
        try {
            new \OMV\Rest\Router([$route, $route]);
            $this->fail("Expected duplicate route exception.");
        } catch (\OMV\Exception $e) {
            $this->assertStringContainsString(
                "The route already exists (method=GET, path=/x).",
                $e->getMessage()
            );
        }
        try {
            new \OMV\Rest\Router([
                new \OMV\Rest\Route("GET", "/x/{a}", function () {}),
                new \OMV\Rest\Route("GET", "/x/{b}", function () {})
            ]);
            $this->fail("Expected duplicate route exception.");
        } catch (\OMV\Exception $e) {
            $this->assertStringContainsString(
                "The route already exists (method=GET, path=/x/{b}).",
                $e->getMessage()
            );
        }
        new \OMV\Rest\Router([
            new \OMV\Rest\Route("GET", "/x/{a}", function () {}),
            new \OMV\Rest\Route("PUT", "/x/{a}", function () {})
        ]);
    }

    public function testNotFoundPaths()
    {
        $router = $this->createRouter();
        $paths = [
            "/api",
            "/api/",
            "/api/users/",
            "/api/users/alice/",
            "/api//users/alice",
            "/api/nope",
            "/other/users/alice"
        ];
        foreach ($paths as $path) {
            try {
                $router->match("GET", $path);
                $this->fail("Path should not match: " . $path);
            } catch (\OMV\HttpErrorException $e) {
                $this->assertSame(
                    404,
                    $e->getHttpStatusCode(),
                    "Wrong status for path: " . $path
                );
            }
        }
    }

    public function testMethodNotAllowed()
    {
        $router = $this->createRouter();
        try {
            $router->match("POST", "/api/items");
            $this->fail("Expected 405.");
        } catch (\OMV\HttpErrorException $e) {
            $this->assertSame(405, $e->getHttpStatusCode());
        }
        $this->assertSame(
            ["GET", "HEAD"],
            $router->getAllowedMethods("/api/items")
        );
        $this->assertSame(
            ["DELETE", "GET", "HEAD", "POST", "PUT"],
            $router->getAllowedMethods("/api/users/alice")
        );
        $this->assertSame([], $router->getAllowedMethods("/api/unknown"));
    }

    public function testQueryDefaultsAndCoercion()
    {
        $router = $this->createRouter();
        $request = $this->createRequest($router, "GET", "/api/items");
        $this->assertSame([
            "start" => 0,
            "limit" => null,
            "sortfield" => null,
            "sortdir" => null,
            "search" => null,
            "detail" => "basic"
        ], $request->params());
        $request = $this->createRequest(
            $router,
            "GET",
            "/api/items",
            [
                "start" => "5",
                "limit" => "10",
                "sortfield" => "name",
                "sortdir" => "ASC",
                "search" => "5",
                "detail" => "full",
                "unknown" => "ignored"
            ]
        );
        $params = $request->params();
        $this->assertSame(5, $params['start']);
        $this->assertSame(10, $params['limit']);
        $this->assertSame("name", $params['sortfield']);
        $this->assertSame("ASC", $params['sortdir']);
        $this->assertSame("5", $params['search']);
        $this->assertSame("full", $params['detail']);
        $this->assertArrayNotHasKey("unknown", $params);
    }

    public function testQueryValidationErrors()
    {
        $router = $this->createRouter();
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "GET",
                "/api/items",
                ["start" => "abc"]
            );
        }, "query.start");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "GET",
                "/api/items",
                ["start" => ["5"]]
            );
        }, "query.start");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "GET",
                "/api/items",
                ["detail" => "bad"]
            );
        }, "query.detail");
    }

    public function testPathValidation()
    {
        $router = $this->createRouter();
        $this->assertValidationError(function () use ($router) {
            $this->createRequest($router, "GET", "/api/users/Bad%20Name");
        }, "path.name");
        $request = $this->createRequest($router, "GET", "/api/users/alice");
        $this->assertSame(["name" => "alice"], $request->params());
    }

    public function testEncodedSlashStaysOneSegment()
    {
        $router = $this->createRouter();
        $request = $this->createRequest(
            $router,
            "GET",
            "/api/a/foo%2Fbar/b"
        );
        $this->assertSame(["x" => "foo/bar"], $request->params());
        $this->assertValidationError(function () use ($router) {
            $this->createRequest($router, "GET", "/api/users/a%2Fb");
        }, "path.name");
    }

    public function testBodyValidation()
    {
        $router = $this->createRouter();
        $body = json_encode_safe([
            "groups" => ["users"],
            "email" => "alice@example.com",
            "disallowusermod" => false,
            "sshpubkeys" => []
        ]);
        $request = $this->createRequest(
            $router,
            "PUT",
            "/api/users/alice",
            [],
            $body
        );
        $params = $request->params();
        $this->assertSame("alice", $params['name']);
        $this->assertSame(["users"], $params['groups']);
        $this->assertSame("alice@example.com", $params['email']);
        $this->assertFalse($params['disallowusermod']);
        $this->assertSame([], $params['sshpubkeys']);
        $this->assertArrayNotHasKey("password", $params);

        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "PUT",
                "/api/users/alice",
                [],
                json_encode_safe([
                    "groups" => [],
                    "disallowusermod" => false,
                    "sshpubkeys" => []
                ])
            );
        }, "body.email");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "PUT",
                "/api/users/alice",
                [],
                json_encode_safe([
                    "name" => "alice",
                    "groups" => [],
                    "email" => "",
                    "disallowusermod" => false,
                    "sshpubkeys" => []
                ])
            );
        }, "body.name");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "PUT",
                "/api/users/alice",
                [],
                json_encode_safe([
                    "uid" => 1000,
                    "groups" => [],
                    "email" => "",
                    "disallowusermod" => false,
                    "sshpubkeys" => []
                ])
            );
        }, "body.uid");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "PUT",
                "/api/users/alice",
                [],
                json_encode_safe([
                    "groups" => [],
                    "email" => "not-an-email",
                    "disallowusermod" => false,
                    "sshpubkeys" => []
                ])
            );
        }, "body.email");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "PUT",
                "/api/users/alice",
                [],
                json_encode_safe([
                    "groups" => [],
                    "email" => "",
                    "disallowusermod" => "no",
                    "sshpubkeys" => []
                ])
            );
        }, "body.disallowusermod");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "PUT",
                "/api/users/alice",
                [],
                json_encode_safe([
                    "groups" => [],
                    "email" => "",
                    "disallowusermod" => false,
                    "sshpubkeys" => [],
                    "comment" => "ok",
                    "unknown" => true
                ])
            );
        }, "body.unknown");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "POST",
                "/api/nested",
                [],
                '{"nested":{"value":"x","bad":1}}'
            );
        }, "body.nested.bad");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "POST",
                "/api/nested",
                [],
                '{"nested":{}}'
            );
        }, "body.nested.value");
    }

    public function testBodyParsing()
    {
        $router = $this->createRouter();
        $this->assertValidationError(function () use ($router) {
            $this->createRequest($router, "PUT", "/api/users/alice");
        }, "body.groups");
        $request = $this->createRequest($router, "POST", "/api/optional");
        $this->assertSame([], $request->params());
        $request = $this->createRequest(
            $router,
            "POST",
            "/api/optional",
            [],
            '{"flag":true}'
        );
        $this->assertSame(["flag" => true], $request->params());
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "POST",
                "/api/optional",
                [],
                "[]"
            );
        }, "body");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "POST",
                "/api/optional",
                [],
                '"text"'
            );
        }, "body");
        try {
            $this->createRequest(
                $router,
                "POST",
                "/api/optional",
                [],
                "{"
            );
            $this->fail("Expected 400.");
        } catch (\OMV\HttpErrorException $e) {
            $this->assertSame(400, $e->getHttpStatusCode());
        }
        $request = $this->createRequest(
            $router,
            "GET",
            "/api/plain",
            [],
            "not json"
        );
        $this->assertSame([], $request->params());
    }

    public function testSessionSchemas()
    {
        $router = new \OMV\Rest\Router(
            (new \OMV\Rest\Resource\Session())->routes()
        );
        $this->assertValidationError(function () use ($router) {
            $this->createRequest($router, "POST", "/api/session", [], "{}");
        }, "body.username");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "POST",
                "/api/session",
                [],
                '{"username":"admin","password":"x","extra":1}'
            );
        }, "body.extra");
        $this->assertValidationError(function () use ($router) {
            $this->createRequest(
                $router,
                "POST",
                "/api/session",
                [],
                '{"username":"ad min","password":"x"}'
            );
        }, "body.username");
        $request = $this->createRequest(
            $router,
            "POST",
            "/api/session",
            [],
            '{"username":"admin","password":"secret"}'
        );
        $this->assertSame([
            "username" => "admin",
            "password" => "secret"
        ], $request->params());
        $request = $this->createRequest(
            $router,
            "DELETE",
            "/api/session",
            [],
            "not json"
        );
        $this->assertSame([], $request->params());
    }
}
