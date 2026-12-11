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


namespace Espo\Modules\LinkedActivities\Tools\Setup;

use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Tools\Layout\LayoutProvider;
use Espo\Tools\LayoutManager\LayoutManager;
use stdClass;
use Throwable;

/**
 * Puts the fields of the links into the record forms, and takes them out again.
 *
 * A layout is changed in place: its other fields, rows and panels are kept. When taking a field
 * out brings a layout of a built-in entity back to its default, the custom copy is removed, so
 * that the entity follows the default layout again, as before the extension.
 */
class LayoutEditor
{
    private const CUSTOM_PATH = 'custom/Espo/Custom/Resources/layouts';

    public function __construct(
        private LayoutProvider $layoutProvider,
        private LayoutManager $layoutManager,
        private FileManager $fileManager,
        private Metadata $metadata,
        private Log $log,
    ) {}

    /**
     * Adds a field to a form layout, in a row of its own just after the row that holds the first
     * anchor field found. A field added earlier by the extension shares its row when there is room.
     *
     * @param string[] $anchorList
     * @param string[] $ownFieldList Fields added by the extension, whose rows may be shared.
     */
    public function addField(
        string $entityType,
        string $layoutName,
        string $field,
        array $anchorList,
        array $ownFieldList
    ): void {

        $layout = $this->read($entityType, $layoutName);

        if (!is_array($layout) || !$this->isPanelLayout($layout) || $layout === []) {
            return;
        }

        if ($this->panelLayoutHasField($layout, $field)) {
            return;
        }

        [$panelIndex, $rowIndex] = $this->findAnchor($layout, $anchorList);

        /** @var stdClass $panel */
        $panel = $layout[$panelIndex];
        /** @var array<int, mixed[]> $rows */
        $rows = $panel->rows;

        $width = $rowIndex === null ? 2 : min(2, max(1, count($rows[$rowIndex])));
        $cell = (object) ['name' => $field];

        $index = $rowIndex ?? count($rows) - 1;

        while (isset($rows[$index + 1]) && $this->isOwnRow($rows[$index + 1], $ownFieldList)) {
            $index++;

            $freeIndex = array_search(false, $rows[$index], true);

            if ($freeIndex !== false) {
                $rows[$index][$freeIndex] = $cell;

                $panel->rows = $rows;
                $this->write($entityType, $layoutName, $layout);

                return;
            }
        }

        $row = array_pad([$cell], $width, false);

        array_splice($rows, $index + 1, 0, [$row]);

        $panel->rows = array_values($rows);
        $this->write($entityType, $layoutName, $layout);
    }

    /**
     * Adds a relationship panel to the bottom of a record's detail view.
     */
    public function addRelationshipPanel(string $entityType, string $link): void
    {
        $bottomPanels = $this->read($entityType, 'bottomPanelsDetail');

        if ($bottomPanels instanceof stdClass) {
            if (isset($bottomPanels->$link)) {
                return;
            }

            $maxIndex = 0;

            foreach (get_object_vars($bottomPanels) as $item) {
                if ($item instanceof stdClass && is_numeric($item->index ?? null)) {
                    $maxIndex = max($maxIndex, (int) $item->index);
                }
            }

            $bottomPanels->$link = (object) ['index' => $maxIndex + 1];

            $this->write($entityType, 'bottomPanelsDetail', $bottomPanels);

            return;
        }

        $relationships = $this->read($entityType, 'relationships');

        if (!is_array($relationships)) {
            $relationships = [];
        }

        foreach ($relationships as $item) {
            if ($item === $link || ($item instanceof stdClass && ($item->name ?? null) === $link)) {
                return;
            }
        }

        $relationships[] = $link;

        $this->write($entityType, 'relationships', $relationships);
    }

