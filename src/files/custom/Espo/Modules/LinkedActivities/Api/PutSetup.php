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

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Entities\User;
use Espo\Modules\LinkedActivities\Tools\Options;
use Espo\Modules\LinkedActivities\Tools\Setup\SetupService;
use stdClass;

/**
 * PUT LinkedActivities/setup — for administrators: creates and removes the relationships so
 * that the activities can be linked to the given entity types. Body: {"links": {"Meeting":
 * ["COrganisation", "Opportunity"], ...}, "hidden": ["Account"], "enabled": true}. An activity
 * left out keeps its relationships; "hidden", the rows not shown on the page, and "enabled",
 * whether the panels show the linked activities, are optional.
 */
class PutSetup implements Action
{
    public function __construct(
        private User $user,
        private SetupService $setupService,
        private Options $options,
    ) {}

    public function process(Request $request): Response
    {
        if (!$this->user->isAdmin()) {
            throw new Forbidden();
        }

        $body = $request->getParsedBody();
        $links = $body->links ?? null;
        $hidden = $body->hidden ?? null;
        $enabled = $body->enabled ?? null;

        if ($links === null && $hidden === null && $enabled === null) {
            throw new BadRequest("No links.");
        }

        if ($enabled !== null && !is_bool($enabled)) {
            throw new BadRequest("Bad enabled.");
        }

        if ($links !== null && !$links instanceof stdClass) {
            throw new BadRequest("Bad links.");
        }

        if ($hidden !== null) {
            if (!is_array($hidden)) {
                throw new BadRequest("Bad hidden list.");
            }

            $this->setupService->validateHiddenList($hidden);
        }

        $wanted = [];

        foreach (get_object_vars($links ?? new stdClass()) as $sourceType => $list) {
            if (!is_array($list) || array_filter($list, fn ($item) => !is_string($item)) !== []) {
                throw new BadRequest("Bad links.");
            }

            $wanted[(string) $sourceType] = $list;
        }

        if ($wanted !== []) {
            $this->setupService->apply($wanted);
        }

        if ($hidden !== null) {
            /** @var string[] $hidden */
            $this->setupService->setHiddenList($hidden);
        }

        if ($enabled !== null) {
            $this->options->setEnabled($enabled);
        }

        return ResponseComposer::json($this->setupService->getState());
    }
}
