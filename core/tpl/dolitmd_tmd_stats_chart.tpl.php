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
 * \file    core/tpl/dolitmd_tmd_stats_chart.tpl.php
 * \ingroup dolitmd
 * \brief   Chart of the statistics of the TMD requests, in a card of core/tpl/dolitmd_tmd_stats.tpl.php: a figure each
 *          of the last twelve months next to the same month one year earlier, its tooltip (js/modules/stats.js) and
 *          its table
 */

/**
 * The following variables must be defined by the caller:
 *
 * @var Translate $langs
 * @var array     $chart      Chart, from TmdStats::monthly(): months, scale, ticks
 * @var string    $chartTitle Name of the chart, for the screen readers
 */

// The chart draws in a fixed box stretched over the plot: a month is 100 units wide, the plot 300 units high
$chartHeight = 300;
?>
<div class="dolitmd-stats-legend">
    <span class="dolitmd-stats-legend__item dolitmd-stats-legend__item--current"><?php echo $langs->trans('TmdStatsChartCurrent'); ?></span>
    <span class="dolitmd-stats-legend__item dolitmd-stats-legend__item--previous"><?php echo $langs->trans('TmdStatsChartPrevious'); ?></span>
</div>
<div class="dolitmd-stats-chart">
    <div class="dolitmd-stats-chart__ticks">
        <?php foreach ($chart['ticks'] as $tick) : ?>
            <span class="dolitmd-stats-chart__tick"><?php echo dol_escape_htmltag($tick); ?></span>
        <?php endforeach; ?>
    </div>
    <div class="dolitmd-stats-chart__plot">
        <svg class="dolitmd-stats-chart__bars" viewBox="0 0 <?php echo count($chart['months']) * 100; ?> <?php echo $chartHeight; ?>" preserveAspectRatio="none" role="img" aria-label="<?php echo dol_escape_htmltag($chartTitle); ?>">
            <?php foreach ($chart['months'] as $index => $month) :
                $previousHeight = $chart['scale'] > 0 ? round($month['previous'] / $chart['scale'] * $chartHeight, 1) : 0;
                $currentHeight  = $chart['scale'] > 0 ? round($month['current'] / $chart['scale'] * $chartHeight, 1) : 0; ?>
                <rect class="dolitmd-stats-chart__bar dolitmd-stats-chart__bar--previous" x="<?php echo $index * 100 + 16; ?>" y="<?php echo $chartHeight - $previousHeight; ?>" width="32" height="<?php echo $previousHeight; ?>"></rect>
                <rect class="dolitmd-stats-chart__bar dolitmd-stats-chart__bar--current" x="<?php echo $index * 100 + 52; ?>" y="<?php echo $chartHeight - $currentHeight; ?>" width="32" height="<?php echo $currentHeight; ?>"></rect>
                <rect class="dolitmd-stats-chart__hit" x="<?php echo $index * 100; ?>" y="0" width="100" height="<?php echo $chartHeight; ?>"
                      data-index="<?php echo $index; ?>"
                      data-month="<?php echo dol_escape_htmltag(ucfirst($month['name'])); ?>"
                      data-title="<?php echo dol_escape_htmltag(ucfirst($month['title'])); ?>"
                      data-current="<?php echo dol_escape_htmltag($month['currentLabel']); ?>"
                      data-previous-title="<?php echo dol_escape_htmltag(ucfirst($month['previousTitle'])); ?>"
                      data-previous="<?php echo dol_escape_htmltag($month['previousLabel']); ?>"
                      data-evolution="<?php echo dol_escape_htmltag($month['evolution']); ?>"></rect>
            <?php endforeach; ?>
        </svg>
        <div class="dolitmd-stats-chart__tooltip" hidden></div>
    </div>
    <div class="dolitmd-stats-chart__months">
        <?php foreach ($chart['months'] as $month) : ?>
            <span><?php echo dol_escape_htmltag($month['label']); ?></span>
        <?php endforeach; ?>
    </div>
</div>
<details class="dolitmd-stats-chart__table">
    <summary><?php echo $langs->trans('TmdStatsChartDetail'); ?></summary>
    <div class="div-table-responsive-no-min">
        <table class="noborder centpercent">
            <tr class="liste_titre">
                <td><?php echo $langs->trans('Month'); ?></td>
                <td class="right"><?php echo $langs->trans('TmdStatsChartCurrent'); ?></td>
                <td class="right"><?php echo $langs->trans('TmdStatsChartPrevious'); ?></td>
                <td class="right"><?php echo $langs->trans('TmdStatsChange'); ?></td>
            </tr>
            <?php foreach ($chart['months'] as $month) : ?>
                <tr class="oddeven">
                    <td><?php echo dol_escape_htmltag(ucfirst($month['title'])); ?></td>
                    <td class="right nowraponall"><?php echo dol_escape_htmltag($month['currentLabel']); ?></td>
                    <td class="right nowraponall"><?php echo dol_escape_htmltag($month['previousLabel']); ?></td>
                    <td class="right nowraponall"><?php echo dol_escape_htmltag($month['evolution']); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
</details>