    /**
     * Takes a field or a relationship panel out of every custom layout of an entity type. A layout
     * that cannot be read or written is skipped, with a warning in the log.
     */
    public function removeEverywhere(string $entityType, string $name): void
    {
        foreach ($this->getCustomLayoutNameList($entityType) as $layoutName) {
            try {
                $layout = $this->read($entityType, $layoutName);

                if ($layout === null) {
                    continue;
                }

                $cleaned = $this->removeFrom($layout, $name);

                if ($cleaned === null) {
                    continue;
                }

                $this->writeOrRestoreDefault($entityType, $layoutName, $cleaned);
            } catch (Throwable $e) {
                $this->log->warning(
                    "Linked Activities: could not take $name out of the $entityType $layoutName layout. " .
                    $e->getMessage(),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * @return mixed The layout without the name, or null when the name is not in it.
     */
    private function removeFrom(mixed $layout, string $name): mixed
    {
        if (is_array($layout) && $layout !== [] && $this->isPanelLayout($layout)) {
            $changed = false;

            foreach ($layout as $panel) {
                $rows = [];

                foreach ($panel->rows as $row) {
                    if (!is_array($row)) {
                        $rows[] = $row;

                        continue;
                    }

                    $rowChanged = false;

                    foreach ($row as $i => $cell) {
                        if ($cell instanceof stdClass && ($cell->name ?? null) === $name) {
                            $row[$i] = false;
                            $rowChanged = true;
                        }
                    }

                    $changed = $changed || $rowChanged;

                    if ($rowChanged && array_filter($row, fn ($cell) => $cell !== false) === []) {
                        continue;
                    }

                    $rows[] = $row;
                }

                $panel->rows = $rows;
            }

            return $changed ? $layout : null;
        }

        if (is_array($layout)) {
            $filtered = array_values(array_filter(
                $layout,
                fn ($item) => $item !== $name && !($item instanceof stdClass && ($item->name ?? null) === $name)
            ));

            return count($filtered) !== count($layout) ? $filtered : null;
        }

        if ($layout instanceof stdClass && property_exists($layout, $name)) {
            unset($layout->$name);

            return $layout;
        }

        return null;
    }

    /**
     * @param mixed[] $layout
     */
    private function isPanelLayout(array $layout): bool
    {
        foreach ($layout as $panel) {
            if (!$panel instanceof stdClass || !isset($panel->rows) || !is_array($panel->rows)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param stdClass[] $layout
     */
    private function panelLayoutHasField(array $layout, string $field): bool
    {
        foreach ($layout as $panel) {
            foreach ($panel->rows as $row) {
                foreach (is_array($row) ? $row : [] as $cell) {
                    if ($cell instanceof stdClass && ($cell->name ?? null) === $field) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param stdClass[] $layout
     * @param string[] $anchorList
     * @return array{int, ?int}
     */
    private function findAnchor(array $layout, array $anchorList): array
    {
        foreach ($anchorList as $anchor) {
            foreach ($layout as $panelIndex => $panel) {
                foreach ($panel->rows as $rowIndex => $row) {
                    foreach (is_array($row) ? $row : [] as $cell) {
                        if ($cell instanceof stdClass && ($cell->name ?? null) === $anchor) {
                            return [$panelIndex, $rowIndex];
                        }
                    }
                }
            }
        }

        return [array_key_first($layout), null];
    }

    /**
     * @param mixed $row
     * @param string[] $ownFieldList
     */
    private function isOwnRow($row, array $ownFieldList): bool
    {
        if (!is_array($row)) {
            return false;
        }

        $hasField = false;

        foreach ($row as $cell) {
            if ($cell === false) {
                continue;
            }

            if (!$cell instanceof stdClass || !in_array($cell->name ?? null, $ownFieldList, true)) {
                return false;
            }

            $hasField = true;
        }

        return $hasField;
    }

    /**
     * @return string[]
     */
    private function getCustomLayoutNameList(string $entityType): array
    {
        $dir = self::CUSTOM_PATH . '/' . $entityType;

        if (!$this->fileManager->isDir($dir)) {
            return [];
        }

        $list = [];

        foreach ($this->fileManager->getFileList($dir, false, '\.json$', true) as $file) {
            if (is_string($file)) {
                $list[] = substr($file, 0, -5);
            }
        }

        return $list;
    }

    private function read(string $entityType, string $layoutName): mixed
    {
        $data = $this->layoutProvider->get($entityType, $layoutName);

        if ($data === null) {
            return null;
        }

        return Json::decode($data);
    }

    private function write(string $entityType, string $layoutName, mixed $layout): void
    {
        $this->layoutManager->set($layout, $entityType, $layoutName);
        $this->layoutManager->save();
    }

    /**
     * Writes the layout; then, for a built-in entity type, removes the custom copy when it is the
     * same as the default layout. The layout is written first, so that it is never lost.
     */
    private function writeOrRestoreDefault(string $entityType, string $layoutName, mixed $layout): void
    {
        $this->write($entityType, $layoutName, $layout);

        if ($this->metadata->get(['scopes', $entityType, 'isCustom'])) {
            return;
        }

        try {
            $default = $this->layoutManager->resetToDefault($entityType, $layoutName);
            $isDefault = $default !== null && Json::decode($default) == $layout;
        } catch (Throwable) {
            $isDefault = false;
        }

        if (!$isDefault && !$this->fileManager->isFile(self::CUSTOM_PATH . "/$entityType/$layoutName.json")) {
            $this->write($entityType, $layoutName, $layout);
        }
    }
}
