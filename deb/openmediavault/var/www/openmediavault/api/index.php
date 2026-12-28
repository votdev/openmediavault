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
try {
    require_once("openmediavault/autoloader.inc");
    require_once("openmediavault/env.inc");
    require_once("openmediavault/functions.inc");

    // Only accept requests that may have a body with the content type
    // `application/json`. See rpc.php for the reasoning.
    if (in_array(
        \OMV\Rest\Server::getRequestMethod(),
        ["POST", "PUT", "PATCH"],
        true
    )) {
        $contentType = strtolower(trim(explode(
            ";",
            array_value($_SERVER, "CONTENT_TYPE", "")
        )[0]));
        if ("application/json" !== $contentType) {
            throw new \OMV\HttpErrorException(
                415,
                "The content type must be 'application/json'."
            );
        }
    }

    // Load and initialize the RPC services that are not handled by the
    // engine daemon.
    $directory = build_path(DIRECTORY_SEPARATOR, \OMV\Environment::get(
        "OMV_DOCUMENTROOT_DIR"
    ), "rpc");
    foreach (listdir($directory, "inc") as $path) {
        require_once $path;
    }
    $rpcServiceMngr = &\OMV\Rpc\ServiceManager::getInstance();
    $rpcServiceMngr->initializeServices();

    // Initialize the data models.
    $modelMngr = \OMV\DataModel\Manager::getInstance();
    $modelMngr->load();

    // Load and collect the REST resources.
    $directory = \OMV\Environment::get("OMV_REST_DIR");
    foreach (listdir($directory, "inc") as $path) {
        require_once $path;
    }
    $routes = [];
    foreach (get_declared_subclasses("\OMV\Rest\ResourceAbstract") as $class) {
        $resource = new $class();
        $routes = array_merge($routes, $resource->routes());
    }

    $session = &\OMV\Session::getInstance();
    $session->start();

    $server = new \OMV\Rest\Server(new \OMV\Rest\Router($routes));
    $server->handle();
} catch (\Throwable $e) {
    \OMV\Rest\Server::sendError($e);
}
