<?php
/* Copyright (C) 2023-2026 EVARISK <technique@evarisk.com>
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
 * \file    lib/dolitmd.lib.php
 * \ingroup dolitmd
 * \brief   Library files with common functions for DoliTMD
 */

/**
 * Prepare admin pages header
 *
 * @return array Array of tabs
 */
function dolitmd_admin_prepare_head(): array
{
    global $conf, $langs;

    saturne_load_langs();

    $h    = 0;
    $head = [];

    $head[$h][0] = dol_buildpath('/dolitmd/admin/setup.php', 1);
    $head[$h][1] = '<i class="fas fa-cog pictofixedwidth"></i>' . $langs->trans('ModuleSettings');
    $head[$h][2] = 'settings';
    $h++;

    $head[$h][0] = dol_buildpath('/saturne/admin/about.php', 1) . '?module_name=DoliTMD';
    $head[$h][1] = '<i class="fab fa-readme pictofixedwidth"></i>' . $langs->trans('About');
    $head[$h][2] = 'about';
    $h++;

    complete_head_from_modules($conf, $langs, null, $head, $h, 'dolitmd@dolitmd');
    complete_head_from_modules($conf, $langs, null, $head, $h, 'dolitmd@dolitmd', 'remove');

    return $head;
}

/**
 * Style and script of the module, for a page that does not load them by itself (the generic list of Saturne).
 * The date of the file goes in the address: a new version is never read from the cache of the browser.
 *
 * @return string Tags for the head of the page
 */
function dolitmd_assets_html(): string
{
    $out = '';
    foreach (['css/dolitmd.min.css', 'js/dolitmd.min.js'] as $file) {
        $path = dol_buildpath('/dolitmd/' . $file, 0);
        if (!file_exists($path)) {
            continue;
        }
        $url = dol_buildpath('/dolitmd/' . $file, 1) . '?v=' . filemtime($path);
        $out .= substr($file, -3) === '.js'
            ? '<script src="' . dol_escape_htmltag($url) . '"></script>'
            : '<link rel="stylesheet" type="text/css" href="' . dol_escape_htmltag($url) . '">';
    }

    return $out;
}

/**
 * Done or subcontracted of a TMD request as a picto, coloured when it is so, saved at once by js/modules/tmd.js (a
 * real checkbox lies under the picto: keyboard, screen readers)
 *
 * @param  Tmd    $object   TMD request
 * @param  string $field    done or subcontracted
 * @param  bool   $canWrite The user may change it
 * @return string           HTML of the picto
 */
function dolitmd_flag_html(Tmd $object, string $field, bool $canWrite): string
{
    global $langs;

    $ticked = !empty($object->$field);
    if ($field == 'done') {
        $title = $langs->transnoentities($ticked ? 'TmdDone' : 'TmdNotDone');
        if ($ticked && !empty($object->date_done)) {
            $title .= ' : ' . dol_print_date($object->date_done, 'dayhour', 'tzuserrel');
        }
        $icon = 'fa-check-circle';
    } else {
        $title = $langs->transnoentities($ticked ? 'TmdSubcontracted' : 'TmdNotSubcontracted');
        if ($ticked && (int) $object->fk_subcontractor > 0) {
            $title .= ' : ' . dolitmd_thirdparty_name((int) $object->fk_subcontractor);
        }
        if ($ticked && (string) $object->subcontractor_ref !== '') {
            $title .= ' (' . $object->subcontractor_ref . ')';
        }
        $icon = 'fa-people-arrows';
    }
    if ($canWrite) {
        $title .= ' — ' . $langs->transnoentities($ticked ? 'TmdClickToCancel' : 'TmdClickToSet');
    }

    $out  = '<label class="dolitmd-flag dolitmd-flag--' . dol_escape_htmltag($field) . ($ticked ? ' dolitmd-flag--on' : '') . ($canWrite ? '' : ' dolitmd-flag--readonly') . ' classfortooltip" title="' . dol_escape_htmltag($title) . '">';
    $out .= '<input type="checkbox" class="dolitmd-flag-input" data-id="' . ((int) $object->id) . '" data-field="' . dol_escape_htmltag($field) . '"';
    $out .= ' data-url="' . dol_escape_htmltag(dol_buildpath('/dolitmd/ajax/tmd.php', 1)) . '" data-error="' . dol_escape_htmltag($langs->transnoentities('TmdFlagError')) . '"';
    $out .= ($ticked ? ' checked' : '') . ($canWrite ? '' : ' disabled') . ' aria-label="' . dol_escape_htmltag($title) . '">';
    $out .= '<span class="dolitmd-flag-icon" aria-hidden="true"><i class="fas ' . $icon . '"></i></span>';
    $out .= '</label>';

    return $out;
}

