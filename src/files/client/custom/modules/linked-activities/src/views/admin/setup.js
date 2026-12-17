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

import MainView from 'views/main';

/**
 * Administration page: which records each kind of activity can be linked to. Saving creates
 * and removes the relationships on the server.
 */
export default class LinkedActivitiesSetupView extends MainView {

    // language=Handlebars
    templateContent = `
        <div class="header page-header">{{{header}}}</div>
        <div class="record linked-activities-setup">
            <div class="detail-button-container button-container record-buttons clearfix">
                <div class="btn-group actions-btn-group" role="group">
                    <button class="btn btn-primary btn-xs-wide" data-action="save" disabled
                    >{{translate 'Save'}}</button>
                    <button class="btn btn-default btn-xs-wide" data-action="cancel" disabled
                    >{{translate 'Cancel'}}</button>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-body">
                    <label class="linked-activities-enabled" style="display: flex; gap: 10px; align-items: flex-start; font-weight: normal; margin: 0;">
                        <input type="checkbox" class="form-checkbox" data-role="enabled" style="flex: none; margin-top: 3px;">
                        <span>
                            <span style="font-weight: 600;">{{enabledLabel}}</span><br>
                            <span class="text-muted">{{enabledNote}}</span>
                        </span>
                    </label>
                </div>
            </div>
            <div class="panel panel-default">
                <div class="panel-body">
                    <p>{{intro}}</p>
                    <div class="table-responsive" style="margin-bottom: 14px;">
                        <table class="table table-bordered table-condensed" style="width: auto; min-width: 50%;">
                            <thead><tr data-role="head"></tr></thead>
                            <tbody data-role="body"></tbody>
                        </table>
                    </div>
                    <p class="text-muted" data-role="hidden-list" hidden></p>
                    {{#if hasCase}}<p class="text-muted">{{caseNote}}</p>{{/if}}
                    <p class="text-muted">{{removeNote}}</p>
                    <p class="text-muted">{{listNote}}</p>
                </div>
            </div>
        </div>
    `

    /**
     * @private
     * @type {{
     *     sourceList: string[],
     *     targetList: {
     *         entityType: string,
     *         cells: Object.<string, {status: string, link?: string, reason?: string}>,
     *     }[],
     *     hiddenList: string[],
     *     enabled: boolean,
     * }}
     */
    state

    /**
     * Whether the panels show the linked activities: the switch as on the page.
     *
     * @private
     * @type {boolean}
     */
    enabled

    /**
     * Rows not shown: entity types.
     *
     * @private
     * @type {Set<string>}
     */
    hidden

    /**
     * Ticked boxes: 'Meeting:COrganisation'.
     *
     * @private
     * @type {Set<string>}
     */
    selected

    /** @private */
    isSaving = false

    data() {
        return {
            intro: this.translate('intro', 'messages', 'LinkedActivities'),
            enabledLabel: this.translate('enabled', 'labels', 'LinkedActivities'),
            enabledNote: this.translate('enabledNote', 'messages', 'LinkedActivities'),
            caseNote: this.translate('caseNote', 'messages', 'LinkedActivities'),
            removeNote: this.translate('removeNote', 'messages', 'LinkedActivities'),
            listNote: this.translate('listNote', 'messages', 'LinkedActivities'),
            hasCase: (this.state?.sourceList || []).includes('Case'),
        };
    }

    setup() {
        this.addActionHandler('save', () => this.actionSave());
        this.addActionHandler('cancel', () => this.actionCancel());

        this.createView('header', 'views/header', {});

        this.wait(this.loadState());
    }

    /** @private */
    async loadState() {
        this.state = await Espo.Ajax.getRequest('LinkedActivities/setup');
        this.selected = this.getInitialSelection();
        this.hidden = new Set(this.state.hiddenList || []);
        this.enabled = this.isInitiallyEnabled();
    }

    /**
     * @private
     * @return {boolean}
     */
    isInitiallyEnabled() {
        return this.state.enabled !== false;
    }

    /**
     * @private
     * @return {Set<string>}
     */
    getInitialSelection() {
        const selected = new Set();

        for (const target of this.state.targetList) {
            for (const [sourceType, cell] of Object.entries(target.cells)) {
                if (cell.status === 'managed' || cell.status === 'manual') {
                    selected.add(`${sourceType}:${target.entityType}`);
                }
            }
        }

        return selected;
    }

    afterRender() {
        const checkbox = this.element.querySelector('[data-role="enabled"]');

        checkbox.checked = this.enabled;
        checkbox.disabled = this.isSaving;

        checkbox.addEventListener('change', () => {
            this.enabled = checkbox.checked;
            this.updateButtons();
        });

        this.renderTable();
        this.updateButtons();
    }

