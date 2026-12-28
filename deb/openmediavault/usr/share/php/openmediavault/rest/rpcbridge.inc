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
 * Thin bridge for REST handlers that call RPC methods during migration.
 * @ingroup api
 */
class RpcBridge
{
    public static function call(
        string $service,
        string $method,
        array $params = []
    ) {
        $session = &\OMV\Session::getInstance();
        $rpcServiceMngr = &\OMV\Rpc\ServiceManager::getInstance();
        if (false === $rpcServiceMngr->getService($service)) {
            $session->validateAuthentication();
            $session->validateUser();
            if (PHP_SESSION_ACTIVE === session_status()) {
                $session->commit();
            }
        }
        $context = \OMV\Rpc\Rpc::createContext(
            $session->getUsername(),
            $session->getRole(),
            ["entrypoint" => "rest"]
        );
        return \OMV\Rpc\Rpc::call(
            $service,
            $method,
            $params,
            $context,
            \OMV\Rpc\Rpc::MODE_LOCAL | \OMV\Rpc\Rpc::MODE_REMOTE
        );
    }
}
