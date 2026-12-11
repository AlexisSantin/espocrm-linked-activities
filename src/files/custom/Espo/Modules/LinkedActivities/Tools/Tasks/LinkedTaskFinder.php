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

namespace Espo\Modules\LinkedActivities\Tools\Tasks;

use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Record\Collection as RecordCollection;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Select\SearchParams;
use Espo\Core\Select\Where\Item as WhereItem;
use Espo\Modules\Crm\Entities\Account;
use Espo\Modules\Crm\Entities\Task;
use Espo\Modules\LinkedActivities\Tools\LinkProvider;
use Espo\ORM\Entity;

/**
 * The tasks of a record's Tasks panel: the ones EspoCRM lists there (the record is their parent,
 * or, for an account, their account), and the ones linked to the record through custom
 * many-to-many relationships.
 *
 * The search goes through the Task record service, like any list of tasks: access control,
 * the filters of the panel (actual, completed) and the search of the "View List" window apply.
 */
class LinkedTaskFinder
{
    public function __construct(
        private ServiceContainer $recordServiceContainer,
        private LinkProvider $linkProvider,
    ) {}

    /**
     * @return RecordCollection<Entity>
     * @throws BadRequest
     * @throws Error
     * @throws Forbidden
     */
    public function find(Entity $entity, SearchParams $searchParams): RecordCollection
    {
        $id = $entity->getId();
        $entityType = $entity->getEntityType();

        $itemList = [$this->getNativeItem($entityType, $id)];

        foreach ($this->linkProvider->getLinkList(Task::ENTITY_TYPE, $entityType) as $link) {
            $itemList[] = [
                'type' => 'linkedWith',
                'attribute' => $link,
                'value' => [$id],
            ];
        }

        $where = WhereItem::fromRaw([
            'type' => 'or',
            'value' => $itemList,
        ]);

        /** @var RecordCollection<Entity> */
        return $this->recordServiceContainer
            ->get(Task::ENTITY_TYPE)
            ->find($searchParams->withWhereAdded($where));
    }

    /**
     * What the native panel lists: the `tasksPrimary` link of an account, the `tasks` link
     * (children through the parent field) of any other record.
     *
     * @return array<string, mixed>
     */
    private function getNativeItem(string $entityType, string $id): array
    {
        if ($entityType === Account::ENTITY_TYPE) {
            return [
                'type' => 'equals',
                'attribute' => 'accountId',
                'value' => $id,
            ];
        }

        return [
            'type' => 'and',
            'value' => [
                [
                    'type' => 'equals',
                    'attribute' => 'parentType',
                    'value' => $entityType,
                ],
                [
                    'type' => 'equals',
                    'attribute' => 'parentId',
                    'value' => $id,
                ],
            ],
        ];
    }
}
