<?php
/* Copyright (C) 2026 EVARISK <technique@evarisk.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    core/tpl/dolitmd_tmd_list_banner.tpl.php
 * \ingroup dolitmd
 * \brief   Above the list of the TMD requests: the counters, each one a filter, in two blocks (processing, invoicing),
 *          and the menus of the period and of the person, put next to the title of the list by js/modules/tmd.js
 */

/**
 * The following variables must be defined by the caller:
 *
 * @var array $bannerBlocks  Blocks of counters: title, counters (id, label, value, url, active, alert, icon, amount, help)
 * @var array $bannerMenus   Menus (select2, js/modules/tmd.js): id, label, help, name, set, options (value, label, url,
 *                           selected, html in the list, selectHtml once chosen)
 * @var array $bannerContext Filters of the context of the list, sent again when a tick of a row is saved
 */
?>
<div class="dolitmd-list-banner" data-context="<?php echo dol_escape_htmltag(json_encode((object) $bannerContext)); ?>">
    <div class="dolitmd-counters">
        <?php foreach ($bannerBlocks as $block) : ?>
            <div class="dolitmd-counters__group">
                <div class="dolitmd-counters__title"><?php echo dol_escape_htmltag($block['title']); ?></div>
                <div class="dolitmd-counters__items">
                    <?php foreach ($block['counters'] as $counter) : ?>
                        <a class="dolitmd-counter<?php echo $counter['active'] ? ' is-active' : ''; ?><?php echo !empty($counter['alert']) && $counter['value'] > 0 ? ' is-alert' : ''; ?><?php echo $counter['value'] === 0 ? ' is-zero' : ''; ?>" href="<?php echo dol_escape_htmltag($counter['url']); ?>" data-counter-id="<?php echo dol_escape_htmltag($counter['id']); ?>"<?php echo !empty($counter['alert']) ? ' data-counter-alert="1"' : ''; ?><?php echo !empty($counter['help']) ? ' title="' . dol_escape_htmltag($counter['help']) . '"' : ''; ?>>
                            <span class="dolitmd-counter__value"><?php echo (int) $counter['value']; ?></span>
                            <span class="dolitmd-counter__label"><?php echo !empty($counter['icon']) ? '<i class="' . dol_escape_htmltag($counter['icon']) . '"></i>' : ''; ?><?php echo dol_escape_htmltag($counter['label']); ?></span>
                            <?php if (isset($counter['amount'])) : ?>
                                <span class="dolitmd-counter__amount"><?php echo dol_escape_htmltag($counter['amount']); ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="dolitmd-list-menus">
        <?php foreach ($bannerMenus as $menu) : ?>
            <span class="dolitmd-menu<?php echo $menu['set'] ? ' is-set' : ''; ?>" title="<?php echo dol_escape_htmltag($menu['label'] . ' : ' . $menu['help']); ?>">
                <select id="<?php echo dol_escape_htmltag($menu['id']); ?>" class="dolitmd-menu__select dolitmd-nav-select" aria-label="<?php echo dol_escape_htmltag($menu['label']); ?>"<?php echo !empty($menu['name']) ? ' name="' . dol_escape_htmltag($menu['name']) . '"' : ''; ?>>
                    <?php foreach ($menu['options'] as $option) : ?>
                        <option value="<?php echo dol_escape_htmltag((string) $option['value']); ?>" data-url="<?php echo dol_escape_htmltag($option['url']); ?>" data-html="<?php echo dol_escape_htmltag($option['html']); ?>" data-select-html="<?php echo dol_escape_htmltag($option['selectHtml']); ?>"<?php echo $option['selected'] ? ' selected' : ''; ?>><?php echo dol_escape_htmltag($option['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
        <?php endforeach; ?>
    </div>
</div>