/**
 * Invoicing of a TMD request as a picto, read on its invoice, never clicked: soft red not invoiced yet (nothing to do
 * for an erroneous one: faint), amber a draft, blue invoiced, green paid
 *
 * @param  Tmd    $object TMD request
 * @return string         HTML of the picto
 */
function dolitmd_invoice_state_html(Tmd $object): string
{
    global $langs;

    $state = array_key_exists((int) $object->invoiced, Tmd::INVOICE_LABELS) ? (int) $object->invoiced : Tmd::INVOICE_NONE;
    $title = $langs->transnoentities(Tmd::INVOICE_LABELS[$state]);
    if (in_array($state, Tmd::INVOICES_BILLED, true) && !empty($object->date_invoiced)) {
        $title .= ' : ' . dol_print_date($object->date_invoiced, 'day', 'tzuserrel');
    }
    $title .= ' — ' . $langs->transnoentities('TmdInvoicedFollowsInvoice');
    $icons = [Tmd::INVOICE_NONE => 'fa-file-invoice-dollar', Tmd::INVOICE_DRAFT => 'fa-file-invoice', Tmd::INVOICE_ISSUED => 'fa-file-invoice-dollar', Tmd::INVOICE_PAID => 'fa-coins', Tmd::INVOICE_LEGACY => 'fa-file-invoice-dollar'];
    $class = 'dolitmd-flag dolitmd-flag--invoiced dolitmd-flag--readonly dolitmd-invoice--' . $state . ((int) $object->status === Tmd::STATUS_ERRONEOUS ? ' dolitmd-invoice--aside' : '');

    return '<span class="' . $class . ' classfortooltip" title="' . dol_escape_htmltag($title) . '" data-id="' . ((int) $object->id) . '" data-field="invoiced" role="img" aria-label="' . dol_escape_htmltag($title) . '">'
        . '<span class="dolitmd-flag-icon" aria-hidden="true"><i class="fas ' . $icons[$state] . '"></i></span></span>';
}

/**
 * Done, subcontracted and invoiced side by side: the column « Follow-up » of the list, then the invoice of the
 * request. Its state too, for js/modules/tmd.js (row of an erroneous request greyed, column « State » hidden or not)
 *
 * @param  Tmd    $object   TMD request
 * @param  bool   $canWrite The user may change them
 * @return string           HTML of the three pictos (and of the link to the invoice)
 */
function dolitmd_flags_html(Tmd $object, bool $canWrite): string
{
    return '<span class="dolitmd-flags" data-id="' . ((int) $object->id) . '" data-dolitmd-state="' . ((int) $object->status) . '">' . dolitmd_flag_html($object, 'done', $canWrite)
        . dolitmd_flag_html($object, 'subcontracted', $canWrite) . dolitmd_invoice_state_html($object) . dolitmd_invoice_html($object) . '</span>';
}

/**
 * Name of a thirdparty (the subcontractor of a request), read once per page
 *
 * @param  int    $socId Thirdparty
 * @return string        Its name, empty when unknown
 */
function dolitmd_thirdparty_name(int $socId): string
{
    global $db;

    static $names = [];
    if (!array_key_exists($socId, $names)) {
        $obj            = $db->getRow('SELECT nom FROM ' . $db->prefix() . 'societe WHERE rowid = ' . $socId);
        $names[$socId] = is_object($obj) ? (string) $obj->nom : '';
    }

    return $names[$socId];
}

/**
 * Link to the invoice of a request (made by « Create the invoices »: a draft first), whatever its state, for those who
 * may read the invoices
 *
 * @param  Tmd    $object TMD request
 * @return string         HTML of the link, empty when none
 */
