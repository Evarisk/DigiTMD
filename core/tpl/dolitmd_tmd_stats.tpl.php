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
 * \file    core/tpl/dolitmd_tmd_stats.tpl.php
 * \ingroup dolitmd
 * \brief   Statistics of the TMD requests, in the design of the home page of ReedCRM: period, key figures of the
 *          processing and of the money, requests received over twelve months and their states, turnover over twelve
 *          months and the amounts of the requests received, categories, processing times, late requests, customers,
 *          last done
 */

/**
 * The following variables must be defined by the caller:
 *
 * @var Translate $langs
 * @var array     $stats         Statistics, from TmdStats::load()
 * @var array     $personOptions Menu « Person » (select2, js/modules/tmd.js): value, label, url, selected, html
 * @var string[]  $periodUrls    Period => its page, the person chosen kept
 */

$periods = ['month' => 'TmdStatsPeriodMonth', 'quarter' => 'TmdStatsPeriodQuarter', 'year' => 'TmdStatsPeriodYear'];
?>
<div class="dolitmd-stats">
    <div class="dolitmd-stats__toolbar">
        <div class="dolitmd-stats__range">
            <i class="far fa-calendar-alt"></i>
            <?php echo $langs->trans('TmdStatsRange', dol_print_date($stats['periodStart'], 'day', 'tzuserrel'), dol_print_date($stats['periodEnd'], 'day', 'tzuserrel')); ?>
        </div>
        <div class="dolitmd-stats__filters">
            <span class="dolitmd-menu<?php echo $stats['person'] > 0 ? ' is-set' : ''; ?>" title="<?php echo dol_escape_htmltag($langs->trans('TmdPerson') . ' : ' . $langs->trans('TmdPersonHelp')); ?>">
                <select id="dolitmd-stats-person" class="dolitmd-menu__select dolitmd-nav-select" aria-label="<?php echo dol_escape_htmltag($langs->trans('TmdPerson')); ?>">
                    <?php foreach ($personOptions as $option) : ?>
                        <option value="<?php echo (int) $option['value']; ?>" data-url="<?php echo dol_escape_htmltag($option['url']); ?>" data-html="<?php echo dol_escape_htmltag($option['html']); ?>" data-select-html="<?php echo dol_escape_htmltag($option['html']); ?>"<?php echo $option['selected'] ? ' selected' : ''; ?>><?php echo dol_escape_htmltag($option['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <nav class="dolitmd-stats-segmented" aria-label="<?php echo dol_escape_htmltag($langs->trans('TmdStatsPeriodFilter')); ?>">
                <?php foreach ($periods as $periodKey => $periodLabel) : ?>
                    <a class="dolitmd-stats-segmented__item<?php echo $stats['period'] === $periodKey ? ' is-active' : ''; ?>" href="<?php echo dol_escape_htmltag($periodUrls[$periodKey]); ?>"><?php echo $langs->trans($periodLabel); ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
    </div>

    <?php // Three tiles a row: the processing, then the money ?>
    <div class="dolitmd-stats__kpis">
        <?php foreach (array_merge($stats['kpis'], $stats['money']) as $kpi) : ?>
            <a class="dolitmd-stats-kpi dolitmd-stats-kpi--<?php echo $kpi['tone']; ?>" href="<?php echo dol_escape_htmltag($kpi['url']); ?>"<?php echo !empty($kpi['help']) ? ' title="' . dol_escape_htmltag($kpi['help']) . '"' : ''; ?>>
                <span class="dolitmd-stats-kpi__head">
                    <span class="dolitmd-stats-kpi__icon"><i class="<?php echo $kpi['icon']; ?>"></i></span>
                    <span class="dolitmd-stats-kpi__title"><?php echo dol_escape_htmltag($kpi['title']); ?></span>
                </span>
                <span class="dolitmd-stats-kpi__value"><?php echo $kpi['value']; ?></span>
                <?php if (!empty($kpi['evolution'])) : ?>
                    <span class="dolitmd-stats-kpi__trend"><?php echo $kpi['evolution']; ?><span class="dolitmd-stats-kpi__compare"><?php echo $langs->trans('TmdStatsComparedWith' . ucfirst($stats['period'])); ?></span></span>
                <?php endif; ?>
                <span class="dolitmd-stats-kpi__detail"><?php echo dol_escape_htmltag($kpi['detail']); ?></span>
                <?php if (!empty($kpi['alert'])) : ?>
                    <span class="dolitmd-stats-kpi__alert"><i class="fas fa-exclamation-triangle"></i><?php echo dol_escape_htmltag($kpi['alert']); ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </div>

    <div class="dolitmd-stats__grid">
        <?php $chart = $stats['chart'];
        $chartTitle  = $langs->trans('TmdStatsChart', count($chart['months'])); ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--wide">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-chart-bar"></i><?php echo $chartTitle; ?></h3>
                <span class="dolitmd-stats-card__figure"><?php echo dol_escape_htmltag($chart['totalLabel']) . ' ' . $chart['evolution']; ?></span>
            </header>
            <?php include __DIR__ . '/dolitmd_tmd_stats_chart.tpl.php'; ?>
        </section>

        <?php $states = $stats['states']; ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--narrow">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-tasks"></i><?php echo $langs->trans('TmdStatsStates'); ?></h3>
                <a class="dolitmd-stats-card__more" href="<?php echo dol_escape_htmltag($stats['kpis'][0]['url']); ?>"><?php echo $langs->trans('TmdStatsSeeAll'); ?><i class="fas fa-arrow-right"></i></a>
            </header>
            <?php if ($states['max'] > 0) : ?>
                <ul class="dolitmd-stats-bars">
                    <?php foreach ($states['rows'] as $row) : ?>
                        <li>
                            <a class="dolitmd-stats-bars__row" href="<?php echo dol_escape_htmltag($row['url']); ?>">
                                <span class="dolitmd-stats-bars__label"><?php echo dol_escape_htmltag($row['label']); ?></span>
                                <span class="dolitmd-stats-bars__value"><?php echo $row['nb']; ?></span>
                                <svg class="dolitmd-stats-bars__bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">
                                    <rect class="dolitmd-stats-bars__fill dolitmd-stats-bars__fill--<?php echo $row['tone']; ?>" width="<?php echo $row['width']; ?>" height="10"></rect>
                                </svg>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-inbox"></i><?php echo $langs->trans('TmdStatsNoRequest'); ?></div>
            <?php endif; ?>
            <?php if ($states['late'] > 0) : ?>
                <footer class="dolitmd-stats-card__footer dolitmd-stats-card__footer--alert">
                    <a href="<?php echo dol_escape_htmltag($states['lateUrl']); ?>"><i class="fas fa-exclamation-triangle"></i><?php echo $langs->trans('TmdStatsLateNb', $states['late']); ?></a>
                </footer>
            <?php else : ?>
                <footer class="dolitmd-stats-card__footer"><i class="fas fa-check"></i><?php echo $langs->trans('TmdStatsNoLate'); ?></footer>
            <?php endif; ?>
        </section>

        <?php $chart = $stats['revenue'];
        $chartTitle  = $langs->trans('TmdStatsRevenueChart', count($chart['months'])); ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--wide">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title" title="<?php echo dol_escape_htmltag($langs->trans('TmdStatsRevenueHelp')); ?>"><i class="fas fa-euro-sign"></i><?php echo $chartTitle; ?></h3>
                <span class="dolitmd-stats-card__figure"><?php echo dol_escape_htmltag($langs->transnoentities('TmdAmountExclTax', $chart['totalLabel'])) . ' ' . $chart['evolution']; ?></span>
            </header>
            <?php include __DIR__ . '/dolitmd_tmd_stats_chart.tpl.php'; ?>
        </section>

        <?php $amounts = $stats['amounts']; ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--narrow">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-coins"></i><?php echo $langs->trans('TmdStatsAmounts'); ?></h3>
            </header>
            <?php if ($amounts['max'] > 0) : ?>
                <ul class="dolitmd-stats-bars">
                    <?php foreach ($amounts['rows'] as $row) : ?>
                        <li>
                            <a class="dolitmd-stats-bars__row" href="<?php echo dol_escape_htmltag($row['url']); ?>" title="<?php echo dol_escape_htmltag($row['help']); ?>">
                                <span class="dolitmd-stats-bars__label"><?php echo dol_escape_htmltag($row['label']); ?><span class="dolitmd-stats-bars__count"><?php echo $langs->trans('TmdStatsRequestsNb', $row['nb']); ?></span></span>
                                <span class="dolitmd-stats-bars__value"><?php echo dol_escape_htmltag($row['value']); ?></span>
                                <svg class="dolitmd-stats-bars__bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">
                                    <rect class="dolitmd-stats-bars__fill dolitmd-stats-bars__fill--<?php echo $row['tone']; ?>" width="<?php echo $row['width']; ?>" height="10"></rect>
                                </svg>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <footer class="dolitmd-stats-card__footer dolitmd-stats-card__footer--figures">
                    <span class="dolitmd-stats-card__line" title="<?php echo dol_escape_htmltag($langs->trans('TmdStatsAmountsValueHelp')); ?>">
                        <span><?php echo $langs->trans('TmdStatsValue'); ?></span>
                        <strong><?php echo dol_escape_htmltag($amounts['value']); ?></strong>
                    </span>
                    <span class="dolitmd-stats-card__line" title="<?php echo dol_escape_htmltag($langs->trans('TmdStatsMarginHelp')); ?>">
                        <span><?php echo $langs->trans('TmdStatsMargin'); ?></span>
                        <strong><?php echo dol_escape_htmltag($amounts['margin']); ?></strong>
                    </span>
                </footer>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-coins"></i><?php echo $langs->trans('TmdStatsNoAmount'); ?></div>
            <?php endif; ?>
        </section>

        <?php $categories = $stats['categories']; ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--third">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-tags"></i><?php echo $langs->trans('TmdStatsCategories'); ?></h3>
            </header>
            <?php if ($categories['max'] > 0) : ?>
                <ul class="dolitmd-stats-bars">
                    <?php foreach ($categories['rows'] as $row) : ?>
                        <li>
                            <?php echo $row['url'] !== '' ? '<a class="dolitmd-stats-bars__row" href="' . dol_escape_htmltag($row['url']) . '">' : '<span class="dolitmd-stats-bars__row">'; ?>
                                <span class="dolitmd-stats-bars__label"><i class="fas <?php echo $row['icon']; ?>"></i><?php echo dol_escape_htmltag($row['label']); ?></span>
                                <span class="dolitmd-stats-bars__value"><?php echo $row['nb']; ?></span>
                                <svg class="dolitmd-stats-bars__bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">
                                    <rect class="dolitmd-stats-bars__fill dolitmd-stats-bars__fill--<?php echo $row['tone']; ?>" width="<?php echo $row['width']; ?>" height="10"></rect>
                                </svg>
                            <?php echo $row['url'] !== '' ? '</a>' : '</span>'; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-tags"></i><?php echo $langs->trans('TmdStatsNoRequest'); ?></div>
            <?php endif; ?>
        </section>

        <?php $delays = $stats['delays']; ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--third">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-stopwatch"></i><?php echo $langs->trans('TmdStatsDelays'); ?></h3>
                <span class="dolitmd-stats-card__count"><?php echo $delays['nb']; ?></span>
            </header>
            <?php if ($delays['nb'] > 0) : ?>
                <ul class="dolitmd-stats-bars">
                    <?php foreach ($delays['rows'] as $row) : ?>
                        <li>
                            <span class="dolitmd-stats-bars__row">
                                <span class="dolitmd-stats-bars__label"><?php echo dol_escape_htmltag($row['label']); ?></span>
                                <span class="dolitmd-stats-bars__value"><?php echo $row['nb']; ?></span>
                                <svg class="dolitmd-stats-bars__bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">
                                    <rect class="dolitmd-stats-bars__fill dolitmd-stats-bars__fill--delay" width="<?php echo $row['width']; ?>" height="10"></rect>
                                </svg>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-stopwatch"></i><?php echo $langs->trans('TmdStatsNoDone'); ?></div>
            <?php endif; ?>
        </section>

        <?php $late = $stats['late']; ?>
        <section class="dolitmd-stats-card dolitmd-stats-card--third">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-exclamation-triangle"></i><?php echo $langs->trans('TmdStatsLateTitle'); ?></h3>
                <?php if ($late['nb'] > 0) : ?>
                    <a class="dolitmd-stats-card__more" href="<?php echo dol_escape_htmltag($late['url']); ?>"><?php echo $langs->trans('TmdStatsSeeAll') . ' (' . $late['nb'] . ')'; ?><i class="fas fa-arrow-right"></i></a>
                <?php endif; ?>
            </header>
            <?php if (!empty($late['rows'])) : ?>
                <ul class="dolitmd-stats-list">
                    <?php foreach ($late['rows'] as $row) : ?>
                        <li class="dolitmd-stats-list__item">
                            <span class="dolitmd-stats-list__main">
                                <span class="dolitmd-stats-list__title"><?php echo $row['link']; ?></span>
                                <span class="dolitmd-stats-list__meta">
                                    <?php echo $row['thirdparty'] !== '' ? $row['thirdparty'] : '<span class="dolitmd-stats-list__subject">' . dol_escape_htmltag($row['subject']) . '</span>'; ?>
                                    <span class="dolitmd-stats-list__date"><?php echo $langs->trans('TmdStatsDueOn', dol_print_date($row['due'], 'day')); ?></span>
                                </span>
                            </span>
                            <span class="dolitmd-stats-list__value dolitmd-stats-list__value--alert"><?php echo $langs->trans('TmdStatsDaysLate', $row['days']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-check-circle"></i><?php echo $langs->trans('TmdStatsNoLate'); ?></div>
            <?php endif; ?>
        </section>

        <section class="dolitmd-stats-card dolitmd-stats-card--large">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-building"></i><?php echo $langs->trans('TmdStatsCustomers'); ?></h3>
            </header>
            <?php if (!empty($stats['customers'])) : ?>
                <?php // Fixed layout over the whole card: the table never overflows, no scrolling box to cut its edges ?>
                <table class="dolitmd-stats-table">
                    <thead>
                        <tr>
                            <th><?php echo $langs->trans('ThirdParty'); ?></th>
                            <th class="dolitmd-stats-table__nb right"><?php echo $langs->trans('TmdStatsReceivedShort'); ?></th>
                            <th class="dolitmd-stats-table__nb right"><?php echo $langs->trans('TmdStatsDoneShort'); ?></th>
                            <th class="dolitmd-stats-table__time right"><?php echo $langs->trans('TmdStatsMeanTimeShort'); ?></th>
                            <th class="dolitmd-stats-table__nb right"><?php echo $langs->trans('TmdStatsToInvoiceShort'); ?></th>
                            <th class="dolitmd-stats-table__amount right" title="<?php echo dol_escape_htmltag($langs->trans('TmdStatsAmountsValueHelp')); ?>"><?php echo $langs->trans('TmdStatsAmountShort'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($stats['customers'] as $row) : ?>
                            <tr>
                                <td><?php echo $row['thirdparty']; ?></td>
                                <td class="right"><?php echo $row['received']; ?></td>
                                <td class="right"><?php echo $row['done']; ?></td>
                                <td class="right dolitmd-stats-table__time"><?php echo dol_escape_htmltag($row['time']); ?></td>
                                <td class="right"><?php echo $row['toInvoice']; ?></td>
                                <td class="right"><?php echo dol_escape_htmltag($row['amount']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-building"></i><?php echo $langs->trans('TmdStatsNoRequest'); ?></div>
            <?php endif; ?>
        </section>

        <section class="dolitmd-stats-card dolitmd-stats-card--small">
            <header class="dolitmd-stats-card__header">
                <h3 class="dolitmd-stats-card__title"><i class="fas fa-history"></i><?php echo $langs->trans('TmdStatsLastDone'); ?></h3>
                <a class="dolitmd-stats-card__more" href="<?php echo dol_escape_htmltag($stats['kpis'][1]['url']); ?>"><?php echo $langs->trans('TmdStatsSeeAll'); ?><i class="fas fa-arrow-right"></i></a>
            </header>
            <?php if (!empty($stats['lastDone'])) : ?>
                <ul class="dolitmd-stats-feed">
                    <?php foreach ($stats['lastDone'] as $row) : ?>
                        <li class="dolitmd-stats-feed__item">
                            <span class="dolitmd-stats-feed__icon"><i class="fas <?php echo $row['icon']; ?>"></i></span>
                            <span class="dolitmd-stats-feed__main">
                                <span class="dolitmd-stats-feed__label"><?php echo $row['link']; ?><span class="dolitmd-stats-feed__subject"><?php echo dol_escape_htmltag($row['subject']); ?></span></span>
                                <?php if ($row['thirdparty'] !== '') : ?>
                                    <span class="dolitmd-stats-feed__meta"><?php echo $row['thirdparty']; ?></span>
                                <?php endif; ?>
                            </span>
                            <span class="dolitmd-stats-feed__aside">
                                <span class="dolitmd-stats-feed__date"><?php echo dol_print_date($row['date'], 'dayhour', 'tzuserrel'); ?></span>
                                <?php if ($row['user'] !== null) {
                                    echo $row['user']->getNomUrl(-2);
                                } ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else : ?>
                <div class="dolitmd-stats-empty"><i class="fas fa-history"></i><?php echo $langs->trans('TmdStatsNoLastDone'); ?></div>
            <?php endif; ?>
        </section>
    </div>
</div>
