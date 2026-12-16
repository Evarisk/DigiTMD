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
 * \file    class/tmdpublicrequest.class.php
 * \ingroup dolitmd
 * \brief   A DGD request typed by the customer on the public form (public/tmd/request.php): read, checked, then made
 *          a request the way a mail received is (TmdMailHandler::createRequest(): ticket, thirdparty of the sender,
 *          deadline, subcontracting by air or by sea, acknowledgement), its files on the ticket
 */

require_once __DIR__ . '/tmd.class.php';
require_once __DIR__ . '/tmdmailhandler.class.php';

/**
 * Mail-like view of the form for TmdMailHandler::createRequest(): its text and its files, as an InboxMessage gives them
 */
class TmdPublicMessage
{
    /**
     * @var string Text of the request
     */
    public $bodyText = '';

    /**
     * @var string No HTML part
     */
    public $bodyHtml = '';

    /**
     * @var array[] Files: name, content
     */
    protected $files = [];

    /**
     * @param string  $text  Text of the request
     * @param array[] $files Files: name, content
     */
    public function __construct(string $text, array $files)
    {
        $this->bodyText = $text;
        $this->files    = $files;
    }

    /**
     * Files sent with the form, read by TmdMailHandler::saveAttachments()
     *
     * @return array[] name, content
     */
    public function getFileAttachments(): array
    {
        return $this->files;
    }
}

/**
 * Public form of the DGD requests
 */
class TmdPublicRequest
{
    /**
     * Mode of transport chosen by the customer => category of the request
     */
    public const TRANSPORTS = ['road' => 'ADR', 'air' => 'IATA', 'sea' => 'IMDG'];

    /**
     * Outer packagings offered (translation keys TmdPublicPackaging<Code>)
     */
    public const PACKAGINGS = ['Box', 'Carton', 'Pallet', 'Drum', 'Jerrican', 'Other'];