function dolitmd_invoice_html(Tmd $object): string
{
    global $db, $user;

    static $invoices = [];

    $invoiceId = (int) $object->fk_facture;
    if ($invoiceId <= 0 || !isModEnabled('invoice') || !$user->hasRight('facture', 'lire')) {
        return '';
    }
    if (!array_key_exists($invoiceId, $invoices)) {
        require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
        $invoice               = new Facture($db);
        $invoices[$invoiceId]  = $invoice->fetch($invoiceId) > 0 ? $invoice->getNomUrl(1, '', 0, 0, '', 0, 0, 0) : '';
    }

    return $invoices[$invoiceId] !== '' ? '<span class="dolitmd-invoice-link">' . $invoices[$invoiceId] . '</span>' : '';
}

/**
 * Deadline of a TMD request in the list: red « Late » when passed and not done, orange within two days (neither for a
 * subcontracted or erroneous request, never late)
 *
 * @param  Tmd    $object TMD request
 * @return string         HTML of the deadline
 */
function dolitmd_due_html(Tmd $object): string
{
    global $langs;

    if (empty($object->date_due)) {
        return '';
    }
    $due   = is_numeric($object->date_due) ? (int) $object->date_due : (int) $object->db->jdate($object->date_due);
    $today = dol_get_first_hour(dol_now());
    $date  = dol_escape_htmltag(dol_print_date($due, 'day', 'tzuserrel'));

    if (!empty($object->done)) {
        return '<span class="dolitmd-due dolitmd-due--done">' . $date . '</span>';
    }
    if (in_array((int) $object->status, Tmd::STATES_ASIDE, true) || !empty($object->subcontracted)) {
        return '<span class="dolitmd-due">' . $date . '</span>';
    }
    if ($due < $today) {
        $days = (int) floor(($today - $due) / 86400) + 1;
        return '<span class="dolitmd-due dolitmd-due--late classfortooltip" title="' . dol_escape_htmltag($langs->transnoentities('TmdLateSince', $days)) . '">'
            . $date . ' <span class="dolitmd-due-badge"><i class="fas fa-exclamation-triangle"></i> ' . dol_escape_htmltag($langs->transnoentities('TmdLate')) . '</span></span>';
    }
    if ($due < $today + 3 * 86400) {
        return '<span class="dolitmd-due dolitmd-due--soon classfortooltip" title="' . dol_escape_htmltag($langs->transnoentities('TmdDueSoon')) . '">' . $date . '</span>';
    }

    return '<span class="dolitmd-due">' . $date . '</span>';
}

/**
 * Mass actions of the states of the list
 *
 * @return array<string,array{state:int,label:string,stateLabel:string,icon:string}> Code of the mass action => state
 */
function dolitmd_mass_states(): array
{
    return [
        'tmddone'      => ['state' => Tmd::STATUS_DONE, 'label' => 'TmdMassToDone', 'stateLabel' => 'TmdStatusDone', 'icon' => 'fa-check-circle'],
        'tmdpending'   => ['state' => Tmd::STATUS_PENDING, 'label' => 'TmdMassToPending', 'stateLabel' => 'TmdStatusPending', 'icon' => 'fa-hourglass-half'],
        'tmderroneous' => ['state' => Tmd::STATUS_ERRONEOUS, 'label' => 'TmdMassToErroneous', 'stateLabel' => 'TmdStatusErroneous', 'icon' => 'fa-ban'],
    ];
}

/**
 * Mass actions of the subcontracting of the list: ticked (the requests become done) or not, whatever the invoice
 *
 * @return array<string,array{value:int,label:string,question:string,icon:string}> Code of the mass action => tick
 */
function dolitmd_mass_flags(): array
{
    return [
        'tmdsubcontracted'    => ['value' => 1, 'label' => 'TmdMassToSubcontracted', 'question' => 'TmdMassSubcontractedQuestion', 'icon' => 'fa-people-arrows'],
        'tmdnotsubcontracted' => ['value' => 0, 'label' => 'TmdMassNotSubcontracted', 'question' => 'TmdMassNotSubcontractedQuestion', 'icon' => 'fa-user-check'],
    ];
}

/**
 * Periods of the quick filters of the list, on the date the request was received: this month, last month, this
 * quarter, last quarter, this year, last year, reckoned in the time zone of the user
 *
 * @param  int|null $now Moment the periods are reckoned from, now when null
 * @return array<string,array{label:string,start:int[],end:int[]}> Code => key of the label, first and last day as [year, month, day]
 */