    /** @private */
    renderTable() {
        const head = this.element.querySelector('[data-role="head"]');
        const body = this.element.querySelector('[data-role="body"]');

        if (!head || !body) {
            return;
        }

        head.replaceChildren();
        body.replaceChildren();

        const corner = document.createElement('th');
        corner.textContent = this.translate('Record', 'labels', 'LinkedActivities');
        head.append(corner);

        for (const sourceType of this.state.sourceList) {
            const th = document.createElement('th');
            th.className = 'text-center';
            th.textContent = this.translate(sourceType, 'scopeNamesPlural');
            head.append(th);
        }

        const targetList = [...this.state.targetList].sort((a, b) =>
            this.translate(a.entityType, 'scopeNamesPlural')
                .localeCompare(this.translate(b.entityType, 'scopeNamesPlural'))
        );

        for (const target of targetList) {
            if (this.hidden.has(target.entityType)) {
                continue;
            }

            const tr = document.createElement('tr');

            const th = document.createElement('th');
            th.scope = 'row';
            th.style.fontWeight = 'normal';
            th.style.whiteSpace = 'nowrap';
            th.textContent = this.translate(target.entityType, 'scopeNamesPlural');

            if (this.isHideable(target)) {
                th.append(this.createHideButton(target.entityType));
            }

            tr.append(th);

            for (const sourceType of this.state.sourceList) {
                tr.append(this.createCell(sourceType, target.entityType, target.cells[sourceType]));
            }

            body.append(tr);
        }

        this.renderHiddenList();
    }

    /**
     * A row with a relationship stays shown.
     *
     * @private
     * @param {{cells: Object.<string, {status: string}>}} target
     * @return {boolean}
     */
    isHideable(target) {
        return !Object.values(target.cells)
            .some(cell => cell.status === 'managed' || cell.status === 'manual');
    }

