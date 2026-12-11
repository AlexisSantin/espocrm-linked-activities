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

use Espo\Core\Select\SelectBuilderFactory;
use Espo\Core\Utils\Log;
use Espo\Entities\User;
use Espo\Modules\Crm\Entities\Call;
use Espo\Modules\Crm\Entities\Meeting;
use Espo\Modules\LinkedActivities\Tools\LinkProvider;
use Espo\ORM\Entity;
use Espo\ORM\Query\Select;
use Throwable;

/**
 * Builds the queries of the activities linked to a record through custom many-to-many
 * relationships, next to the ones the core builds from the parent and the attendees.
 *
 * Every query starts from the activity entity with strict access control, like the core ones:
 * a user only gets the meetings and calls they are allowed to read. The relationships come from
 * {@see LinkProvider}, which leaves out those hidden from the user by field-level security.
 */
class LinkedQueryBuilder
{
    /** Activity entity types whose linked records are added. */
    private const SCOPE_LIST = [
        Meeting::ENTITY_TYPE,
        Call::ENTITY_TYPE,
    ];

    public function __construct(
        private LinkProvider $linkProvider,
        private SelectBuilderFactory $selectBuilderFactory,
        private Log $log,
    ) {}

    /**
     * @param mixed $queries What the core built for the record and the activity type:
     *   a query or a list of queries.
     * @param string[] $statusList
     * @return mixed The same queries, followed by the linked ones; unchanged when there are none.
     */
    public function addLinkedQueries(mixed $queries, Entity $entity, string $scope, array $statusList): mixed
    {
        if (
            !in_array($scope, self::SCOPE_LIST, true) ||
            $entity->getEntityType() === User::ENTITY_TYPE ||
            !$entity->hasId()
        ) {
            return $queries;
        }

        $queryList = is_array($queries) ? array_values($queries) : [$queries];

        if ($queryList === []) {
            return $queries;
        }

        foreach ($queryList as $query) {
            if (!$query instanceof Select) {
                return $queries;
            }
        }

        try {
            $linkList = $this->linkProvider->getLinkList($scope, $entity->getEntityType());

            if ($linkList === []) {
                return $queries;
            }

            /** @var Select $base */
            $base = $queryList[0];

            foreach ($linkList as $link) {
                $queryList[] = $this->buildQuery($base, $scope, $link, $entity->getId(), $statusList);
            }
        } catch (Throwable $e) {
            $this->log->warning(
                "Linked Activities: the {$scope} records linked to {$entity->getEntityType()} " .
                "could not be added: " . $e->getMessage(),
                ['exception' => $e]
            );

            return $queries;
        }

        return $queryList;
    }

    /**
     * Same columns as the core query, so that the union of all the activity types stays valid.
     *
     * @param string[] $statusList
     */
    private function buildQuery(Select $base, string $scope, string $link, string $id, array $statusList): Select
    {
        $builder = $this->selectBuilderFactory
            ->create()
            ->from($scope)
            ->withStrictAccessControl()
            ->buildQueryBuilder()
            ->select($base->getSelect())
            ->join($link)
            ->where([$link . '.id' => $id]);

        if ($statusList !== []) {
            $builder->where(['status' => $statusList]);
        }

        return $builder->build();
    }
}