function dolitmd_list_periods(?int $now = null): array
{
    $now     = $now ?? dol_now();
    $year    = (int) dol_print_date($now, '%Y', 'tzuserrel');
    $month   = (int) dol_print_date($now, '%m', 'tzuserrel');
    $quarter = intdiv($month - 1, 3) * 3 + 1; // First month of the quarter
    // First day of the first month, last day of the last month; months before January are those of the year before
    $range = static function (int $year, int $first, int $last): array {
        if ($first < 1) {
            $year--;
            $first += 12;
            $last  += 12;
        }

        return ['start' => [$year, $first, 1], 'end' => [$year, $last, (int) gmdate('t', gmmktime(12, 0, 0, $last, 1, $year))]];
    };

    return [
        'month'       => ['label' => 'TmdPeriodMonth'] + $range($year, $month, $month),
        'lastmonth'   => ['label' => 'TmdPeriodLastMonth'] + $range($year, $month - 1, $month - 1),
        'quarter'     => ['label' => 'TmdPeriodQuarter'] + $range($year, $quarter, $quarter + 2),
        'lastquarter' => ['label' => 'TmdPeriodLastQuarter'] + $range($year, $quarter - 3, $quarter - 1),
        'year'        => ['label' => 'TmdPeriodYear'] + $range($year, 1, 12),
        'lastyear'    => ['label' => 'TmdPeriodLastYear'] + $range($year - 1, 1, 12),
    ];
}

/**
 * Range a date column of the list is filtered on: the fields of its filter (day, month, year of each bound)
 *
 * @param  string $field Date field
 * @return array{start:int[]|null,end:int[]|null} Each bound as [year, month, day], null when not given whole (the
 *                                                list ignores it then)
 */
function dolitmd_list_date_range(string $field): array
{
    $range = [];
    foreach (['start' => 'dtstart', 'end' => 'dtend'] as $key => $bound) {
        $date        = [GETPOSTINT('search_' . $field . '_' . $bound . 'year'), GETPOSTINT('search_' . $field . '_' . $bound . 'month'), GETPOSTINT('search_' . $field . '_' . $bound . 'day')];
        $range[$key] = in_array(0, $date, true) ? null : $date;
    }

    return $range;
}

/**
 * Parameters of the URL of the list that filter a date column from one day to another, as its filter does
 *
 * @param  string     $field Date field
 * @param  int[]|null $start First day as [year, month, day], null for none
 * @param  int[]|null $end   Last day as [year, month, day], null for none
 * @return string            Parameters, each with its leading &
 */
function dolitmd_date_range_params(string $field, ?array $start, ?array $end): string
{
    $params = '';
    foreach (['dtstart' => $start, 'dtend' => $end] as $bound => $date) {
        if ($date === null) {
            continue;
        }
        foreach (['year', 'month', 'day'] as $i => $part) {
            $params .= '&search_' . $field . '_' . $bound . $part . '=' . ((int) $date[$i]);
        }
    }

    return $params;
}

/**
 * Amount excluding tax of a counter above the list, rounded to the unit: « 1 100 € HT »
 *
 * @param  float  $amount Amount excluding tax
 * @return string
 */
function dolitmd_amount_excl_tax(float $amount): string
{
    global $conf, $langs;

    return $langs->transnoentities('TmdAmountExclTax', price(price2num($amount, 'MT'), 0, $langs, 1, -1, 0, $conf->currency));
}

/**
 * A choice of a menu above the list or of the statistics (select2, js/modules/tmd.js): its picto and its name
 *
 * @param  string $icon  Classes of the picto, empty for none
 * @param  string $label Name, not escaped
 * @return string        HTML, to escape as the value of an attribute data-html
 */
function dolitmd_menu_option_html(string $icon, string $label): string
{
    return ($icon !== '' ? '<i class="' . dol_escape_htmltag($icon) . ' dolitmd-menu__icon"></i>' : '') . '<span>' . dol_escape_htmltag($label) . '</span>';
}

/**
 * A person of the menu « Person »: the photo of the user (its avatar without one), its full name; everyone: a picto
 *
 * @param  User|null $person User, null for everyone
 * @param  string    $label  Name of everyone, when no user
 * @return string            HTML, to escape as the value of an attribute data-html
 */
