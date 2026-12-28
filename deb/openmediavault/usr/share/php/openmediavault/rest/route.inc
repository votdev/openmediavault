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

/**
 * The metadata of a REST route.
 * @ingroup api
 */
final class Route
{
    private $method;
    private $path;
    private $handler;
    private $status;
    private $query;
    private $pathParams;
    private $body;
    private $public;

    /**
     * Constructor
     * @param method The HTTP method.
     * @param path The resource path, e.g. `/users/{name}`.
     * @param handler The callable that handles the request.
     * @param status The HTTP status code of a successful response.
     * @param query The query parameter declarations.
     * @param pathParams The path parameter declarations.
     * @param body The JSON schema of the request body.
     * @param public Set to TRUE if the route does not require an
     *   authenticated session.
     */
    public function __construct(
        string $method,
        string $path,
        callable $handler,
        int $status = 200,
        array $query = [],
        array $pathParams = [],
        ?array $body = null,
        bool $public = false
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->handler = $handler;
        $this->status = $status;
        $this->query = $query;
        $this->pathParams = $pathParams;
        $this->body = $body;
        $this->public = $public;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getHandler(): callable
    {
        return $this->handler;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getQuery(): array
    {
        return $this->query;
    }

    public function getPathParams(): array
    {
        return $this->pathParams;
    }

    public function getBody(): ?array
    {
        return $this->body;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }
}
