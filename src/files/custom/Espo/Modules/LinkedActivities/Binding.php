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

namespace Espo\Modules\LinkedActivities;

use Espo\Core\Binding\Binder;
use Espo\Core\Binding\BindingProcessor;
use Espo\Modules\Crm\Tools\Activities\Service as CoreService;
use Espo\Modules\LinkedActivities\Tools\Activities\Compatibility;
use Espo\Modules\LinkedActivities\Tools\Activities\Service;

class Binding implements BindingProcessor
{
    public function process(Binder $binder): void
    {
        // When the core service changed in a way the override does not expect, the native
        // service is kept: the panels then show what they show without the extension.
        if (!Compatibility::isSupported()) {
            return;
        }

        $binder->bindImplementation(CoreService::class, Service::class);
    }
}
