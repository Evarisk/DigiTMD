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
 * \file    class/tmdstats.class.php
 * \ingroup dolitmd
 * \brief   Statistics of the TMD requests, read by view/tmd/tmd_stats.php (core/tpl/dolitmd_tmd_stats.tpl.php)
 */

require_once __DIR__ . '/tmd.class.php';
require_once __DIR__ . '/../lib/dolitmd.lib.php';

/**
 * Class for TmdStats
 *
 * Two families of figures, each label says which one:
 * - over the period chosen (received, done, invoiced): what happened in it, read on the date of the mail, of « done »,
 *   of the invoice, compared with the period before as far into it as the period chosen has gone;
 * - today (late, to invoice): the requests as they are now, whatever the period.
 * Never a deleted request (a merged one is deleted); an erroneous request (a mail that is no request) is only counted
 * as such.
 * The amounts excluding tax are those of the counters above the list (Tmd::bannerFigures()): a request on an invoice
 * weighs its share of it, a request done on no invoice yet the price of the service of the setup for its thirdparty, a
 * request subcontracted the cost of its subcontracting.
 */
class TmdStats
{
    /**
     * @var string[] Periods offered, the month by default
     */
    public const PERIODS = ['month', 'quarter', 'year'];

    /**
     * @var int Months of the chart
     */
    public const NB_MONTHS = 12;

    /**
     * @var int[] Limits, in days, of the buckets of the processing time
     */
    public const DELAY_LIMITS = [1, 3, 7, 15];

    /**
     * @var int Lines of the short lists (late requests, customers, last requests done)
     */
    public const LIST_LIMIT = 8;

    /**
     * @var DoliDB Database handler
     */
    public DoliDB $db;

    /**
     * @var string Period chosen, one of PERIODS
     */
    protected string $period = 'month';

    /**
     * @var int Bounds of the period chosen and of the one it is compared with
     */
    protected int $periodStart = 0;
    protected int $periodEnd = 0;
    protected int $comparisonStart = 0;
    protected int $comparisonEnd = 0;

    /**
     * @var int Person chosen (Tmd::personSql(): who did the request, else the one its ticket is assigned to), 0 for everyone
     */
    protected int $person = 0;

    /**
     * @var int Timestamp the statistics are read at, the same for every figure
     */
    protected int $now = 0;

    /**
     * @var array<int,object> Requests alive (not deleted), keyed by id, dates as timestamps
     */
    protected array $requests = [];

