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
 * \file    public/tmd/reference.php
 * \ingroup dolitmd
 * \brief   For the public form of the DGD requests (public/tmd/request.php): the energy a product reference usually
 *          has (TmdPublicRequest::knownLine()), so that the form warns of another one. The energy only, never the
 *          customer nor the request. Only while the form is available
 */

if (!defined('NOREQUIREMENU')) {
    define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
    define('NOREQUIREHTML', 1);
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
if (!defined('NOTOKENRENEWAL')) { // A call of the form: the token of a page of Dolibarr open in another tab stays valid
    define('NOTOKENRENEWAL', 1);
}

// Entity of the form, before Dolibarr loads its setup
$entity = (int) ($_GET['entity'] ?? 1);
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
global $db;

header('Content-Type: application/json; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

if (!isModEnabled('dolitmd') || !TmdPublicRequest::isAvailable($db)) {
    http_response_code(404);
    echo '{}';
    exit;
}

$ref   = strtoupper(dol_trunc(trim((string) GETPOST('ref', 'alphanohtml')), 64, 'right', 'UTF-8', 1));
$known = TmdPublicRequest::knownLine($db, $ref);

echo json_encode($known !== null ? ['energy' => $known['energy'], 'un' => $known['un']] : (object) []);
$db->close();
