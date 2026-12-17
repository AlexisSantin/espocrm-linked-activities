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

use Espo\Core\Di\InjectableFactoryAware;
use Espo\Core\InjectableFactory;
use Espo\Modules\Crm\Tools\Activities\Service as CoreService;
use Espo\Modules\LinkedActivities\Tools\Options;
use Espo\ORM\Entity;
use Espo\ORM\Query\Select;

/**
 * The core activities service, with the activities linked to the record through custom
 * many-to-many relationships added to what the Activities and History panels show.
 *
 * Bound in place of the core service by the module's Binding, only when {@see Compatibility}
 * confirms the overridden method. The constructor is the core one: the own dependencies come
 * through the setter, so a change of the core constructor does not break this class. With the
 * switch of Administration > Linked Activities off, the panels show what the core shows.
 */
class Service extends CoreService implements InjectableFactoryAware
{
    private ?InjectableFactory $linkedActivitiesInjectableFactory = null;
    private ?LinkedQueryBuilder $linkedQueryBuilder = null;

    public function setInjectableFactory(InjectableFactory $injectableFactory): void
    {
        $this->linkedActivitiesInjectableFactory = $injectableFactory;
    }

    /**
     * @param string[] $statusList
     * @return Select|Select[]
     */
    protected function getActivitiesQuery(Entity $entity, string $scope, array $statusList = [])
    {
        $queries = parent::getActivitiesQuery($entity, $scope, $statusList);

        $builder = $this->getLinkedQueryBuilder();

        if (!$builder || !$this->isEnabled()) {
            return $queries;
        }

        return $builder->addLinkedQueries($queries, $entity, $scope, $statusList);
    }

    private function isEnabled(): bool
    {
        return !$this->linkedActivitiesInjectableFactory ||
            $this->linkedActivitiesInjectableFactory->create(Options::class)->isEnabled();
    }

    private function getLinkedQueryBuilder(): ?LinkedQueryBuilder
    {
        if (!$this->linkedQueryBuilder && $this->linkedActivitiesInjectableFactory) {
            $this->linkedQueryBuilder = $this->linkedActivitiesInjectableFactory->create(LinkedQueryBuilder::class);
        }

        return $this->linkedQueryBuilder;
    }
}
