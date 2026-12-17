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


use Espo\Core\Container;
use Espo\Core\DataManager;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Core\Utils\File\Manager as FileManager;
use Espo\Core\Utils\Json;
use Espo\Core\Utils\Language\LanguageFactory;
use Espo\Core\Utils\Log;
use Espo\Core\Utils\Metadata;
use Espo\Tools\Layout\LayoutProvider;
use Espo\Tools\LayoutManager\LayoutManager;
use Espo\Tools\LinkManager\Hook\HookProcessor as LinkHookProcessor;
use Espo\Tools\LinkManager\Params as LinkParams;
use Espo\Tools\LinkManager\Type as LinkType;

/**
 * Removes the relationships the extension created, with their fields in the forms, their
 * panels and their labels, and the setting of the rows hidden on its page. Relationships created in the Entity Manager are left alone. The
 * tables are kept: the links entered come back if the extension is installed again and the
 * same boxes are ticked.
 *
 * Not run when the extension is upgraded. The extension's own classes are already gone when
 * this runs, so only core classes are used. Nothing here stops the uninstallation: a step that
 * fails is logged and the others go on.
 */
class AfterUninstall
{
    private const FLAG = 'linkedActivities';
    private const SOURCE_LIST = ['Meeting', 'Call', 'Task', 'Case'];
    private const LAYOUT_PATH = 'custom/Espo/Custom/Resources/layouts';
    private const LANGUAGE_PATH = 'custom/Espo/Custom/Resources/i18n';
    private const METADATA_PATH = 'custom/Espo/Custom/Resources/metadata';

    private Metadata $metadata;
    private FileManager $fileManager;
    private LayoutProvider $layoutProvider;
    private LayoutManager $layoutManager;
    private Log $log;

    public function run(Container $container): void
    {
        $injectableFactory = $container->getByClass(InjectableFactory::class);

        $this->metadata = $container->getByClass(Metadata::class);
        $this->fileManager = $container->getByClass(FileManager::class);
        $this->layoutProvider = $injectableFactory->create(LayoutProvider::class);
        $this->layoutManager = $injectableFactory->create(LayoutManager::class);
        $this->log = $container->getByClass(Log::class);

        $languageFactory = $injectableFactory->create(LanguageFactory::class);
        $config = $container->getByClass(Config::class);

        $languageList = array_unique(array_merge(
            ['en_US'],
            (array) ($config->get('languageList') ?? []),
            [(string) $config->get('language')]
        ));

        $settingList = array_filter(
            ['linkedActivitiesHiddenList', 'linkedActivitiesEnabled'],
            fn (string $name) => $config->has($name)
        );

        if ($settingList) {
            try {
                $configWriter = $injectableFactory->create(ConfigWriter::class);

                foreach ($settingList as $name) {
                    $configWriter->remove($name);
                }

                $configWriter->save();
            } catch (Throwable $e) {
                $this->log->warning('Linked Activities uninstall: removing the settings failed. ' . $e->getMessage());
            }
        }

        $removed = false;

        foreach (self::SOURCE_LIST as $sourceType) {
            /** @var array<string, array<string, mixed>> $links */
            $links = $this->metadata->get(['entityDefs', $sourceType, 'links']) ?? [];

            foreach ($links as $link => $defs) {
                if (!is_string($link) || empty($defs[self::FLAG]) || empty($defs['isCustom'])) {
                    continue;
                }

                $entityType = $defs['entity'] ?? null;
                $foreignLink = $defs['foreign'] ?? null;
                $sideList = $this->getSideList($sourceType, $link);

                foreach ($sideList as [$itemEntityType, $name]) {
                    $this->removeFromLayouts($itemEntityType, $name);
                }

                // Not with the Link Manager: it rewrites the logicDefs files of both entity types
                // even when they hold nothing for the link, and fails when one cannot be written.
                try {
                    foreach ($sideList as [$itemEntityType, $name]) {
                        if ($this->hasLogic($itemEntityType, $name)) {
                            $this->metadata->delete(
                                'logicDefs',
                                $itemEntityType,
                                ["fields.$name", "cascadingFields.$name"]
                            );
                        }

                        $this->metadata->delete('entityDefs', $itemEntityType, ["fields.$name", "links.$name"]);
                        $this->metadata->delete('clientDefs', $itemEntityType, ["relationshipPanels.$name"]);
                    }

                    $this->metadata->save();
                } catch (Throwable $e) {
                    $this->log->error(
                        "Linked Activities uninstall: could not remove $sourceType.$link. " . $e->getMessage(),
                        ['exception' => $e]
                    );

                    try {
                        $this->metadata->clearChanges();
                    } catch (Throwable) {}

                    continue;
                }

                if (count($sideList) === 2 && is_string($entityType) && is_string($foreignLink)) {
                    $relationName = $defs['relationName'] ?? null;

                    try {
                        $injectableFactory->create(LinkHookProcessor::class)->processDelete(
                            LinkParams::createBuilder()
                                ->setType(LinkType::MANY_TO_MANY)
                                ->setName(is_string($relationName) ? $relationName : null)
                                ->setEntityType($sourceType)
                                ->setForeignEntityType($entityType)
                                ->setLink($link)
                                ->setForeignLink($foreignLink)
                                ->build()
                        );
                    } catch (Throwable $e) {
                        $this->log->warning(
                            "Linked Activities uninstall: link removal hooks of $sourceType.$link. " . $e->getMessage()
                        );
                    }
                }

                foreach ($languageList as $languageCode) {
                    if (!is_string($languageCode) || !preg_match('/^[a-z]{2}_[A-Z]{2}$/', $languageCode)) {
                        continue;
                    }

                    try {
                        $language = $languageFactory->create($languageCode);
                        $changed = false;

                        foreach ([[$sourceType, $link], [$entityType, $foreignLink]] as [$itemEntityType, $name]) {
                            if (
                                !is_string($itemEntityType) ||
                                !is_string($name) ||
                                !$this->fileManager->isFile(self::LANGUAGE_PATH . "/$languageCode/$itemEntityType.json")
                            ) {
                                continue;
                            }

                            $language->delete($itemEntityType, 'fields', $name);
                            $language->delete($itemEntityType, 'links', $name);
                            $changed = true;
                        }

                        if ($changed) {
                            $language->save();
                        }
                    } catch (Throwable $e) {
                        $this->log->warning(
                            "Linked Activities uninstall: labels of $sourceType.$link ($languageCode). " . $e->getMessage()
                        );
                    }
                }

                $removed = true;
            }
        }

        if ($removed) {
            try {
                $container->getByClass(DataManager::class)->clearCache();
            } catch (Throwable $e) {
                $this->log->warning('Linked Activities uninstall: clearing the cache failed. ' . $e->getMessage());
            }
        }
    }

