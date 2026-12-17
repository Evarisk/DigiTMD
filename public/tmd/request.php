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
 * \file    public/tmd/request.php
 * \ingroup dolitmd
 * \brief   Public form of the DGD requests, for the customers, without account: the request is made as a mail received
 *          is (class/tmdpublicrequest.class.php), then the customer lands on its tracking page. Off until switched on
 *          in the setup; the screens are in core/tpl/dolitmd_tmd_public_request.tpl.php
 */

if (!defined('NOREQUIREMENU')) {
    define('NOREQUIREMENU', 1);
}
if (!defined('NOLOGIN')) { // A customer has no account
    define('NOLOGIN', 1);
}
if (!defined('NOIPCHECK')) {
    define('NOIPCHECK', 1);
}
if (!defined('NOBROWSERNOTIF')) {
    define('NOBROWSERNOTIF', 1);
}
// No token of session, as the public forms of Dolibarr (members/new.php): a customer may fill the form longer than his
// session lives, its token then refused and all he typed lost. Robots and forged forms are refused by the signed time
// of display (TmdPublicRequest::startStamp(), one day at most) and the hidden field; the address must be known, and the
// requests of an address per hour are limited. No session nor right of a user is used
if (!defined('NOCSRFCHECK')) {
    define('NOCSRFCHECK', 1);
}

// Entity of the form, before Dolibarr loads its setup
$entity = (int) ($_GET['entity'] ?? ($_POST['entity'] ?? 1));
if ($entity > 0 && !defined('DOLENTITY')) {
    define('DOLENTITY', $entity);
}

// Load DoliTMD environment
if (file_exists('../../dolitmd.main.inc.php')) {
    require_once __DIR__ . '/../../dolitmd.main.inc.php';
} elseif (file_exists('../../../dolitmd.main.inc.php')) {
    require_once __DIR__ . '/../../../dolitmd.main.inc.php';
} else {
    die('Include of dolitmd main fails');
}

// Load DoliTMD libraries
require_once __DIR__ . '/../../class/tmdpublicrequest.class.php';

// Global variables definitions
global $conf, $db, $hookmanager, $langs, $mysoc;

// Load translation files required by the page
saturne_load_langs(['errors']);

// The module is off in this entity: no page
if (!isModEnabled('dolitmd')) {
    httponly_accessforbidden('Module DoliTMD not enabled', 404);
}

// Get parameters
$action = GETPOST('action', 'aZ09');

// Initialize technical objects
$request   = new TmdPublicRequest($db);
$available = TmdPublicRequest::isAvailable($db);

$hookmanager->initHooks(['tmdpublicrequest']);

// Questions go to the TMD mailbox
$mailbox = TmdMailHandler::configuredMailbox($db);
$contact = $mailbox !== null && isValidEmail((string) $mailbox->email) ? (string) $mailbox->email : '';

/*
 * Actions
 */

// Files beyond what PHP takes for a sending (post_max_size): PHP dropped the whole form, fields included. The browser
// warns before sending (js/modules/publicrequest.js); a word at least when it could not
if ($available && TmdPublicRequest::sentTooBig()) {
    $request->errors[''] = $langs->transnoentities('TmdPublicRequestSentTooBig', TmdPublicRequest::megabytes(TmdPublicRequest::uploadLimits()['total']));
}

if ($available && $action == 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $request->read();
    if ($request->check()) {
        $tmd = $request->create();
        if ($tmd !== null) {
            // The tracking page of the request at once: its number, its state, its documents to come
            header('Location: ' . dol_buildpath('/dolitmd/public/tmd/tracking.php', 1) . '?entity=' . ((int) $conf->entity) . '&track_id=' . urlencode((string) $tmd->track_id) . '&sent=1');
            exit;
        }
        dol_syslog('DoliTMD public request not created: ' . $request->error, LOG_ERR);
        $request->errors[''] = $langs->trans('TmdPublicRequestNotCreated');
    }
}

/*
 * View
 */

header('X-Robots-Tag: noindex, nofollow');

$title     = $langs->trans('TmdPublicRequestTitle');
$values    = $request->values;
$errors    = $request->errors;
$countries = $available ? $request->countries() : [];

$conf->dol_hide_topmenu  = 1;
$conf->dol_hide_leftmenu = 1;

saturne_header(0, '', $title, '', '', 0, 0, [], [], '', 'page-public-card page-public-tmd page-public-tmd-request');

include __DIR__ . '/../../core/tpl/dolitmd_tmd_public_request.tpl.php';

llxFooter('', 'public');
$db->close();