function dolitmd_person_option_html(?User $person, string $label = ''): string
{
    global $langs;

    require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';

    if ($person === null) {
        return '<span class="dolitmd-avatar dolitmd-avatar--all"><i class="fas fa-users"></i></span><span>' . dol_escape_htmltag($label) . '</span>';
    }

    return Form::showphoto('userphoto', $person, 0, 0, 0, 'dolitmd-avatar', 'mini', 0, 1) . '<span>' . dol_escape_htmltag($person->getFullName($langs)) . '</span>';
}

/**
 * The filters of the list are being removed (its button « remove the filters »): it ignores those sent with it
 *
 * @return bool
 */
function dolitmd_list_filters_removed(): bool
{
    return GETPOST('button_removefilter_x', 'alpha') !== '' || GETPOST('button_removefilter.x', 'alpha') !== '' || GETPOST('button_removefilter', 'alpha') !== '';
}

/**
 * Person the list of the TMD requests is filtered on (its menu « Person », Tmd::personSql())
 *
 * @return int Id of the user, 0 for everyone
 */
function dolitmd_list_person(): int
{
    return dolitmd_list_filters_removed() ? 0 : max(0, GETPOSTINT('search_tmd_user'));
}

/**
 * Filters of the list of the TMD requests that its counters follow: the period of reception, the person, the category.
 * The filters of the states and of the invoicing are the counters themselves. Read from the list, or from the call
 * that saves a tick of one of its rows (js/modules/tmd.js sends them again)
 *
 * @return array{start:int|null,end:int|null,person:int,category:string|null,range:array{start:int[]|null,end:int[]|null},query:array<string,int|string>}
 */
function dolitmd_list_context(): array
{
    $removed  = dolitmd_list_filters_removed();
    $range    = $removed ? ['start' => null, 'end' => null] : dolitmd_list_date_range('date_mail');
    $person   = dolitmd_list_person();
    $category = $removed ? null : Tmd::normalizeCategory(GETPOST('search_category', 'alpha'));

    $query = [];
    parse_str(ltrim(dolitmd_date_range_params('date_mail', $range['start'], $range['end']), '&'), $query);
    if ($person > 0) {
        $query['search_tmd_user'] = $person;
    }
    if ($category !== null) {
        $query['search_category'] = $category;
    }

    return [
        // The bounds as the filter of the column reads them (saturne_list.php): the first day from 0:00, the last to 23:59:59
        'start'    => $range['start'] !== null ? (int) dol_mktime(0, 0, 0, $range['start'][1], $range['start'][2], $range['start'][0]) : null,
        'end'      => $range['end'] !== null ? (int) dol_mktime(23, 59, 59, $range['end'][1], $range['end'][2], $range['end'][0]) : null,
        'person'   => $person,
        'category' => $category,
        'range'    => $range,
        'query'    => $query,
    ];
}

/**
 * State of a TMD request in the list: a choice in the colours of its badge, saved at once by js/modules/tmd.js (the
 * badge alone for a user who may not modify the requests)
 *
 * @param  Tmd    $object   TMD request
 * @param  bool   $canWrite The user may change the state
 * @return string           HTML of the state
 */
function dolitmd_state_html(Tmd $object, bool $canWrite): string
{
    global $langs;

    $state = (int) $object->status;
    // The state, read by js/modules/tmd.js: row of a subcontracted or erroneous request greyed
    if (!$canWrite) {
        return '<span class="dolitmd-state-badge" data-dolitmd-state="' . $state . '">' . $object->getLibStatut(5) . '</span>';
    }

    $out  = '<select class="dolitmd-state dolitmd-state--' . $state . '" data-id="' . ((int) $object->id) . '" data-dolitmd-state="' . $state . '"';
    $out .= ' data-url="' . dol_escape_htmltag(dol_buildpath('/dolitmd/ajax/tmd.php', 1)) . '" data-error="' . dol_escape_htmltag($langs->transnoentities('TmdFlagError')) . '"';
    $out .= ' aria-label="' . dol_escape_htmltag($langs->transnoentities('TmdState')) . '" title="' . dol_escape_htmltag($langs->transnoentities('TmdStateChangeHelp')) . '">';
    foreach (Tmd::STATE_LABELS as $key => $label) {
        $out .= '<option value="' . $key . '"' . ($key === $state ? ' selected' : '') . '>' . dol_escape_htmltag($langs->transnoentities($label)) . '</option>';
    }
    $out .= '</select>';

    return $out;
}

