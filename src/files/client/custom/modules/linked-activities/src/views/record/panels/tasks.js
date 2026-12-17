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

import TasksPanelView from 'crm:views/record/panels/tasks';

/**
 * The Tasks panel, also listing the tasks linked to the record through custom many-to-many
 * relationships from Task. When the record's entity type has no such relationship, when the
 * user cannot read the fields involved, or when the administrator turned the display off, nothing
 * changes: the native list is loaded.
 */
class LinkedActivitiesTasksPanelView extends TasksPanelView {

    setup() {
        super.setup();

        if (this.getConfig().get('linkedActivitiesEnabled') === false || !this.hasLinkedTasks()) {
            return;
        }

        // The panel and its "View List" window load from this address. The server adds the
        // record's condition to their own filters, so the window's search cannot widen the list.
        this.url = `LinkedActivities/${encodeURIComponent(this.model.entityType)}/` +
            `${encodeURIComponent(this.model.id)}/tasks`;

        if (this.collection) {
            this.collection.url = this.url;
        }
    }

    /**
     * @private
     * @return {boolean}
     */
    hasLinkedTasks() {
        try {
            const entityType = this.model.entityType;

            /** @type {Object.<string, Object>} */
            const links = this.getMetadata().get(['entityDefs', 'Task', 'links']) || {};
            const attendeeLinks = Object.values(this.getMetadata().get(['scopes', 'Task', 'attendeeLinkMap']) || {});
            const forbidden = this.getAcl().getScopeForbiddenFieldList('Task', 'read') || [];

            // The native condition reads the parent, or the account for an account.
            if (forbidden.includes(entityType === 'Account' ? 'account' : 'parent')) {
                return false;
            }

            return Object.entries(links).some(([link, defs]) =>
                defs &&
                defs.type === 'hasMany' &&
                defs.relationName &&
                defs.entity === entityType &&
                defs.isCustom &&
                !defs.disabled &&
                !attendeeLinks.includes(link) &&
                !forbidden.includes(link)
            );
        } catch (e) {
            console.warn('Linked Activities: native Tasks panel kept.', e);

            return false;
        }
    }
}

export default LinkedActivitiesTasksPanelView;