    /**
     * The two sides of the relationship; the foreign side only when it is still the matching
     * link, so that nothing else is ever removed.
     *
     * @return array<int, array{string, string}>
     */
    private function getSideList(string $sourceType, string $link): array
    {
        $sideList = [[$sourceType, $link]];

        $entityType = $this->metadata->get(['entityDefs', $sourceType, 'links', $link, 'entity']);
        $foreignLink = $this->metadata->get(['entityDefs', $sourceType, 'links', $link, 'foreign']);

        if (!is_string($entityType) || !is_string($foreignLink)) {
            return $sideList;
        }

        /** @var mixed $foreignDefs */
        $foreignDefs = $this->metadata->get(['entityDefs', $entityType, 'links', $foreignLink]);

        if (
            is_array($foreignDefs) &&
            !empty($foreignDefs['isCustom']) &&
            ($foreignDefs['entity'] ?? null) === $sourceType &&
            ($foreignDefs['foreign'] ?? null) === $link
        ) {
            $sideList[] = [$entityType, $foreignLink];
        }

        return $sideList;
    }

    /**
     * Whether the custom dynamic logic of the entity type mentions the field. A file that cannot
     * be read counts as mentioning it.
     */
    private function hasLogic(string $entityType, string $name): bool
    {
        $path = self::METADATA_PATH . "/logicDefs/$entityType.json";

        if (!$this->fileManager->isFile($path)) {
            return false;
        }

        try {
            $data = Json::decode($this->fileManager->getContents($path), true);
        } catch (Throwable) {
            return true;
        }

        if (!is_array($data)) {
            return false;
        }

        foreach (['fields', 'cascadingFields'] as $key) {
            if (is_array($data[$key] ?? null) && array_key_exists($name, $data[$key])) {
                return true;
            }
        }

        return false;
    }

    private function removeFromLayouts(string $entityType, string $name): void
    {
        $dir = self::LAYOUT_PATH . '/' . $entityType;

        if (!$this->fileManager->isDir($dir)) {
            return;
        }

        foreach ($this->fileManager->getFileList($dir, false, '\.json$', true) as $file) {
            if (!is_string($file)) {
                continue;
            }

            $layoutName = substr($file, 0, -5);

            try {
                $data = $this->layoutProvider->get($entityType, $layoutName);

                if ($data === null) {
                    continue;
                }

                $cleaned = $this->removeFrom(Json::decode($data), $name);

                if ($cleaned === null) {
                    continue;
                }

                // Written first, so that the layout is never lost; then, for a built-in entity
                // type, the custom copy goes when it is the same as the default layout.
                $this->layoutManager->set($cleaned, $entityType, $layoutName);
                $this->layoutManager->save();

                if ($this->metadata->get(['scopes', $entityType, 'isCustom'])) {
                    continue;
                }

                try {
                    $default = $this->layoutManager->resetToDefault($entityType, $layoutName);
                    $isDefault = $default !== null && Json::decode($default) == $cleaned;
                } catch (Throwable) {
                    $isDefault = false;
                }

                if (!$isDefault && !$this->fileManager->isFile("$dir/$layoutName.json")) {
                    $this->layoutManager->set($cleaned, $entityType, $layoutName);
                    $this->layoutManager->save();
                }
            } catch (Throwable $e) {
                $this->log->warning(
                    "Linked Activities uninstall: could not take $name out of the $entityType $layoutName layout. " .
                    $e->getMessage()
                );
            }
        }
    }

    /**
     * @return mixed The layout without the name, or null when the name is not in it.
     */
    private function removeFrom(mixed $layout, string $name): mixed
    {
        $isPanelLayout = is_array($layout) && $layout !== [] && array_filter(
            $layout,
            fn ($panel) => !$panel instanceof stdClass || !isset($panel->rows) || !is_array($panel->rows)
        ) === [];

        if ($isPanelLayout) {
            $changed = false;

            foreach ($layout as $panel) {
                $rows = [];

                foreach ($panel->rows as $row) {
                    $rowChanged = false;

                    foreach (is_array($row) ? $row : [] as $i => $cell) {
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
}
