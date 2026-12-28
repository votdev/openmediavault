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
 * User management resource.
 * @ingroup api
 */
final class UserMgmt extends \OMV\Rest\ResourceAbstract
{
    public function routes(): array
    {
        return [
            new Route(
                "GET", "/users/{name}", [$this, "getUser"], 200,
                pathParams: [
                    "name" => [
                        "type" => "string",
                        "format" => "username"
                    ]
                ]
            )
        ];
    }

    public function getUser(Request $request): array
    {
        $params = $request->params();
        return $this->getExistingUser($params['name']);
    }

    private function getExistingUser(string $name): array
    {
        try {
            return RpcBridge::call("UserMgmt", "getUser", [
                "name" => $name
            ]);
        } catch (\OMV\BaseException $e) {
            if (500 === $e->getHttpStatusCode()) {
                $user = new \OMV\System\User($name);
                if (false === $user->exists()) {
                    throw new \OMV\HttpErrorException(
                        404,
                        "The user '%s' does not exist.",
                        $name
                    );
                }
            }
            throw $e;
        }
    }
}