    /**
     * Files taken: the documents a customer sends with a request (safety data sheets, its own ADR file, pictures)
     */
    public const FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'txt', 'jpg', 'jpeg', 'png'];

    /**
     * Files at most, every field together
     */
    public const MAX_FILES = 10;

    /**
     * Lines of goods at most
     */
    public const MAX_GOODS = 20;

    /**
     * Seconds at least between the display of the form and its sending: a robot sends at once
     */
    public const MIN_FILL_SECONDS = 4;

    /**
     * @var DoliDB Database handler
     */
    public $db;

    /**
     * @var array Values typed, cleaned
     */
    public $values = [];

    /**
     * @var string[] Errors to show, by field (key '' for the whole form)
     */
    public $errors = [];

    /**
     * @var string Technical error of the creation
     */
    public $error = '';

    /**
     * @var array[] Files received: field, name, tmp
     */
    protected $files = [];

    /**
     * @var string[]|null Countries offered, read once
     */
    protected $countries = null;

    /**
     * @var Translate|null Language of the team (teamLangs())
     */
    protected $teamLangs = null;

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db)
    {
        $this->db     = $db;
        $this->values = self::emptyValues();
    }

    /**
     * The form is switched on in the setup, and can make a ticket (module Ticket, someone to assign it to)
     *
     * @param  DoliDB $db Database handler
     * @return bool
     */
    public static function isAvailable(DoliDB $db): bool
    {
        return getDolGlobalInt('DOLITMD_PUBLIC_REQUEST') > 0 && isModEnabled('ticket') && !empty(TmdMailHandler::assignUserIds($db));
    }

    /**
     * Address of the form, for the setup and the tracking page
     *
     * @return string
     */
    public static function publicUrl(): string
    {
        global $conf;

        return dol_buildpath('/dolitmd/public/tmd/request.php', 2) . '?entity=' . ((int) $conf->entity);
    }

    /**
     * Values of an empty form: one line of goods
     *
     * @return array
     */
    public static function emptyValues(): array
    {
        return [
            'name'              => '',
            'email'             => '',
            'phone'             => '',
            'company'           => '',
            'transport'         => 'road',
            'doc_ref'           => '',
            'order_ref'         => '',
            'end_customer'      => '',
            'pickup_date'       => '',
            'consignee_name'    => '',
            'consignee_address' => '',
            'consignee_country' => 0,
            'overpack'          => 0,
            'goods'             => [['un' => '', 'product' => '', 'packages' => '', 'packaging' => '', 'weight' => '', 'energy' => '']],
            'comment'           => '',
        ];
    }

    /**
     * Countries offered for the consignee, by their label in the language of the page
     *
     * @return string[] id => label
     */
    public function countries(): array
    {
        global $langs;

        if ($this->countries !== null) {
            return $this->countries;
        }
        $langs->load('dict');
        $out    = [];
        $resql  = $this->db->query('SELECT rowid, code, label FROM ' . $this->db->prefix() . "c_country WHERE active = 1 AND code IS NOT NULL AND code <> ''");
        while ($resql && ($row = $this->db->fetch_object($resql))) {
            $label = $langs->transnoentitiesnoconv('Country' . $row->code);
            $out[(int) $row->rowid] = $label !== 'Country' . $row->code ? $label : (string) $row->label;
        }
        asort($out, SORT_LOCALE_STRING);
        $this->countries = $out;

        return $out;
    }

    /**
     * Language of the team, never the one of the browser of the customer: the subject and the text of the request are
     * read by the team, the subject named as the documents of nomeref are (« ... ESPAGNE »). The default language of
     * Dolibarr, French when it follows the browser
     *
     * @return Translate
     */
    protected function teamLangs(): Translate
    {
        global $conf;

        if ($this->teamLangs === null) {
            $code = getDolGlobalString('MAIN_LANG_DEFAULT');
            $this->teamLangs = new Translate('', $conf);
            $this->teamLangs->setDefaultLang($code === '' || $code === 'auto' ? 'fr_FR' : $code);
            $this->teamLangs->loadLangs(['main', 'dict', 'dolitmd@dolitmd']);
        }

        return $this->teamLangs;
    }

    /**
     * Country of the consignee, in the language of the team
     *
     * @return string
     */
    protected function teamCountry(): string
    {
        $row  = $this->db->getRow('SELECT code FROM ' . $this->db->prefix() . 'c_country WHERE rowid = ' . ((int) $this->values['consignee_country']));
        $code = is_object($row) ? (string) $row->code : '';
        $l    = $this->teamLangs();
        $name = $l->transnoentitiesnoconv('Country' . $code);

        return $name !== 'Country' . $code ? $name : ($this->countries()[$this->values['consignee_country']] ?? '');
    }

    /**
     * Signed time of display of the form: sent back with it, tells a robot (sent at once) and a forged form apart
     *
     * @param  int    $time Time of display, now by default
     * @return string
     */
    public static function startStamp(int $time = 0): string
    {
        global $conf;

        $time = $time > 0 ? $time : dol_now();

        return $time . '.' . substr(hash_hmac('sha256', 'dolitmd-public-request-' . $time, (string) ($conf->file->instance_unique_id ?? '')), 0, 20);
    }

    /**
     * Read the form sent: values cleaned, files received
     *
     * @return void
     */
    public function read(): void
    {
        $text = static function (string $name, int $length = 255): string {
            if (GETPOSTISARRAY($name)) {
                return '';
            }
            return dol_trunc(trim((string) GETPOST($name, 'alphanohtml')), $length, 'right', 'UTF-8', 1);
        };

        $this->values = [
            'name'              => $text('name', 128),
            'email'             => strtolower($text('email', 255)),
            'phone'             => $text('phone', 40),
            'company'           => $text('company', 128),
            'transport'         => array_key_exists($text('transport', 8), self::TRANSPORTS) ? $text('transport', 8) : '',
            'doc_ref'           => strtoupper(preg_replace('/\s+/', '', $text('doc_ref', 32))),
            'order_ref'         => $text('order_ref', 64),
            'end_customer'      => $text('end_customer', 128),
            'pickup_date'       => preg_match('/^\d{4}-\d{2}-\d{2}$/', $text('pickup_date', 10)) ? $text('pickup_date', 10) : '',
            'consignee_name'    => $text('consignee_name', 128),
            'consignee_address' => GETPOSTISARRAY('consignee_address') ? '' : dol_trunc(trim((string) GETPOST('consignee_address', 'restricthtml')), 1000, 'right', 'UTF-8', 1),
            'consignee_country' => GETPOSTINT('consignee_country'),
            'overpack'          => GETPOSTINT('overpack') ? 1 : 0,
            'goods'             => [],
            'comment'           => GETPOSTISARRAY('comment') ? '' : dol_trunc(trim((string) GETPOST('comment', 'restricthtml')), 5000, 'right', 'UTF-8', 1),
        ];
        // No HTML kept in the long texts: they end in the text of the ticket
        foreach (['consignee_address', 'comment'] as $key) {
            $this->values[$key] = trim(dol_string_nohtmltag($this->values[$key], 0));
        }

        $goods = GETPOST('goods', 'array');
        foreach (array_slice(is_array($goods) ? array_values($goods) : [], 0, self::MAX_GOODS) as $line) {
            if (!is_array($line)) {
                continue;
            }
            $field = static function (string $key, int $length = 64) use ($line): string {
                $value = $line[$key] ?? '';
                return is_string($value) ? dol_trunc(trim(dol_string_nohtmltag($value, 0)), $length, 'right', 'UTF-8', 1) : '';
            };
            $item = [
                'un'        => preg_replace('/^UN\s*/i', '', $field('un', 8)),
                'product'   => $field('product', 128),
                'packages'  => $field('packages', 6),
                'packaging' => in_array($field('packaging', 16), self::PACKAGINGS, true) ? $field('packaging', 16) : '',
                'weight'    => str_replace(',', '.', $field('weight', 12)),
                'energy'    => str_replace(',', '.', $field('energy', 12)),
            ];
            // A line left empty is no line
            if (implode('', $item) !== '') {
                $this->values['goods'][] = $item;
            }
        }
        if (empty($this->values['goods'])) {
            $this->values['goods'] = self::emptyValues()['goods'];
        }

        // Files: their name and their temporary file only, read again at the creation
        $this->files = [];
        foreach (['sds', 'others'] as $input) {
            if (empty($_FILES[$input]['name']) || !is_array($_FILES[$input]['name'])) {
                continue;
            }
            foreach ($_FILES[$input]['name'] as $i => $name) {
                if ((string) $name === '' && (int) ($_FILES[$input]['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $this->files[] = [
                    'field' => $input,
                    'name'  => (string) $name,
                    'tmp'   => (string) ($_FILES[$input]['tmp_name'][$i] ?? ''),
                    'error' => (int) ($_FILES[$input]['error'][$i] ?? UPLOAD_ERR_NO_FILE),
                    'size'  => (int) ($_FILES[$input]['size'][$i] ?? 0),
                ];
            }
        }
    }

    /**
     * Check the form: robot traps, required fields, files, sender allowed, requests per hour
     *
     * @return bool No error
     */
    public function check(): bool
    {
        global $conf, $langs;

        $this->errors = [];
        $values       = $this->values;

        // Robots: the hidden field filled, the form sent too fast or not signed by this server. One answer, which tells
        // nothing of the trap
        $stamp = GETPOSTISARRAY('started') ? '' : (string) GETPOST('started', 'alphanohtml');
        $time  = (int) strtok($stamp, '.');
        $trap  = !GETPOSTISARRAY('website') && trim((string) GETPOST('website', 'alphanohtml')) !== '';
        if ($trap || $time <= 0 || !hash_equals(self::startStamp($time), $stamp) || dol_now() - $time < self::MIN_FILL_SECONDS || dol_now() - $time > 86400) {
            $this->errors[''] = $langs->transnoentities('TmdPublicRequestRefused');
            return false;
        }

        $required = ['name', 'email', 'transport', 'doc_ref', 'consignee_name', 'consignee_address'];
        foreach ($required as $key) {
            if ($values[$key] === '') {
                $this->errors[$key] = $langs->transnoentities('TmdPublicRequestRequired');
            }
        }
        if ($values['email'] !== '' && !isValidEmail($values['email'])) {
            $this->errors['email'] = $langs->transnoentities('ErrorBadEMail', $values['email']);
        }
        if ($values['consignee_country'] <= 0 || !array_key_exists($values['consignee_country'], $this->countries())) {
            $this->errors['consignee_country'] = $langs->transnoentities('TmdPublicRequestRequired');
        }
        if ($values['pickup_date'] !== '' && dol_stringtotime($values['pickup_date'] . ' 00:00:00') < dol_get_first_hour(dol_now())) {
            $this->errors['pickup_date'] = $langs->transnoentities('TmdPublicRequestDatePast');
        }

        // Goods: each line its UN number (4 digits), its number of packages and its weight per package
        foreach ($values['goods'] as $i => $item) {
            if (!preg_match('/^\d{4}$/', $item['un'])) {
                $this->errors['goods_' . $i . '_un'] = $langs->transnoentities('TmdPublicRequestBadUn');
            }
            if (!preg_match('/^\d{1,5}$/', $item['packages']) || (int) $item['packages'] <= 0) {
                $this->errors['goods_' . $i . '_packages'] = $langs->transnoentities('TmdPublicRequestBadNumber');
            }
            if (!is_numeric($item['weight']) || (float) $item['weight'] <= 0) {
                $this->errors['goods_' . $i . '_weight'] = $langs->transnoentities('TmdPublicRequestBadNumber');
            }
            if ($item['energy'] !== '' && (!is_numeric($item['energy']) || (float) $item['energy'] < 0)) {
                $this->errors['goods_' . $i . '_energy'] = $langs->transnoentities('TmdPublicRequestBadNumber');
            }
        }

        // Files: a safety data sheet at least, the documents of a request only, within the size of the setup
        $maxSize = (getDolGlobalInt('MAIN_UPLOAD_DOC') > 0 ? getDolGlobalInt('MAIN_UPLOAD_DOC') : 10240) * 1024;
        $sds     = 0;
        foreach ($this->files as $file) {
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > $maxSize) {
                $this->errors[$file['field']] = $langs->transnoentities('TmdPublicRequestFileTooBig', $file['name'], round($maxSize / 1048576, 1));
            } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp'])) {
                $this->errors[$file['field']] = $langs->transnoentities('TmdPublicRequestFileError', $file['name']);
            } elseif (!in_array($extension, self::FILE_EXTENSIONS, true)) {
                $this->errors[$file['field']] = $langs->transnoentities('TmdPublicRequestFileType', $file['name'], implode(', ', self::FILE_EXTENSIONS));
            } elseif ($file['field'] === 'sds') {
                $sds++;
            }
        }
        if (count($this->files) > self::MAX_FILES) {
            $this->errors['others'] = $langs->transnoentities('TmdPublicRequestTooManyFiles', self::MAX_FILES);
        }
        if ($sds === 0 && empty($this->errors['sds'])) {
            $this->errors['sds'] = $langs->transnoentities('TmdPublicRequestSdsRequired');
        }

        if (!empty($this->errors)) {
            return false;
        }

        // A customer only, unless the setup takes anyone: the address of a thirdparty or of a contact, or of the
        // company domain of one thirdparty (TmdMailHandler::createRequest() links it so)
        if (!getDolGlobalInt('DOLITMD_PUBLIC_REQUEST_ANY_SENDER')) {
            $handler             = new TmdMailHandler($this->db);
            [$socId, $contactId] = $handler->findSender($values['email']);
            if ($socId <= 0 && $contactId <= 0 && $handler->guessThirdparty($values['email']) <= 0) {
                $this->errors['email'] = $langs->transnoentities('TmdPublicRequestUnknownSender');
                return false;
            }
        }

        // A form sent again and again: some requests per hour for an address
        $max    = getDolGlobalInt('DOLITMD_PUBLIC_REQUEST_MAX_PER_HOUR', 10);
        $recent = $this->db->getRow('SELECT COUNT(rowid) AS nb FROM ' . $this->db->prefix() . "dolitmd_tmd WHERE entity = " . ((int) $conf->entity)
            . " AND LOWER(email_from) = '" . $this->db->escape($values['email']) . "' AND date_creation > '" . $this->db->idate(dol_now() - 3600) . "'");
        if ($max > 0 && is_object($recent) && (int) $recent->nb >= $max) {
            $this->errors[''] = $langs->transnoentities('TmdPublicRequestTooMany');
            return false;
        }

        return true;
    }

    /**
     * Subject of the request, as the customers write it in their mails: « DEMANDE DGD ADR X1719063 ESPAGNE »
     *
     * @return string
     */
    public function subject(): string
    {
        $country = $this->teamCountry();

        return trim(preg_replace('/\s+/', ' ', 'DEMANDE DGD ' . self::TRANSPORTS[$this->values['transport']] . ' ' . $this->values['doc_ref'] . ' ' . dol_strtoupper(dol_string_unaccent($country))));
    }

    /**
     * Text of the request, in the ticket and in the block « Request of the customer » of the card: one piece of
     * information per line, with its label, the goods one line each
     *
     * @return string
     */
    public function text(): string
    {
        $langs = $this->teamLangs();

        $v     = $this->values;
        $lines = [$langs->transnoentities('TmdPublicRequestTextIntro'), ''];
        $add   = static function (string $label, string $value) use (&$lines, $langs) {
            if (trim($value) !== '') {
                $lines[] = $langs->transnoentities($label) . ' : ' . $value;
            }
        };

        $add('TmdPublicRequestName', $v['name']);
        $add('TmdPublicRequestCompany', $v['company']);
        $add('TmdPublicRequestEmail', $v['email']);
        $add('TmdPublicRequestPhone', $v['phone']);
        $lines[] = '';
        $add('TmdPublicRequestTransport', $langs->transnoentities('TmdPublicRequestTransport' . ucfirst($v['transport'])));
        $add('TmdDocRef', $v['doc_ref']);
        $add('TmdOrderRef', $v['order_ref']);
        $add('TmdPublicRequestEndCustomer', $v['end_customer']);
        $add('TmdPublicRequestPickupDate', $v['pickup_date'] !== '' ? dol_print_date(dol_stringtotime($v['pickup_date'] . ' 00:00:00'), 'day', 'tzserver', $langs) : '');
        if ($v['overpack']) {
            $add('TmdPublicRequestMention', 'OVERPACK');
        }
        $lines[] = '';
        $lines[] = $langs->transnoentities('TmdPublicRequestConsignee') . ' :';
        $lines[] = $v['consignee_name'];
        $lines[] = $v['consignee_address'];
        $lines[] = dol_strtoupper($this->teamCountry());
        $lines[] = '';
        $lines[] = $langs->transnoentities('TmdPublicRequestGoods') . ' :';
        foreach ($v['goods'] as $i => $item) {
            $parts = ['UN' . $item['un']];
            if ($item['product'] !== '') {
                $parts[] = $langs->transnoentities('TmdPublicRequestProduct') . ' ' . $item['product'];
            }
            $parts[] = $langs->transnoentities('TmdPublicRequestPackagesCount', (int) $item['packages']) . ($item['packaging'] !== '' ? ' (' . $langs->transnoentities('TmdPublicPackaging' . $item['packaging']) . ')' : '');
            $parts[] = $langs->transnoentities('TmdPublicRequestWeightEach', price(price2num($item['weight']), 0, $langs, 0, 0, -1));
            if ($item['energy'] !== '') {
                $parts[] = price(price2num($item['energy']), 0, $langs, 0, 0, -1) . ' Wh';
            }
            $lines[] = ($i + 1) . '. ' . implode(' - ', $parts);
        }
        if ($v['comment'] !== '') {
            $lines[] = '';
            $lines[] = $langs->transnoentities('TmdPublicRequestComment') . ' :';
            $lines[] = $v['comment'];
        }
        $names = static function (array $files, string $field): string {
            return implode(', ', array_map(static function ($f) {
                return dol_sanitizeFileName($f['name']);
            }, array_filter($files, static function ($f) use ($field) {
                return $f['field'] === $field;
            })));
        };
        $lines[] = '';
        $add('TmdPublicRequestSds', $names($this->files, 'sds'));
        $add('TmdPublicRequestOthers', $names($this->files, 'others'));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * The request made: ticket, request, files on the ticket, acknowledgement as for a mail received
     *
     * @return Tmd|null Request created, null on error ($this->error)
     */
    public function create(): ?Tmd
    {
        $assignees = TmdMailHandler::assignUserIds($this->db);
        $author    = new User($this->db);
        if (empty($assignees) || $author->fetch($assignees[0]) <= 0) {
            $this->error = 'NoAuthor';
            return null;
        }
        $author->loadRights();

        $files = [];
        foreach ($this->files as $file) {
            $content = file_get_contents($file['tmp']);
            if ($content !== false) {
                $files[] = ['name' => $file['name'], 'content' => $content];
            }
        }

        $text    = $this->text();
        $message = new TmdPublicMessage($text, $files);
        $row     = (object) ['rowid' => 0, 'message_id' => '', 'snippet' => $text];
        $handler = new TmdMailHandler($this->db);
        $tmd     = $handler->createRequest($row, $message, $this->subject(), $this->values['email'], dol_now(), $author, null, true, [
            'category'    => self::TRANSPORTS[$this->values['transport']],
            'doc_ref'     => $this->values['doc_ref'],
            'order_ref'   => $this->values['order_ref'],
            'destination' => $this->teamCountry(),
        ]);
        if ($tmd === null) {
            $this->error = $handler->error ?: implode(', ', $handler->errors);
        }

        return $tmd;
    }
}
