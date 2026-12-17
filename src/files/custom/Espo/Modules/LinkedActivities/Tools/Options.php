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

namespace Espo\Modules\LinkedActivities\Tools;

use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;

/**
 * The switch of Administration > Linked Activities: whether the records' Activities, History
 * and Tasks panels show the activities linked through the relationships. It does not touch the
 * relationships, the fields or the "Linked cases" panel. Never saved means on.
 */
class Options
{
    public const ENABLED = 'linkedActivitiesEnabled';

    public function __construct(
        private Config $config,
        private InjectableFactory $injectableFactory,
    ) {}

    public function isEnabled(): bool
    {
        return $this->config->get(self::ENABLED) !== false;
    }

    public function setEnabled(bool $enabled): void
    {
        if ($this->config->get(self::ENABLED) === $enabled) {
            return;
        }

        $configWriter = $this->injectableFactory->create(ConfigWriter::class);

        $configWriter->set(self::ENABLED, $enabled);
        $configWriter->save();
    }
}
