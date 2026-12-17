# Linked Activities for EspoCRM

**A meeting, a call or a task about two companies and an opportunity shows on all three records.** In EspoCRM, an activity belongs to one parent record only, and only that record lists it in its Activities, History and Tasks panels. With this extension, you link the activity to as many records as you need, and each of them lists it.

[![License: AGPL v3](https://img.shields.io/badge/license-AGPL--3.0-blue.svg)](LICENSE)
![EspoCRM 10.0.3+](https://img.shields.io/badge/EspoCRM-10.0.3%2B-5c7cfa.svg)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4.svg)

![The Activities, History and Tasks panels of an organization, listing activities whose parent is a contact](docs/screenshots/organisation-panels.png)

![A meeting linked to two organizations and an opportunity](docs/screenshots/meeting-form.png)

## What it does

The Activities, History and Tasks panels of a record list:

- as in EspoCRM, the meetings, calls and tasks whose **parent** is the record (and, for contacts, leads and accounts, what EspoCRM already adds: attendees, the account of the parent);
- **and** the meetings, calls and tasks **linked** to the record through the fields the extension adds to their forms (*Organisations*, *Opportunities*…).

An activity linked in several ways (parent and link, two links) is listed once. The "View List" action of each panel includes the linked activities too, and the filters of the Tasks panel (actual, completed) still apply.

A case can be linked to several records in the same way: it is listed in a *Linked cases* panel at the bottom of each of them, since EspoCRM does not show cases in the Activities and History panels.

## Setup

Go to **Administration → Linked Activities** and tick, for each kind of activity, the records it can be linked to. Then click **Save**.

![The administration page: activities in columns, records in rows](docs/screenshots/admin-page.png)

For each ticked box, the extension:

- creates a many-to-many relationship, as the Entity Manager would (for example `cOrganisations` on Meeting);
- adds its field to the activity's forms (full form and quick-create form), just under *Parent*;
- for cases, adds the *Linked cases* panel to the record.

Records that already list an activity another way cannot be ticked: contacts, leads and users take part in meetings and calls as attendees.

**Unticking** a box removes the relationship, its field and its panel. The links entered are kept in the database: they come back if you tick the box again.

**Hiding a row:** the crossed-out eye next to a record hides its row, for entities you never link activities to. It is only offered on rows without a relationship. Hidden rows are listed under the table, where *show* puts them back; the choice is saved with **Save**.

A many-to-many relationship you created yourself in the Entity Manager, from Meeting, Call or Task to the record's entity, counts as well. The page shows it as *manual* and never changes it.

To show the fields as columns in lists, add them in **Layout Manager → List**.

**Turning the display off:** at the top of the page, *Show linked activities in the records' panels* is ticked by default. Unticked, the Activities, History and Tasks panels show only EspoCRM's own activities, for everyone. The relationships, the fields of the forms, the links entered and the *Linked cases* panels stay: untick the boxes of the table to remove them. Tick it again and the panels list the linked activities again.

Before changing anything, the extension checks that EspoCRM can write the metadata files involved, in `custom/Espo/Custom/Resources/metadata`. If it cannot, the page names the files and nothing is changed: give them back to the user the web server runs as, then save again. Dynamic logic files (`logicDefs`) are only written when they hold a condition on one of the extension's fields.

## Uninstalling

Uninstalling the extension removes what it created: the relationships, their fields in the forms, their panels, their labels, the list of hidden rows and the display setting. Forms that only had the extension's fields added go back to EspoCRM's default layout. Relationships created in the Entity Manager are left alone.

The links entered are kept in the database. If you install the extension again and tick the same boxes, they come back. Upgrading the extension removes nothing.

## Access rights

- A user only gets the meetings, calls and tasks they are allowed to read, with EspoCRM's own access control (strict, like the native panels). Opening the panels of a record still requires access to that record.
- If field-level security hides the relationship field of Meeting, Call or Task from a user, the activities linked through it are not added for that user: the panels do not reveal a link the user cannot see.
- Only administrators can open the setup page and its API (`GET`/`PUT LinkedActivities/setup`).
- The Tasks panel loads from `GET LinkedActivities/{entityType}/{id}/tasks`, which goes through the Task record service like any list of tasks, with the record's condition added on the server: the search of the "View List" window narrows the list and cannot widen it.

## Compatibility

The extension extends EspoCRM's activities service. When it starts, it checks that the method it extends still has the expected form; if a future version of EspoCRM changes it, the Activities and History panels show what EspoCRM shows without it, instead of failing. If building the extra lists fails for any other reason, the error is logged and the native lists are shown. The Tasks panel keeps loading its native list when the record's entity has no relationship from Task, or when the user cannot read the fields involved.

Tested on EspoCRM 10.0.11 and 10.1.1 (panels, setup page, uninstall) and on 10.0.3 (panels, setup page state).

## Installation

1. Download `linked-activities-x.y.z.zip` from the [latest release](https://github.com/AlexisSantin/espocrm-linked-activities/releases/latest).
2. In EspoCRM, go to **Administration → Extensions**, upload the file and click **Install**.
3. Tick the records to link in **Administration → Linked Activities** (see Setup).

Requirements: EspoCRM 10.0.3 or later, PHP 8.3 or later.

## Development

Sources are in `src/`. With the development instance next to this folder (`site` symlink):

```bash
npm install
npm run sync          # copy into the instance
npm run clear-cache
npm run extension     # build/linked-activities-<version>.zip
```

## License

Linked Activities is free software, released under the [GNU Affero General Public License v3.0 or later](LICENSE), like EspoCRM.
