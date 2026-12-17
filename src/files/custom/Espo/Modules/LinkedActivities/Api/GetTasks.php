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

namespace Espo\Modules\LinkedActivities\Api;

use Espo\Core\Acl;
use Espo\Core\Acl\Table;
use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\SearchParamsFetcher;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\LinkedActivities\Tools\Options;
use Espo\Modules\LinkedActivities\Tools\Tasks\LinkedTaskFinder;
use Espo\ORM\EntityManager;

/**
 * GET LinkedActivities/{entityType}/{id}/tasks — the tasks of the record's Tasks panel,
 * the linked ones included. Takes the usual list parameters (select, order, primary filter,
 * where, offset, maxSize). Refused while the switch of Administration > Linked Activities is
 * off: the panel then loads the native list.
 */
class GetTasks implements Action
{
    public function __construct(
        private Acl $acl,
        private EntityManager $entityManager,
        private SearchParamsFetcher $searchParamsFetcher,
        private LinkedTaskFinder $finder,
        private Options $options,
    ) {}

    /**
     * @throws BadRequest
     * @throws Error
     * @throws Forbidden
     * @throws NotFound
     */
    public function process(Request $request): Response
    {
        if (!$this->options->isEnabled()) {
            throw new Forbidden("Linked Activities is turned off.");
        }

        $entityType = $request->getRouteParam('entityType');
        $id = $request->getRouteParam('id');

        if (!$entityType || !$id || !$this->entityManager->hasRepository($entityType)) {
            throw new BadRequest();
        }

        if (
            !$this->acl->checkScope($entityType, Table::ACTION_READ) ||
            !$this->acl->checkScope(Task::ENTITY_TYPE, Table::ACTION_READ)
        ) {
            throw new Forbidden();
        }

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound();
        }

        if (!$this->acl->check($entity, Table::ACTION_READ)) {
            throw new Forbidden();
        }

        $searchParams = $this->searchParamsFetcher->fetch($request);

        $collection = $this->finder->find($entity, $searchParams);

        return ResponseComposer::json($collection->toApiOutput());
    }
}