/**
 * Who did the request: its subcontractor when it is subcontracted (never the one who ticked it), else the user
 *
 * @param  Tmd    $object TMD request
 * @param  bool   $short  The photo alone for a user, the name of the subcontractor cut (column of the list)
 * @return string         HTML, empty when nobody
 */
function dolitmd_done_by_html(Tmd $object, bool $short): string
{
    global $db, $langs;

    if (!empty($object->subcontracted)) {
        $name  = (int) $object->fk_subcontractor > 0 ? dolitmd_thirdparty_name((int) $object->fk_subcontractor) : '';
        $label = $name !== '' ? $name : $langs->transnoentities('TmdSubcontracted');
        $title = $langs->transnoentities('TmdDoneBySubcontractor', $label);
        if ((int) $object->fk_subcontractor > 0 && !$short) {
            require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
            $soc = new Societe($db);
            if ($soc->fetch((int) $object->fk_subcontractor) > 0) {
                return '<span class="dolitmd-done-by-sub"><i class="fas fa-people-arrows pictofixedwidth"></i>' . $soc->getNomUrl(1) . '</span>';
            }
        }

        return '<span class="dolitmd-done-by-sub classfortooltip" title="' . dol_escape_htmltag($title) . '"><i class="fas fa-people-arrows"></i>'
            . ($short ? '' : ' ' . dol_escape_htmltag($label)) . '</span>';
    }
    if ((int) $object->fk_user_done <= 0) {
        return '';
    }
    if ($short) {
        return dolitmd_user_photo_html((int) $object->fk_user_done);
    }
    $person = new User($db);

    return $person->fetch((int) $object->fk_user_done) > 0 ? $person->getNomUrl(-1) : '';
}

/**
 * Photo of a user alone, linked to its card, its name in the tooltip (column « Done by » of the list): each user read
 * once per page
 *
 * @param  int    $userId User
 * @return string         HTML of the photo, empty for an unknown user
 */
function dolitmd_user_photo_html(int $userId): string
{
    global $db;

    static $photos = [];
    if (!array_key_exists($userId, $photos)) {
        $person          = new User($db);
        $photos[$userId] = $person->fetch($userId) > 0 ? $person->getNomUrl(-2) : '';
    }

    return $photos[$userId];
}

/**
 * The user may create the thirdparty of an unknown sender from the list or the card of the requests
 *
 * @param  User $user User
 * @return bool
 */
function dolitmd_can_create_thirdparty(User $user): bool
{
    return isModEnabled('societe') && empty($user->socid) && $user->hasRight('societe', 'creer') && $user->hasRight('dolitmd', 'tmd', 'write');
}

/**
 * Sender of a request without thirdparty: its address, then the button that creates its thirdparty (modal of
 * core/tpl/dolitmd_thirdparty_create_modal.tpl.php, js/modules/tmd.js)
 *
 * @param  Tmd    $object    TMD request
 * @param  bool   $canCreate The user may create the thirdparty
 * @return string            HTML of the sender
 */
function dolitmd_sender_html(Tmd $object, bool $canCreate): string
{
    global $langs;

    $email = (string) $object->email_from;

    $out  = '<span class="dolitmd-sender" data-id="' . ((int) $object->id) . '">';
    $out .= '<span class="dolitmd-sender-email opacitymedium classfortooltip" title="' . dol_escape_htmltag($langs->transnoentities('TmdUnknownSender')) . '">';
    $out .= img_picto('', 'email', 'class="pictofixedwidth"') . dol_escape_htmltag($email) . '</span>';
    if ($canCreate && (int) $object->status !== Tmd::STATUS_DELETED) {
        $out .= '<button type="button" class="dolitmd-sender-create classfortooltip" title="' . dol_escape_htmltag($langs->transnoentities('TmdCreateThirdpartyHelp')) . '"';
        $out .= ' data-id="' . ((int) $object->id) . '" data-email="' . dol_escape_htmltag($email) . '" data-name="' . dol_escape_htmltag(dolitmd_sender_company_name($object)) . '"';
        $out .= ' aria-label="' . dol_escape_htmltag($langs->transnoentities('TmdCreateThirdparty')) . '"><i class="fas fa-plus"></i></button>';
    }
    $out .= '</span>';

    return $out;
}

