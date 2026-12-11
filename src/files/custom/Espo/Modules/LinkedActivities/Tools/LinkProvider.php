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

use Espo\Core\Acl;
use Espo\Core\Utils\Metadata;
use Espo\ORM\Entity;

/**
 * Finds the relationships through which activities are linked to records: the custom
 * many-to-many links from an activity entity type (Meeting, Call, Task) to the record's entity
 * type, created in the Entity Manager. The attendee links of meetings and calls are left out.
 *
 * A link whose field is hidden from the current user by field-level security is left out too,
 * so that no list reveals a link the user cannot see.
 */
class LinkProvider
{
    public function __construct(
        private Metadata $metadata,
        private Acl $acl,
    ) {}

    /**
     * @return string[]
     */
    public function getLinkList(string $activityType, string $entityType): array
    {
        /** @var array<string, mixed> $links */
        $links = $this->metadata->get(['entityDefs', $activityType, 'links']) ?? [];

        /** @var string[] $attendeeLinkList */
        $attendeeLinkList = array_values($this->metadata->get(['scopes', $activityType, 'attendeeLinkMap']) ?? []);

        $list = [];

        foreach ($links as $link => $defs) {
            if (
                !is_string($link) ||
                !is_array($defs) ||
                ($defs['type'] ?? null) !== Entity::HAS_MANY ||
                empty($defs['relationName']) ||
                ($defs['entity'] ?? null) !== $entityType ||
                empty($defs['isCustom']) ||
                !empty($defs['disabled']) ||
                in_array($link, $attendeeLinkList, true)
            ) {
                continue;
            }

            if (!$this->acl->checkField($activityType, $link)) {
                continue;
            }

            $list[] = $link;
        }

        return $list;
    }
}
