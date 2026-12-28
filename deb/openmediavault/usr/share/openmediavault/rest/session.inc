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

namespace OMV\Rest\Resource;

require_once("openmediavault/functions.inc");

use OMV\Rest\Request;
use OMV\Rest\Route;
use OMV\Rest\RpcBridge;

/**
 * Session resource.
 * @ingroup api
 */
final class Session extends \OMV\Rest\ResourceAbstract
{
    public function routes(): array
    {
        return [
            new Route(
                "POST", "/session", [$this, "login"], 200,
                body: [
                    "type" => "object",
                    "additionalProperties" => false,
                    "properties" => [
                        "username" => [
                            "type" => "string",
                            "format" => "username",
                            "required" => true
                        ],
                        "password" => [
                            "type" => "string",
                            "format" => "no-multi-line",
                            "required" => true
                        ]
                    ]
                ],
                public: true
            ),
            new Route(
                "DELETE", "/session", [$this, "logout"], 204
            )
        ];
    }

    public function login(Request $request): array
    {
        $params = $request->params();
        $session = &\OMV\Session::getInstance();
        if ($session->isAuthenticated() &&
          $session->getUsername() !== $params['username']) {
            throw new \OMV\HttpErrorException(
                409,
                "Another user is already authenticated."
            );
        }
        try {
            return RpcBridge::call("Session", "login", $params);
        } catch (\OMV\BaseException $e) {
            if (400 === $e->getHttpStatusCode()) {
                throw new \OMV\HttpErrorException(401, $e->getMessage());
            }
            throw $e;
        }
    }

    public function logout(Request $request): mixed
    {
        return RpcBridge::call("Session", "logout", []);
    }
}