/**
 * Name proposed for the thirdparty of a sender: the domain of a company address (kleterrier@staci.com → STACI), the
 * name the sender gave for an address of a mail provider
 *
 * @param  Tmd    $object TMD request
 * @return string         Name, empty when none
 */
function dolitmd_sender_company_name(Tmd $object): string
{
    global $db;

    $label = dolitmd_company_domain_label((string) $object->email_from);
    if ($label !== '') {
        return dol_strtoupper(str_replace('-', ' ', $label));
    }

    // A mail provider: the name of the sender, kept by Inbox with the mail
    if (!isModEnabled('inbox') || empty($object->message_id)) {
        return '';
    }
    $row = $db->getRow('SELECT from_name FROM ' . $db->prefix() . "inbox_mail WHERE message_id = '" . $db->escape((string) $object->message_id) . "' ORDER BY rowid ASC");

    return is_object($row) ? trim((string) $row->from_name) : '';
}

/**
 * Name of the company in the domain of an address, without its top level domains (staci.com → staci), empty for the
 * address of a mail provider (gmail, orange...), which never tells the company of a person
 *
 * @param  string $email Address
 * @return string        Lower case, empty when none
 */
function dolitmd_company_domain_label(string $email): string
{
    $domain = substr((string) strrchr(strtolower(trim($email)), '@'), 1);
    $labels = array_values(array_filter(explode('.', $domain), 'strlen'));
    // Top level domain, then second level ones (co.uk, gouv.fr...)
    array_pop($labels);
    if (count($labels) > 1 && in_array(end($labels), ['co', 'com', 'gouv', 'asso', 'org', 'net', 'ac'], true)) {
        array_pop($labels);
    }
    $label     = (string) end($labels);
    $providers = ['gmail', 'googlemail', 'yahoo', 'ymail', 'hotmail', 'outlook', 'live', 'msn', 'icloud', 'me', 'mac', 'aol', 'gmx', 'proton', 'protonmail', 'orange', 'wanadoo', 'free', 'sfr', 'neuf', 'laposte', 'bbox', 'numericable', 'club-internet', 'aliceadsl', 'yandex', 'mail', 'zoho'];

    return in_array($label, $providers, true) ? '' : $label;
}

/**
 * Mailboxes of the module Inbox, to choose the one of the TMD requests
 *
 * @return array<int,string> Id of the mailbox => address (and name)
 */
function dolitmd_inbox_mailboxes(): array
{
    global $conf, $db;

    $out = [];
    if (!isModEnabled('inbox')) {
        return $out;
    }
    $sql   = 'SELECT rowid, email, label, status FROM ' . $db->prefix() . 'inbox_account WHERE entity = ' . ((int) $conf->entity) . ' ORDER BY email';
    $resql = $db->query($sql);
    while ($resql && ($obj = $db->fetch_object($resql))) {
        $label = (string) $obj->email;
        if (!empty($obj->label) && $obj->label !== $obj->email) {
            $label .= ' (' . $obj->label . ')';
        }
        $out[(int) $obj->rowid] = $label;
    }

    return $out;
}

/**
 * A document of the tab Documents on one line of the card: the picto of its type and its name, opened in the preview of
 * Dolibarr (images, PDF, text, videos: the window of document_preview, a new tab on a phone) or downloaded for the
 * other types, then its size and the buttons preview (types the preview shows), download and delete (confirmed first,
 * action deletefile of the card)
 *
 * @param  Tmd                         $object    TMD request
 * @param  array{name:string,size:int} $file      Document (Tmd::getPublicFiles())
 * @param  bool                        $canDelete The user may delete it
 * @return string                                 HTML of the line
 */
