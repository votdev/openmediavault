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
 * Schema validation for REST requests. Reports field errors as validation
 * exception and rejects unknown properties when configured.
 * @ingroup api
 */
class Schema extends \OMV\DataModel\Schema
{
    /**
     * Validate the given value as root object with the given path prefix,
     * e.g. `body`, `query` or `path`.
     * @param value The value to validate.
     * @param prefix The path prefix of the validation errors.
     * @return void
     * @throw ValidationException
     */
    public function validateRoot($value, string $prefix): void
    {
        try {
            $this->validateType($value, $this->getAssoc(), $prefix);
        } catch (\OMV\Json\SchemaValidationException $e) {
            $message = $e->getMessage();
            $pos = strpos($message, ": ");
            if (false === $pos) {
                $loc = $prefix;
                $msg = $message;
            } else {
                $loc = substr($message, 0, $pos);
                $msg = substr($message, $pos + 2);
            }
            throw new ValidationException([[
                "loc" => $loc,
                "msg" => $msg
            ]]);
        }
    }

    protected function checkProperties($value, $schema, $name)
    {
        if (!isset($schema['properties'])) {
            parent::checkProperties($value, $schema, $name);
            return;
        }
        $valueProps = is_object($value) ? get_object_vars($value) :
            (is_array($value) ? $value : []);
        if (isset($schema['additionalProperties']) &&
          false === $schema['additionalProperties']) {
            foreach ($valueProps as $propk => $propv) {
                if (!array_key_exists($propk, $schema['properties'])) {
                    throw new \OMV\Json\SchemaValidationException(
                        "%s: Unknown property.",
                        $this->buildPath($name, $propk)
                    );
                }
            }
        }
        foreach ($schema['properties'] as $propk => $propv) {
            if (!array_key_exists($propk, $valueProps) &&
              isset($propv['required']) && true === $propv['required']) {
                throw new \OMV\Json\SchemaValidationException(
                    "%s: Missing required property.",
                    $this->buildPath($name, $propk)
                );
            }
        }
        parent::checkProperties($value, $schema, $name);
    }

    private function buildPath($name, $property): string
    {
        return empty($name) ? $property : $name . "." . $property;
    }
}
