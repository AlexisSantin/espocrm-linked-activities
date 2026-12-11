<?php
/************************************************************************
 * This file is part of Linked Activities for EspoCRM.
 *
 * Copyright (C) 2026 Alexis SANTIN
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 ************************************************************************/

namespace Espo\Modules\LinkedActivities\Tools\Activities;

use Espo\Modules\Crm\Tools\Activities\Service as CoreService;
use Espo\ORM\Entity;
use ReflectionClass;
use ReflectionNamedType;
use Throwable;

/**
 * Checks that the core activities service still has the method that {@see Service} overrides,
 * with the same signature. Loading a subclass whose override no longer matches is a fatal error,
 * so the extension stays inactive when anything differs.
 */
final class Compatibility
{
    private const METHOD = 'getActivitiesQuery';

    /** Parameter types of the overridden method, and whether each one is optional. */
    private const PARAMETERS = [
        [Entity::class, false],
        ['string', false],
        ['array', true],
    ];

    /** Members that the subclass declares and that the core class must not declare. */
    private const OWN_METHODS = ['setInjectableFactory'];

    private static ?bool $supported = null;

    public static function isSupported(): bool
    {
        return self::$supported ??= self::check();
    }

    private static function check(): bool
    {
        try {
            if (!class_exists(CoreService::class)) {
                return false;
            }

            $class = new ReflectionClass(CoreService::class);

            if ($class->isFinal() || !$class->hasMethod(self::METHOD)) {
                return false;
            }

            foreach (self::OWN_METHODS as $name) {
                if ($class->hasMethod($name)) {
                    return false;
                }
            }

            $method = $class->getMethod(self::METHOD);

            if (
                !$method->isProtected() ||
                $method->isFinal() ||
                $method->isStatic() ||
                $method->isAbstract() ||
                $method->hasReturnType()
            ) {
                return false;
            }

            $parameters = $method->getParameters();

            if (count($parameters) !== count(self::PARAMETERS)) {
                return false;
            }

            foreach ($parameters as $i => $parameter) {
                [$typeName, $isOptional] = self::PARAMETERS[$i];

                $type = $parameter->getType();

                if (
                    !$type instanceof ReflectionNamedType ||
                    $type->getName() !== $typeName ||
                    $type->allowsNull() ||
                    $parameter->isOptional() !== $isOptional ||
                    $parameter->isPassedByReference() ||
                    $parameter->isVariadic()
                ) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