function dolitmd_document_line_html(Tmd $object, array $file, bool $canDelete): string
{
    global $conf, $langs;

    $name        = dol_escape_htmltag($file['name']);
    $path        = $object->element . '/' . dol_sanitizeFileName($object->ref) . '/' . $file['name'];
    $entityParam = 'entity=' . ((int) $conf->entity);
    $download    = DOL_URL_ROOT . '/document.php?modulepart=dolitmd&' . $entityParam . '&file=' . urlencode($path) . '&attachment=1';
    $preview     = getAdvancedPreviewUrl('dolitmd', $path, 1, $entityParam);

    $out = '<div class="dolitmd-document" title="' . $name . '">';
    if (!empty($preview)) {
        $out .= '<a class="dolitmd-document-open ' . $preview['css'] . '" href="' . dol_escape_htmltag($preview['url']) . '" mime="' . dol_escape_htmltag($preview['mime']) . '" data-title="' . $name . '" target="_blank" rel="noopener">';
    } else {
        $out .= '<a class="dolitmd-document-open" href="' . dol_escape_htmltag($download) . '">';
    }
    $out .= img_mime($file['name'], '', 'pictofixedwidth') . '<span class="dolitmd-document-name">' . $name . '</span></a>';
    $out .= '<span class="dolitmd-document-size">' . dol_print_size($file['size']) . '</span>';
    if (!empty($preview)) {
        $out .= '<a class="dolitmd-document-action ' . $preview['css'] . '" href="' . dol_escape_htmltag($preview['url']) . '" mime="' . dol_escape_htmltag($preview['mime']) . '" data-title="' . $name . '" target="_blank" rel="noopener" title="' . dol_escape_htmltag($langs->trans('Preview')) . '"><i class="fa fa-search-plus"></i></a>';
    }
    $out .= '<a class="dolitmd-document-action" href="' . dol_escape_htmltag($download) . '" title="' . dol_escape_htmltag($langs->trans('Download')) . '"><i class="fa fa-download"></i></a>';
    if ($canDelete) {
        $delete = dol_buildpath('/dolitmd/view/tmd/tmd_card.php', 1) . '?id=' . ((int) $object->id) . '&action=deletefile&urlfile=' . urlencode($file['name']) . '&token=' . newToken();
        $out   .= '<a class="dolitmd-document-action dolitmd-document-delete" href="' . dol_escape_htmltag($delete) . '" title="' . dol_escape_htmltag($langs->trans('TmdDeleteDocument')) . '"><i class="fa fa-trash"></i></a>';
    }
    $out .= '</div>';

    return $out;
}

/**
 * A document of the request in a mail to the customer: ticked to go as an attachment (form of the card, and the
 * files dropped on the card while the form is open)
 *
 * @param  array{name:string,size:int} $file    Document of the tab Documents (Tmd::getPublicFiles())
 * @param  bool                        $checked Attached
 * @param  Tmd|null                    $object  TMD request: its name checked against the nomeref ID of the request
 * @return string                               HTML of the line
 */
function dolitmd_done_file_html(array $file, bool $checked, ?Tmd $object = null): string
{
    $fileId = 'dolitmd-file-' . dol_hash($file['name'], 'md5');

    $out  = '<div><input type="checkbox" id="' . $fileId . '" name="files[]" value="' . dol_escape_htmltag($file['name']) . '"' . ($checked ? ' checked' : '') . '>';
    $out .= ' <label for="' . $fileId . '">' . img_mime($file['name'], '', 'pictofixedwidth') . dol_escape_htmltag($file['name']) . ' <span class="opacitymedium">(' . dol_print_size($file['size']) . ')</span></label>';
    if ($object !== null && Tmd::documentMismatchesSoftwareRef((string) $object->software_ref, $file['name'])) {
        $out .= dolitmd_document_mismatch_html($object, $file['name']);
    }
    $out .= '</div>';

    return $out;
}

/**
 * Warning of a document whose name does not match the nomeref ID of the request (Tmd::documentMismatchesSoftwareRef()):
 * on the card, the tab Documents and the mail to the customer. Never blocking: another name may be wanted
 *
 * @param  Tmd    $object   TMD request
 * @param  string $fileName Name of the file
 * @return string           HTML of the warning
 */
function dolitmd_document_mismatch_html(Tmd $object, string $fileName): string
{
    global $langs;

    $langs->load('dolitmd@dolitmd');
    // The name and the ID written as they are, escaped once (trans() would encode them again)
    $text = $langs->transnoentities('TmdDocumentMismatch', $fileName, trim((string) $object->software_ref));

    return '<div class="warning dolitmd-document-mismatch"><i class="fas fa-exclamation-triangle pictofixedwidth"></i>' . dol_escape_htmltag($text) . '</div>';
}