    /**
     * @var Tmd Request, for the SQL of the person and the price of the service
     */
    protected Tmd $tmd;

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db)
    {
        $this->db  = $db;
        $this->now = dol_now();
        $this->tmd = new Tmd($db);
    }

    /**
     * Statistics of the period, everything the page shows, over the requests of a person or of everyone
     *
     * @param  string $period One of PERIODS, the month otherwise
     * @param  int    $person Id of the user (Tmd::personSql()), 0 for everyone
     * @return array
     */
    public function load(string $period, int $person = 0): array
    {
        $this->person = max(0, $person);
        $this->setPeriod($period);
        $this->loadRequests();

        return [
            'person'      => $this->person,
            'period'      => $this->period,
            'periodStart' => $this->periodStart,
            'periodEnd'   => $this->periodEnd,
            'kpis'        => $this->getKpis(),
            'money'       => $this->getMoneyKpis(),
            'chart'       => $this->getChart(),
            'states'      => $this->getStates(),
            'revenue'     => $this->getRevenueChart(),
            'amounts'     => $this->getAmounts(),
            'categories'  => $this->getCategories(),
            'delays'      => $this->getDelays(),
            'late'        => $this->getLate(),
            'customers'   => $this->getCustomers(),
            'lastDone'    => $this->getLastDone(),
        ];
    }

    /**
     * Bounds of the period (month, quarter, year in progress) and of the one before, as far into it as this one has gone
     *
     * @param  string $period One of PERIODS
     * @return void
     */
    protected function setPeriod(string $period): void
    {
        $this->period = in_array($period, self::PERIODS, true) ? $period : 'month';

        $year  = (int) dol_print_date($this->now, '%Y');
        $month = (int) dol_print_date($this->now, '%m');
        switch ($this->period) {
            case 'quarter':
                $start = dol_get_first_day($year, intdiv($month - 1, 3) * 3 + 1);
                $span  = 3;
                break;
            case 'year':
                $start = dol_get_first_day($year, 1);
                $span  = 12;
                break;
            default:
                $start = dol_get_first_day($year, $month);
                $span  = 1;
                break;
        }
        $this->periodStart     = (int) $start;
        $this->periodEnd       = $this->now;
        $this->comparisonStart = (int) dol_time_plus_duree($this->periodStart, -$span, 'm');
        $this->comparisonEnd   = (int) dol_time_plus_duree($this->periodEnd, -$span, 'm');
    }

    /**
     * The requests alive of the entities of the user, read once: a few thousand a year, every figure is counted in PHP
     *
     * @return void
     */
    protected function loadRequests(): void
    {
        $prefix = $this->db->prefix();
        $sql    = 'SELECT t.rowid, t.ref, t.label, t.category, t.status, t.done, t.subcontracted, t.subcontractor_cost, t.invoiced, t.fk_soc, s.nom AS soc_name,'
            . ' t.fk_user_done, t.date_mail, t.date_creation, t.date_due, t.date_done, t.date_invoiced, f.total_ht AS invoice_total, n.nb AS invoice_requests'
            . ' FROM ' . $prefix . 'dolitmd_tmd AS t'
            . ' LEFT JOIN ' . $prefix . 'societe AS s ON s.rowid = t.fk_soc'
            . ' LEFT JOIN ' . $prefix . 'facture AS f ON f.rowid = t.fk_facture'
            // Requests of each invoice, whatever their state: the invoice is shared among all of them (Tmd::bannerFigures())
            . ' LEFT JOIN (SELECT fk_facture, COUNT(rowid) AS nb FROM ' . $prefix . 'dolitmd_tmd WHERE fk_facture > 0 GROUP BY fk_facture) AS n ON n.fk_facture = t.fk_facture'
            . ' WHERE t.entity IN (' . getEntity('tmd') . ') AND t.status >= 0' . $this->tmd->personSql($this->person)
            . ' ORDER BY t.rowid';
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return;
        }
        while ($obj = $this->db->fetch_object($resql)) {
            // Received: the date of the mail, else of the creation (request typed by hand)
            $obj->received      = (int) ($this->db->jdate($obj->date_mail) ?: $this->db->jdate($obj->date_creation));
            $obj->date_due      = (int) $this->db->jdate($obj->date_due);
            $obj->date_done     = (int) $this->db->jdate($obj->date_done);
            $obj->date_invoiced = (int) $this->db->jdate($obj->date_invoiced);
            $obj->status        = (int) $obj->status;
            $obj->invoiced      = (int) $obj->invoiced;
            $obj->category      = Tmd::normalizeCategory($obj->category) ?? '';
            // Share of its invoice (0 without one), cost of its subcontracting (0 when none is typed)
            $obj->share         = $obj->invoice_total !== null && (int) $obj->invoice_requests > 0 ? (float) $obj->invoice_total / (int) $obj->invoice_requests : 0.0;
            $obj->cost          = !empty($obj->subcontracted) ? (float) $obj->subcontractor_cost : 0.0;
            $this->requests[(int) $obj->rowid] = $obj;
        }
        $this->db->free($resql);
    }

    /**
     * The date is between the bounds
     *
     * @param  int  $date  Timestamp, 0 when there is none
     * @param  int  $start First second
     * @param  int  $end   Last second
     * @return bool
     */
    protected function between(int $date, int $start, int $end): bool
    {
        return $date > 0 && $date >= $start && $date <= $end;
    }

    /**
     * The date is in the period chosen
     *
     * @param  int  $date Timestamp, 0 when there is none
     * @return bool
     */
    protected function inPeriod(int $date): bool
    {
        return $this->between($date, $this->periodStart, $this->periodEnd);
    }

    /**
     * A real request: not erroneous
     *
     * @param  object $request Row of loadRequests()
     * @return bool
     */
    protected function isRequest(object $request): bool
    {
        return $request->status !== Tmd::STATUS_ERRONEOUS;
    }

    /**
     * Late today, as Tmd::isLate(): not done, nor subcontracted, nor erroneous, deadline before today
     *
     * @param  object $request Row of loadRequests()
     * @return bool
     */
    protected function isLate(object $request): bool
    {
        return empty($request->done) && empty($request->subcontracted) && $request->date_due > 0 && !in_array($request->status, Tmd::STATES_ASIDE, true)
            && $request->date_due < dol_get_first_hour($this->now);
    }

    /**
     * To invoice today, as the card of the list: done, its invoice not issued yet (none or draft)
     *
     * @param  object $request Row of loadRequests()
     * @return bool
     */
    protected function isToInvoice(object $request): bool
    {
        return $request->status === Tmd::STATUS_DONE && in_array($request->invoiced, [Tmd::INVOICE_NONE, Tmd::INVOICE_DRAFT], true);
    }

    /**
     * Query of the list showing the requests to invoice
     *
     * @return string
     */
    protected function toInvoiceQuery(): string
    {
        return '&search_status[]=' . Tmd::STATUS_DONE . '&search_invoiced[]=' . Tmd::INVOICE_NONE . '&search_invoiced[]=' . Tmd::INVOICE_DRAFT;
    }

    /**
     * Invoiced: its invoice issued or paid, or ticked by hand before (legacy)
     *
     * @param  object $request Row of loadRequests()
     * @return bool
     */
    protected function isBilled(object $request): bool
    {
        return in_array($request->invoiced, Tmd::INVOICES_BILLED, true);
    }

    /**
     * Query of the list showing the requests invoiced (issued, paid, legacy)
     *
     * @return string
     */
    protected function billedQuery(): string
    {
        return implode('', array_map(static fn (int $state): string => '&search_invoiced[]=' . $state, Tmd::INVOICES_BILLED));
    }

    /**
     * Amount excluding tax a request to invoice will be invoiced: the share of its draft, else the price of the service
     * for its thirdparty (its invoice abandoned too, as « Create the invoices » would invoice it again)
     *
     * @param  object $request Row of loadRequests()
     * @return float           0 when it is not to invoice
     */
    protected function toInvoiceAmount(object $request): float
    {
        if (!$this->isToInvoice($request)) {
            return 0.0;
        }

        return $request->invoiced === Tmd::INVOICE_DRAFT ? $request->share : $this->tmd->servicePrice((int) $request->fk_soc);
    }

    /**
     * An amount rounded to the unit, with its currency: « 1 250 € »
     *
     * @param  float  $amount Amount
     * @return string
     */
    public static function money(float $amount): string
    {
        global $conf, $langs;

        // + 0.0: never « -0 € »
        return price(round($amount) + 0.0, 0, $langs, 1, 0, 0, $conf->currency);
    }

    /**
     * Parameters of the list for the requests received over the period chosen, as its menu « Period » would give
     *
     * @return string
     */
    protected function periodQuery(): string
    {
        $day = static fn (int $date): array => [(int) dol_print_date($date, '%Y'), (int) dol_print_date($date, '%m'), (int) dol_print_date($date, '%d')];

        return dolitmd_date_range_params('date_mail', $day($this->periodStart), $day($this->periodEnd));
    }

    /**
     * Processing time of a request done: from its mail to « done », 0 when it cannot be read
     *
     * @param  object $request Row of loadRequests()
     * @return int             Seconds
     */
    protected function processingTime(object $request): int
    {
        return !empty($request->done) && $request->received > 0 && $request->date_done > $request->received ? $request->date_done - $request->received : 0;
    }

    /**
     * A duration in days, one decimal: « 2,4 j », « < 0,1 j » for a few minutes
     *
     * @param  float $seconds Duration
     * @return string
     */
    public static function days(float $seconds): string
    {
        global $langs;

        if ($seconds > 0 && round($seconds / 86400, 1) == 0) {
            return '< ' . $langs->transnoentities('TmdStatsDays', price(0.1, 0, $langs, 0, 0));
        }

        // Rounding 0: the decimal is shown when there is one (« 2,4 j », « 3 j »)
        return $langs->transnoentities('TmdStatsDays', price(round($seconds / 86400, 1), 0, $langs, 0, 0));
    }

    /**
     * Change of a figure against the period before, as a coloured badge
     *
     * @param  float  $value    Figure of the period, a number of requests or an amount
     * @param  float  $previous Figure of the period before
     * @param  string $title    Tooltip of the badge
     * @return string           HTML, empty when there is nothing to compare with
     */
    protected function evolution(float $value, float $previous, string $title): string
    {
        if ($previous <= 0) {
            return '';
        }
        $change = (int) round(($value - $previous) / $previous * 100);
        $state  = $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat');

        return '<span class="dolitmd-stats-evolution dolitmd-stats-evolution--' . $state . '" title="' . dol_escape_htmltag($title) . '">' . ($change > 0 ? '+' : '') . $change . '&nbsp;%</span>';
    }

    /**
     * URL of the list of the requests, with more criteria, for the person chosen
     *
     * @param  string $query Criteria, each one starting with &
     * @return string
     */
    protected function listUrl(string $query = ''): string
    {
        return dol_buildpath('/saturne/view/saturne_list.php', 1) . '?object_type=tmd&mainmenu=dolitmd&leftmenu=tmd' . $query . ($this->person > 0 ? '&search_tmd_user=' . $this->person : '');
    }

    /**
     * Criteria of the late requests, as the quick filter « Late » of the list: not done, pending, deadline yesterday at
     * the latest
     *
     * @return string
     */
    protected function lateQuery(): string
    {
        $yesterday = dol_time_plus_duree($this->now, -1, 'd');

        return '&search_done=0&search_subcontracted=0&search_status[]=' . Tmd::STATUS_PENDING . '&search_date_due_dtendday=' . dol_print_date($yesterday, '%d')
            . '&search_date_due_dtendmonth=' . dol_print_date($yesterday, '%m') . '&search_date_due_dtendyear=' . dol_print_date($yesterday, '%Y');
    }

    /**
     * Text of the comparison with the period before
     *
     * @return string
     */
    protected function comparedWith(): string
    {
        global $langs;

        return $langs->transnoentities('TmdStatsComparedWith', dol_print_date($this->comparisonStart, 'day'), dol_print_date($this->comparisonEnd, 'day'));
    }

    /**
     * The three key figures of the processing: received, done, in time
     *
     * @return array<int,array{tone:string,icon:string,title:string,value:string,evolution:string,detail:string,alert:string,url:string}>
     */
    protected function getKpis(): array
    {
        global $langs;

        $count = ['received' => 0, 'previousReceived' => 0, 'subcontracted' => 0, 'erroneous' => 0, 'done' => 0, 'previousDone' => 0, 'late' => 0, 'withDue' => 0, 'inTime' => 0];
        $times = [];
        foreach ($this->requests as $request) {
            $count['late'] += $this->isLate($request) ? 1 : 0;
            if (!$this->isRequest($request)) {
                $count['erroneous'] += $this->inPeriod($request->received) ? 1 : 0;
                continue;
            }
            if ($this->inPeriod($request->received)) {
                $count['received']++;
                $count['subcontracted'] += !empty($request->subcontracted) ? 1 : 0;
            }
            $count['previousReceived'] += $this->between($request->received, $this->comparisonStart, $this->comparisonEnd) ? 1 : 0;
            if (empty($request->done)) {
                continue;
            }
            $count['previousDone'] += $this->between($request->date_done, $this->comparisonStart, $this->comparisonEnd) ? 1 : 0;
            if (!$this->inPeriod($request->date_done)) {
                continue;
            }
            $count['done']++;
            $time = $this->processingTime($request);
            if ($time > 0) {
                $times[] = $time;
            }
            // In time: done on its deadline at the latest (a date, the whole day counts)
            if ($request->date_due > 0) {
                $count['withDue']++;
                $count['inTime'] += $request->date_done < $request->date_due + 86400 ? 1 : 0;
            }
        }

        sort($times);
        $nbTimes = count($times);
        $median  = $nbTimes > 0 ? ($nbTimes % 2 ? $times[intdiv($nbTimes, 2)] : ($times[$nbTimes / 2 - 1] + $times[$nbTimes / 2]) / 2) : 0;
        $compare = $this->comparedWith();

        $receivedDetail = [$langs->transnoentities('TmdStatsSubcontractedNb', $count['subcontracted'])];
        if ($count['erroneous'] > 0) {
            $receivedDetail[] = $langs->transnoentities('TmdStatsErroneousNb', $count['erroneous']);
        }

        return [
            [
                'tone'      => 'received',
                'icon'      => 'fas fa-inbox',
                'title'     => $langs->transnoentities('TmdStatsReceived'),
                'value'     => (string) $count['received'],
                'evolution' => $this->evolution($count['received'], $count['previousReceived'], $compare),
                'detail'    => implode(' · ', $receivedDetail),
                'alert'     => '',
                'url'       => $this->listUrl(),
            ],
            [
                'tone'      => 'done',
                'icon'      => 'fas fa-check',
                'title'     => $langs->transnoentities('TmdStatsDone'),
                'value'     => (string) $count['done'],
                'evolution' => $this->evolution($count['done'], $count['previousDone'], $compare),
                'detail'    => $nbTimes > 0 ? $langs->transnoentities('TmdStatsTimes', self::days(array_sum($times) / $nbTimes), self::days($median)) : $langs->transnoentities('TmdStatsNoTime'),
                'alert'     => '',
                'url'       => $this->listUrl('&search_status[]=' . Tmd::STATUS_DONE),
            ],
            [
                'tone'      => 'delay',
                'icon'      => 'fas fa-stopwatch',
                'title'     => $langs->transnoentities('TmdStatsInTime'),
                'value'     => $count['withDue'] > 0 ? round($count['inTime'] * 100 / $count['withDue']) . '&nbsp;%' : '-',
                'evolution' => '',
                'detail'    => $langs->transnoentities('TmdStatsInTimeDetail', $count['inTime'], $count['withDue']),
                'alert'     => $count['late'] > 0 ? $langs->transnoentities('TmdStatsLateNb', $count['late']) : '',
                'url'       => $count['late'] > 0 ? $this->listUrl($this->lateQuery()) : $this->listUrl(),
            ],
        ];
    }

    /**
     * The three key figures of the money, excluding tax: invoiced over the period (the date of the invoice), to invoice
     * today, cost of the subcontracting of the requests received over the period
     *
     * @return array<int,array{tone:string,icon:string,title:string,value:string,evolution:string,detail:string,alert:string,help:string,url:string}>
     */
    protected function getMoneyKpis(): array
    {
        global $langs;

        $sum = ['revenue' => 0.0, 'previousRevenue' => 0.0, 'paid' => 0.0, 'billed' => 0, 'toInvoice' => 0.0, 'nbToInvoice' => 0, 'drafts' => 0, 'cost' => 0.0, 'subcontracted' => 0];
        foreach ($this->requests as $request) {
            if (!$this->isRequest($request)) {
                continue;
            }
            if ($this->isToInvoice($request)) {
                $sum['nbToInvoice']++;
                $sum['drafts']    += $request->invoiced === Tmd::INVOICE_DRAFT ? 1 : 0;
                $sum['toInvoice'] += $this->toInvoiceAmount($request);
            }
            if (!empty($request->subcontracted) && $this->inPeriod($request->received)) {
                $sum['subcontracted']++;
                $sum['cost'] += $request->cost;
            }
            if (!$this->isBilled($request)) {
                continue;
            }
            // Invoiced over the period: the date of the invoice, once issued
            $sum['previousRevenue'] += $this->between($request->date_invoiced, $this->comparisonStart, $this->comparisonEnd) ? $request->share : 0.0;
            if ($this->inPeriod($request->date_invoiced)) {
                $sum['billed']++;
                $sum['revenue'] += $request->share;
                $sum['paid']    += $request->invoiced === Tmd::INVOICE_PAID ? $request->share : 0.0;
            }
        }

        $unit = '<span class="dolitmd-stats-kpi__unit">' . $langs->trans('TmdStatsExclTax') . '</span>';

        return [
            [
                'tone'      => 'revenue',
                'icon'      => 'fas fa-euro-sign',
                'title'     => $langs->transnoentities('TmdStatsRevenue'),
                'value'     => dol_escape_htmltag(self::money($sum['revenue'])) . $unit,
                'evolution' => $this->evolution($sum['revenue'], $sum['previousRevenue'], $this->comparedWith()),
                'detail'    => $langs->transnoentities('TmdStatsRevenueDetail', $sum['billed'], self::money($sum['paid'])),
                'alert'     => '',
                'help'      => $langs->transnoentities('TmdStatsRevenueHelp'),
                'url'       => $this->listUrl($this->billedQuery()),
            ],
            [
                'tone'      => 'invoice',
                'icon'      => 'fas fa-file-invoice-dollar',
                'title'     => $langs->transnoentities('TmdStatsToInvoice'),
                'value'     => dol_escape_htmltag(self::money($sum['toInvoice'])) . $unit,
                'evolution' => '',
                'detail'    => $langs->transnoentities('TmdStatsToInvoiceDetail', $sum['nbToInvoice'], $sum['drafts']),
                'alert'     => '',
                'help'      => $langs->transnoentities('TmdToInvoiceAmountHelp'),
                'url'       => $this->listUrl($this->toInvoiceQuery()),
            ],
            [
                'tone'      => 'subcontracted',
                'icon'      => 'fas fa-people-arrows',
                'title'     => $langs->transnoentities('TmdStatsSubcontracting'),
                'value'     => dol_escape_htmltag(self::money($sum['cost'])) . $unit,
                'evolution' => '',
                'detail'    => $langs->transnoentities('TmdStatsSubcontractingDetail', $sum['subcontracted']),
                'alert'     => '',
                'help'      => $langs->transnoentities('TmdSubcontractedAmountHelp'),
                'url'       => $this->listUrl('&search_subcontracted=1' . $this->periodQuery()),
            ],
        ];
    }

    /**
     * Requests received each of the last twelve months, next to the same month one year earlier (whatever the period)
     *
     * @return array{months:array,scale:float,ticks:array,total:float,totalLabel:string,evolution:string}
     */
    protected function getChart(): array
    {
        return $this->monthly(function (object $request): ?array {
            return $this->isRequest($request) ? [$request->received, 1] : null;
        }, static fn (float $value): string => (string) (int) $value, 'TmdStatsChartCompared');
    }

    /**
     * Amount excluding tax invoiced each of the last twelve months (the date of the invoice), next to the same month one
     * year earlier (whatever the period)
     *
     * @return array{months:array,scale:float,ticks:array,total:float,totalLabel:string,evolution:string}
     */
    protected function getRevenueChart(): array
    {
        return $this->monthly(function (object $request): ?array {
            return $this->isRequest($request) && $this->isBilled($request) ? [$request->date_invoiced, $request->share] : null;
        }, [self::class, 'money'], 'TmdStatsChartCompared');
    }

    /**
     * Figure of each of the last twelve months, next to the same month one year earlier
     *
     * @param  callable $figureOf Request => [its date, what it weighs], null when it does not count
     * @param  callable $format   Figure => its text
     * @param  string   $compared Translation key of the tooltip of the change of the total
     * @return array{months:array,scale:float,ticks:array,total:float,totalLabel:string,evolution:string}
     */
    protected function monthly(callable $figureOf, callable $format, string $compared): array
    {
        global $langs;

        $first  = dol_get_first_day((int) dol_print_date($this->now, '%Y'), (int) dol_print_date($this->now, '%m'));
        $sums   = [];
        foreach ($this->requests as $request) {
            $figure = $figureOf($request);
            if ($figure !== null && $figure[0] > 0) {
                $month        = dol_print_date($figure[0], '%Y-%m');
                $sums[$month] = ($sums[$month] ?? 0) + $figure[1];
            }
        }

        $months = [];
        $max    = 0;
        for ($i = self::NB_MONTHS - 1; $i >= 0; $i--) {
            $start    = dol_time_plus_duree($first, -$i, 'm');
            $before   = dol_time_plus_duree($start, -12, 'm');
            $current  = (float) ($sums[dol_print_date($start, '%Y-%m')] ?? 0);
            $previous = (float) ($sums[dol_print_date($before, '%Y-%m')] ?? 0);
            $months[] = [
                'label'         => dol_print_date($start, '%b'),
                'name'          => dol_print_date($start, '%B'),
                'title'         => dol_print_date($start, '%B %Y'),
                'previousTitle' => dol_print_date($before, '%B %Y'),
                'current'       => $current,
                'previous'      => $previous,
                'currentLabel'  => $format($current),
                'previousLabel' => $format($previous),
                'evolution'     => $previous > 0 ? ($current >= $previous ? '+' : '') . round(($current - $previous) / $previous * 100) . ' %' : '',
            ];
            $max = max($max, $current, $previous);
        }

        // Four steps of 1, 2 or 5 times a power of ten: whole figures on the axis
        $raw  = max(1, $max / 4);
        $unit = pow(10, floor(log10($raw)));
        $step = $unit;
        foreach ([1, 2, 5, 10] as $factor) {
            if ($raw <= $factor * $unit) {
                $step = $factor * $unit;
                break;
            }
        }
        $step  = max(1, (int) $step);
        $total = (float) array_sum(array_column($months, 'current'));
        $ticks = [];
        foreach ([4, 3, 2, 1, 0] as $times) {
            // The axis without currency: the title of the card says it
            $ticks[] = price($step * $times, 0, $langs, 1, 0, 0);
        }

        return [
            'months'     => $months,
            'scale'      => $step * 4,
            'ticks'      => $ticks,
            'total'      => $total,
            'totalLabel' => $format($total),
            'evolution'  => $this->evolution($total, (float) array_sum(array_column($months, 'previous')), $langs->transnoentities($compared)),
        ];
    }

    /**
     * State today of the requests received over the period, a bar each
     *
     * @return array{rows:array,max:int,late:int,lateUrl:string}
     */
    protected function getStates(): array
    {
        global $langs;

        // Pending, done to invoice, invoiced (issued, not paid), paid: one each. Subcontracted: among all of them
        $states = [
            'pending'       => ['TmdStatusPending', '&search_status[]=' . Tmd::STATUS_PENDING],
            'done'          => ['TmdStatusDoneToInvoice', $this->toInvoiceQuery()],
            'invoiced'      => ['TmdInvoicedPlural', '&search_invoiced[]=' . Tmd::INVOICE_ISSUED . '&search_invoiced[]=' . Tmd::INVOICE_LEGACY],
            'paid'          => ['TmdPaidPlural', '&search_invoiced[]=' . Tmd::INVOICE_PAID],
            'subcontracted' => ['TmdSubcontractedPlural', '&search_subcontracted=1'],
        ];
        $counts = array_fill_keys(array_keys($states), 0);
        $late   = 0;
        foreach ($this->requests as $request) {
            $late += $this->isLate($request) ? 1 : 0;
            if (!$this->isRequest($request) || !$this->inPeriod($request->received)) {
                continue;
            }
            if ($request->invoiced === Tmd::INVOICE_PAID) {
                $counts['paid']++;
            } elseif (in_array($request->invoiced, Tmd::INVOICES_BILLED, true)) {
                $counts['invoiced']++;
            } elseif ($request->status === Tmd::STATUS_DONE) {
                $counts['done']++;
            } else {
                $counts['pending']++;
            }
            $counts['subcontracted'] += !empty($request->subcontracted) ? 1 : 0;
        }

        $rows = [];
        foreach ($states as $tone => $state) {
            $rows[] = ['label' => $langs->transnoentities($state[0]), 'tone' => $tone, 'nb' => $counts[$tone], 'url' => $this->listUrl($state[1])];
        }

        return ['rows' => $this->withWidths($rows), 'max' => max($counts), 'late' => $late, 'lateUrl' => $this->listUrl($this->lateQuery())];
    }

    /**
     * Width of the bar of each row of a card, in % of the largest figure of the card
     *
     * @param  array<int,array> $rows   Rows of the card
     * @param  string           $figure Key of the figure of a row: its number of requests, or its amount
     * @return array                    Rows with their width
     */
    protected function withWidths(array $rows, string $figure = 'nb'): array
    {
        $max = max(array_column($rows, $figure) ?: [0]);
        foreach ($rows as $key => $row) {
            $rows[$key]['width'] = $max > 0 ? round(max(0, $row[$figure]) / $max * 100, 1) : 0;
        }

        return $rows;
    }

    /**
     * Amounts excluding tax of the requests received over the period, as the counters above the list for the same
     * period: to invoice, invoiced, paid, a bar each; the cost of the subcontracting; what is left once it is paid
     *
     * @return array{rows:array,max:float,value:string,margin:string}
     */
    protected function getAmounts(): array
    {
        global $langs;

        // Invoiced: issued or legacy (ticked by hand before), not paid. Subcontracted: among all of them, its cost
        $amounts = [
            'done'          => ['TmdStatusDoneToInvoice', $this->toInvoiceQuery(), 'TmdToInvoiceAmountHelp'],
            'invoiced'      => ['TmdInvoicedPlural', '&search_invoiced[]=' . Tmd::INVOICE_ISSUED . '&search_invoiced[]=' . Tmd::INVOICE_LEGACY, 'TmdInvoiceAmountHelp'],
            'paid'          => ['TmdPaidPlural', '&search_invoiced[]=' . Tmd::INVOICE_PAID, 'TmdInvoiceAmountHelp'],
            'subcontracted' => ['TmdStatsSubcontractingCost', '&search_subcontracted=1', 'TmdSubcontractedAmountHelp'],
        ];
        $sums   = array_fill_keys(array_keys($amounts), 0.0);
        $counts = array_fill_keys(array_keys($amounts), 0);
        foreach ($this->requests as $request) {
            if (!$this->isRequest($request) || !$this->inPeriod($request->received)) {
                continue;
            }
            if ($this->isToInvoice($request)) {
                $counts['done']++;
                $sums['done'] += $this->toInvoiceAmount($request);
            } elseif ($request->invoiced === Tmd::INVOICE_PAID) {
                $counts['paid']++;
                $sums['paid'] += $request->share;
            } elseif ($this->isBilled($request)) {
                $counts['invoiced']++;
                $sums['invoiced'] += $request->share;
            }
            if (!empty($request->subcontracted)) {
                $counts['subcontracted']++;
                $sums['subcontracted'] += $request->cost;
            }
        }

        $rows = [];
        foreach ($amounts as $tone => $amount) {
            $rows[] = [
                'label'  => $langs->transnoentities($amount[0]),
                'tone'   => $tone,
                'amount' => $sums[$tone],
                'value'  => self::money($sums[$tone]),
                'nb'     => $counts[$tone],
                'help'   => $langs->transnoentities($amount[2]),
                'url'    => $this->listUrl($amount[1] . $this->periodQuery()),
            ];
        }
        $value = $sums['done'] + $sums['invoiced'] + $sums['paid'];

        return [
            'rows'   => $this->withWidths($rows, 'amount'),
            'max'    => max(max($sums), max($counts)),
            'value'  => $langs->transnoentities('TmdAmountExclTax', self::money($value)),
            'margin' => $langs->transnoentities('TmdAmountExclTax', self::money($value - $sums['subcontracted'])),
        ];
    }

    /**
     * Category of the requests received over the period, a bar each
     *
     * @return array{rows:array,max:int}
     */
    protected function getCategories(): array
    {
        global $langs;

        $counts = ['ADR' => 0, 'IATA' => 0, 'IMDG' => 0, '' => 0];
        foreach ($this->requests as $request) {
            if ($this->isRequest($request) && $this->inPeriod($request->received)) {
                $counts[$request->category]++;
            }
        }

        $rows = [];
        foreach ($counts as $category => $nb) {
            $rows[] = [
                'label' => $category !== '' ? $category : $langs->transnoentities('TmdStatsNoCategory'),
                'icon'  => Tmd::CATEGORY_PICTOS[$category] ?? 'fa-question',
                'tone'  => $category !== '' ? strtolower($category) : 'none',
                'nb'    => $nb,
                'url'   => $category !== '' ? $this->listUrl('&search_category=' . $category) : '',
            ];
        }

        return ['rows' => $this->withWidths($rows), 'max' => max($counts)];
    }

    /**
     * Processing time of the requests done over the period, by buckets of days
     *
     * @return array{rows:array,max:int,nb:int}
     */
    protected function getDelays(): array
    {
        global $langs;

        $rows     = [];
        $previous = 0;
        foreach (self::DELAY_LIMITS as $limit) {
            $rows[]   = ['label' => $previous === 0 ? $langs->transnoentities('TmdStatsUnderDays', $limit) : $langs->transnoentities('TmdStatsBetweenDays', $previous, $limit), 'from' => $previous * 86400, 'to' => $limit * 86400, 'nb' => 0];
            $previous = $limit;
        }
        $rows[] = ['label' => $langs->transnoentities('TmdStatsOverDays', $previous), 'from' => $previous * 86400, 'to' => 0, 'nb' => 0];

        foreach ($this->requests as $request) {
            $time = $this->isRequest($request) && $this->inPeriod($request->date_done) ? $this->processingTime($request) : 0;
            if ($time <= 0) {
                continue;
            }
            foreach ($rows as $key => $row) {
                if ($time >= $row['from'] && (empty($row['to']) || $time < $row['to'])) {
                    $rows[$key]['nb']++;
                    break;
                }
            }
        }
        $counts = array_column($rows, 'nb');

        return ['rows' => $this->withWidths($rows), 'max' => max($counts), 'nb' => array_sum($counts)];
    }

    /**
     * Requests late today, the most late first
     *
     * @return array{rows:array,nb:int,url:string}
     */
    protected function getLate(): array
    {
        $late = array_filter($this->requests, [$this, 'isLate']);
        uasort($late, static function ($a, $b) {
            return $a->date_due <=> $b->date_due;
        });

        $tmd   = new Tmd($this->db);
        $today = dol_get_first_hour($this->now);
        $rows  = [];
        foreach (array_slice($late, 0, self::LIST_LIMIT, true) as $id => $request) {
            $tmd->id     = $id;
            $tmd->ref    = $request->ref;
            $tmd->label  = $request->label;
            $tmd->status = $request->status;
            $rows[]      = [
                'link'       => $tmd->getNomUrl(1),
                'subject'    => (string) $request->label,
                'thirdparty' => $this->thirdparty($request),
                'due'        => $request->date_due,
                'days'       => (int) floor(($today - $request->date_due) / 86400),
            ];
        }

        return ['rows' => $rows, 'nb' => count($late), 'url' => $this->listUrl($this->lateQuery())];
    }

    /**
     * Customers with the most requests received over the period: received, done, mean processing time, to invoice, their
     * amount excluding tax (to invoice, invoiced and paid, as the card of the amounts)
     *
     * @return array<int,array{thirdparty:string,received:int,done:int,time:string,toInvoice:int,amount:string}>
     */
    protected function getCustomers(): array
    {
        global $langs;

        $perSoc = [];
        foreach ($this->requests as $request) {
            if (!$this->isRequest($request) || !$this->inPeriod($request->received)) {
                continue;
            }
            $socId = (int) $request->fk_soc;
            if (!isset($perSoc[$socId])) {
                $perSoc[$socId] = ['request' => $request, 'received' => 0, 'done' => 0, 'times' => [], 'toInvoice' => 0, 'amount' => 0.0];
            }
            $perSoc[$socId]['received']++;
            $perSoc[$socId]['done']      += !empty($request->done) ? 1 : 0;
            $perSoc[$socId]['toInvoice'] += $this->isToInvoice($request) ? 1 : 0;
            $perSoc[$socId]['amount']    += $this->isToInvoice($request) ? $this->toInvoiceAmount($request) : ($this->isBilled($request) ? $request->share : 0.0);
            $time = $this->processingTime($request);
            if ($time > 0) {
                $perSoc[$socId]['times'][] = $time;
            }
        }
        uasort($perSoc, static function ($a, $b) {
            return $b['received'] <=> $a['received'];
        });

        $rows = [];
        foreach (array_slice($perSoc, 0, self::LIST_LIMIT, true) as $socId => $line) {
            $rows[] = [
                'thirdparty' => $socId > 0 ? $this->thirdparty($line['request']) : '<span class="opacitymedium">' . $langs->trans('TmdStatsNoThirdparty') . '</span>',
                'received'   => $line['received'],
                'done'       => $line['done'],
                'time'       => !empty($line['times']) ? self::days(array_sum($line['times']) / count($line['times'])) : '-',
                'toInvoice'  => $line['toInvoice'],
                'amount'     => self::money($line['amount']),
            ];
        }

        return $rows;
    }

    /**
     * The last requests done, whatever the period: who did it and when
     *
     * @return array<int,array{icon:string,link:string,subject:string,thirdparty:string,date:int,user:?User}>
     */
    protected function getLastDone(): array
    {
        $done = array_filter($this->requests, static function ($request) {
            return !empty($request->done) && $request->date_done > 0 && $request->status !== Tmd::STATUS_ERRONEOUS;
        });
        uasort($done, static function ($a, $b) {
            return $b->date_done <=> $a->date_done;
        });

        $tmd   = new Tmd($this->db);
        $users = [];
        $rows  = [];
        foreach (array_slice($done, 0, self::LIST_LIMIT, true) as $id => $request) {
            $userId = (int) $request->fk_user_done;
            if ($userId > 0 && !array_key_exists($userId, $users)) {
                $user           = new User($this->db);
                $users[$userId] = $user->fetch($userId) > 0 ? $user : null;
            }
            $tmd->id     = $id;
            $tmd->ref    = $request->ref;
            $tmd->label  = $request->label;
            $tmd->status = $request->status;
            $rows[]      = [
                'icon'       => Tmd::CATEGORY_PICTOS[$request->category] ?? 'fa-truck-moving',
                'link'       => $tmd->getNomUrl(1),
                'subject'    => (string) $request->label,
                'thirdparty' => $this->thirdparty($request),
                'date'       => $request->date_done,
                'user'       => $userId > 0 ? $users[$userId] : null,
            ];
        }

        return $rows;
    }

    /**
     * Link to the thirdparty of a request, empty without one
     *
     * @param  object $request Row of loadRequests()
     * @return string
     */
    protected function thirdparty(object $request): string
    {
        if ((int) $request->fk_soc <= 0) {
            return '';
        }
        require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
        $societe       = new Societe($this->db);
        $societe->id   = (int) $request->fk_soc;
        $societe->name = (string) $request->soc_name;

        return $societe->getNomUrl(1);
    }
}