    /**
     * @private
     * @param {string} entityType
     * @return {HTMLAnchorElement}
     */
    createHideButton(entityType) {
        const button = document.createElement('a');
        button.role = 'button';
        button.tabIndex = 0;
        button.className = 'text-muted';
        button.style.marginLeft = '10px';
        button.title = this.translate('hideTitle', 'messages', 'LinkedActivities');
        button.setAttribute('aria-label',
            this.translate('Hide', 'labels', 'LinkedActivities') + ' — ' +
            this.translate(entityType, 'scopeNamesPlural'));

        const icon = document.createElement('span');
        icon.className = 'far fa-eye-slash fa-sm';
        button.append(icon);

        const hide = () => {
            if (this.isSaving) {
                return;
            }

            // Boxes ticked in the row and not saved yet go with it.
            for (const sourceType of this.state.sourceList) {
                this.selected.delete(`${sourceType}:${entityType}`);
            }

            this.hidden.add(entityType);

            this.renderTable();
            this.updateButtons();
        };

        button.addEventListener('click', hide);
        button.addEventListener('keydown', e => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                hide();
            }
        });

        return button;
    }

    /** @private */
    renderHiddenList() {
        const container = this.element.querySelector('[data-role="hidden-list"]');

        if (!container) {
            return;
        }

        container.replaceChildren();

        const list = [...this.hidden]
            .filter(entityType => this.state.targetList.some(target => target.entityType === entityType))
            .sort((a, b) =>
                this.translate(a, 'scopeNamesPlural').localeCompare(this.translate(b, 'scopeNamesPlural')));

        container.hidden = !list.length;

        if (!list.length) {
            return;
        }

        container.append(this.translate('hiddenList', 'messages', 'LinkedActivities') + ' ');

        list.forEach((entityType, i) => {
            if (i) {
                container.append(', ');
            }

            container.append(this.translate(entityType, 'scopeNamesPlural') + ' (');

            const show = document.createElement('a');
            show.role = 'button';
            show.tabIndex = 0;
            show.textContent = this.translate('Show', 'labels', 'LinkedActivities');
            show.setAttribute('aria-label',
                this.translate('Show', 'labels', 'LinkedActivities') + ' — ' +
                this.translate(entityType, 'scopeNamesPlural'));

            const action = () => {
                if (this.isSaving) {
                    return;
                }

                this.hidden.delete(entityType);

                this.renderTable();
                this.updateButtons();
            };

            show.addEventListener('click', action);
            show.addEventListener('keydown', e => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    action();
                }
            });

            container.append(show, ')');
        });
    }

    /**
     * @private
     * @param {string} sourceType
     * @param {string} entityType
     * @param {{status: string, link?: string, reason?: string}} cell
     * @return {HTMLTableCellElement}
     */
    createCell(sourceType, entityType, cell) {
        const td = document.createElement('td');
        td.className = 'text-center';

        if (!cell || cell.status === 'unavailable') {
            td.textContent = '—';
            td.classList.add('text-muted');
            td.title = this.translate(cell?.reason || 'same', 'messages', 'LinkedActivities');

            return td;
        }

        const key = `${sourceType}:${entityType}`;

        const label = document.createElement('label');
        label.style.margin = '0';
        label.style.fontWeight = 'normal';
        label.style.cursor = cell.status === 'manual' ? 'default' : 'pointer';

        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'form-checkbox';
        checkbox.checked = this.selected.has(key);
        checkbox.disabled = cell.status === 'manual' || this.isSaving;
        checkbox.dataset.key = key;
        checkbox.setAttribute('aria-label',
            this.translate(sourceType, 'scopeNamesPlural') + ' — ' +
            this.translate(entityType, 'scopeNamesPlural'));

        checkbox.addEventListener('change', () => {
            checkbox.checked ? this.selected.add(key) : this.selected.delete(key);

            this.updateButtons();
        });

        label.append(checkbox);

        if (cell.status === 'manual') {
            const note = document.createElement('span');
            note.className = 'text-muted small';
            note.textContent = ' ' + this.translate('manual', 'labels', 'LinkedActivities');
            label.append(note);

            label.title = this.translate('manualTitle', 'messages', 'LinkedActivities');
        }

        td.append(label);

        return td;
    }

    /**
     * @private
     * @return {boolean}
     */
    isChanged() {
        const initialHidden = new Set(this.state.hiddenList || []);

        return this.areLinksChanged() ||
            this.enabled !== this.isInitiallyEnabled() ||
            initialHidden.size !== this.hidden.size ||
            [...initialHidden].some(entityType => !this.hidden.has(entityType));
    }

    /**
     * @private
     * @return {boolean}
     */
    areLinksChanged() {
        const initial = this.getInitialSelection();

        return initial.size !== this.selected.size ||
            [...initial].some(key => !this.selected.has(key));
    }

    /** @private */
    updateButtons() {
        const disabled = this.isSaving || !this.isChanged();

        this.element.querySelectorAll('[data-action="save"], [data-action="cancel"]')
            .forEach(button => button.disabled = disabled);
    }

    /** @private */
    actionCancel() {
        this.selected = this.getInitialSelection();
        this.hidden = new Set(this.state.hiddenList || []);
        this.enabled = this.isInitiallyEnabled();

        this.element.querySelector('[data-role="enabled"]').checked = this.enabled;

        this.renderTable();
        this.updateButtons();
    }

    /** @private */
    async actionSave() {
        if (this.isSaving || !this.isChanged()) {
            return;
        }

        const removedList = [];

        for (const target of this.state.targetList) {
            for (const [sourceType, cell] of Object.entries(target.cells)) {
                if (cell.status === 'managed' && !this.selected.has(`${sourceType}:${target.entityType}`)) {
                    removedList.push(
                        this.translate(sourceType, 'scopeNamesPlural') + ' → ' +
                        this.translate(target.entityType, 'scopeNamesPlural')
                    );
                }
            }
        }

        if (removedList.length) {
            const message = this.translate('confirmRemove', 'messages', 'LinkedActivities')
                .replace('{list}', removedList.join(', '));

            await Espo.Ui.confirm(message, {
                confirmText: this.translate('Save'),
                cancelText: this.translate('Cancel'),
            });
        }

        /** @type {Object.<string, string[]>} */
        const links = {};

        for (const sourceType of this.state.sourceList) {
            links[sourceType] = [];
        }

        for (const key of this.selected) {
            const [sourceType, entityType] = key.split(':');

            links[sourceType]?.push(entityType);
        }

        const linksChanged = this.areLinksChanged();

        this.isSaving = true;
        this.element.querySelector('[data-role="enabled"]').disabled = true;
        this.renderTable();
        this.updateButtons();

        Espo.Ui.notify(
            linksChanged ?
                this.translate('saving', 'messages', 'LinkedActivities') :
                this.translate('saving', 'messages')
        );

        try {
            this.state = await Espo.Ajax.putRequest(
                'LinkedActivities/setup',
                {
                    // Sent only when changed: the relationships are then checked and rebuilt.
                    ...(linksChanged ? {links} : {}),
                    hidden: [...this.hidden],
                    enabled: this.enabled,
                },
                {timeout: 0}
            );

            // The panels of this tab follow at once; the other tabs on their next load.
            this.getConfig().set('linkedActivitiesEnabled', this.isInitiallyEnabled());

            if (linksChanged) {
                await Promise.all([
                    this.getMetadata().loadSkipCache(),
                    this.getLanguage().loadSkipCache(),
                ]);

                this.getHelper().broadcastChannel.postMessage('update:metadata');
                this.getHelper().broadcastChannel.postMessage('update:language');
            }

            Espo.Ui.success(this.translate('Saved'));
        }
        catch (e) {
            // The error is shown by Ajax. Part of the changes may have been made: reload.
            await this.loadState().catch(() => {});
        }
        finally {
            this.isSaving = false;
        }

        this.selected = this.getInitialSelection();
        this.hidden = new Set(this.state.hiddenList || []);
        this.enabled = this.isInitiallyEnabled();

        await this.reRender();
    }

    getHeader() {
        return this.buildHeaderHtml([
            (() => {
                const a = document.createElement('a');
                a.textContent = this.translate('Administration');
                a.href = '#Admin';

                return a;
            })(),
            (() => {
                const span = document.createElement('span');
                span.textContent = this.translate('Linked Activities', 'labels', 'Admin');

                return span;
            })(),
        ]);
    }

    updatePageTitle() {
        this.setPageTitle(this.translate('Linked Activities', 'labels', 'Admin'));
    }
}
