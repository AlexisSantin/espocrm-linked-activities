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


namespace Espo\Modules\LinkedActivities\Tools\Setup;

use Espo\Core\DataManager;

/**
 * Given to the Link Manager so that creating several relationships rebuilds the instance once,
 * at the end, instead of once per relationship: a full rebuild compares the schema of every
 * table and can take long on a large instance.
 */
class DeferredDataManager extends DataManager
{
    private bool $rebuildRequested = false;

    public function rebuild(?array $entityTypeList = null): void
    {
        $this->rebuildRequested = true;
    }

    public function isRebuildRequested(): bool
    {
        return $this->rebuildRequested;
    }
}
