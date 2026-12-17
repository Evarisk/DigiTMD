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
 *          deadline, subcontracting by air or by sea, acknowledgement), its files on the ticket. What the document
 *          needs: the kind of request and the site, the shipper and the consignee, one line per product reference
 *          (UN number, energy, packages, weights, packaging, special cases), their safety data sheets, the pallets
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
     * Kinds of request: a shipment leaves a site of the customer, a pickup comes to one
     */
    public const KINDS = ['shipment', 'pickup'];

    /**
     * Outside Europe, the transport chosen => category of the request (in Europe: ADR)
     */
    public const TRANSPORTS = ['air' => 'IATA', 'sea' => 'IMDG'];

    /**
     * Lithium batteries: UN number => lithium ion (energy in Wh) or lithium metal (lithium content in g)
     */
    public const BATTERY_UN = ['3480' => 'ion', '3481' => 'ion', '3090' => 'metal', '3091' => 'metal'];

    /**
     * Batteries contained in an equipment or packed with it: two proper shipping names, the customer says which
     */
    public const EQUIPMENT_UN = ['3481', '3091'];

    /**
     * Kinds of battery (translation keys TmdPublicBattery<Code>)
     */
    public const BATTERY_KINDS = ['Battery', 'Cell', 'Button'];

    /**
     * Outer packagings offered (translation keys TmdPublicPackaging<Code>)
     */
    public const PACKAGINGS = ['Carton', 'Wood', 'Plywood', 'Plastic', 'Drum', 'Other'];

    /**
     * Special cases, which change the rules of the transport (translation keys TmdPublicSpecial<Code>)
     */
    public const SPECIALS = ['Prototype', 'Damaged', 'Recycling', 'Disposal'];

    /**
     * Special provision 188 of the ADR (small lithium batteries): the limit of a cell and of a battery, in Wh for the
     * lithium ion, in g of lithium for the lithium metal. A button cell is a cell
     */
    public const SP188_LIMITS = ['ion' => ['cell' => 20, 'battery' => 100], 'metal' => ['cell' => 1, 'battery' => 2]];

    /**
     * Special provision 188: batteries alone (not in nor with an equipment) in packages of 30 kg gross at most
     */
    public const SP188_PACKAGE_UN = ['3480', '3090'];
    public const SP188_MAX_PACKAGE_KG = 30;

    /**
     * Files taken: the documents a customer sends with a request (safety data sheets, pictures)
     */
    public const FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'xls', 'xlsx', 'ods', 'csv', 'txt', 'jpg', 'jpeg', 'png'];

    /**
     * Files at most, every field together
     */
    public const MAX_FILES = 30;

    /**
     * Room kept in the sending for the fields of the form and the parts of the files (bytes): the files together stay
     * under post_max_size minus it
     */
    public const POST_MARGIN = 262144;

    /**
     * Product lines at most
     */
    public const MAX_GOODS = 20;

    /**
     * Pallets at most
     */
    public const MAX_PALLETS = 30;

    /**
     * Seconds at least between the display of the form and its sending: a robot sends at once
     */
    public const MIN_FILL_SECONDS = 4;

    /**
     * Net weight of one battery, in kg, above which the weight is very likely a typing error (the weight of the pallet,
     * grams typed as kilos): a battery alone weighs a few kilos at most. Not for the batteries contained in an
     * equipment, which weighs with them
     */
    public const MAX_KG_PER_ARTICLE = 10;

    /**
     * Fields of an address, with their length
     */
    public const PARTY_FIELDS = ['name' => 128, 'address' => 255, 'zip' => 16, 'town' => 64, 'phone' => 40];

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
     * @var array[] Files received: field (sds or photos), line of the safety data sheet, name, tmp, error, size
     */
    protected $files = [];

    /**
     * @var array[]|null Files kept for the request, read once (attachments()): field, name, content
     */
    protected $attachments = null;

    /**
     * @var array|null Countries offered, read once: [id => label, id => code]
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
     * Sizes the server takes, in bytes: a file (the setup of Dolibarr, upload_max_filesize), all the files of a sending
     * (post_max_size: beyond, PHP empties the whole form). 0 = no limit
     *
     * @return int[] file, total
     */
    public static function uploadLimits(): array
    {
        $file = (getDolGlobalInt('MAIN_UPLOAD_DOC') > 0 ? getDolGlobalInt('MAIN_UPLOAD_DOC') : 10240) * 1024;
        $php  = self::iniBytes('upload_max_filesize');
        $post = self::iniBytes('post_max_size');

        return [
            'file'  => $php > 0 ? min($file, $php) : $file,
            'total' => $post > 0 ? max(0, $post - self::POST_MARGIN) : 0,
        ];
    }

    /**
     * A size of the setup of PHP, in bytes (« 8M », « 512K », « 2G »)
     *
     * @param  string $name Setting
     * @return int          0 when none or unlimited
     */
    protected static function iniBytes(string $name): int
    {
        if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*([kmgt]?)/i', (string) ini_get($name), $matches)) {
            return 0;
        }
        $units = ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824, 't' => 1099511627776];

        return (int) ((float) $matches[1] * $units[strtolower($matches[2])]);
    }

    /**
     * A size in megabytes, as the customer reads it: « 7,8 »
     *
     * @param  int    $bytes Size
     * @return string
     */
    public static function megabytes(int $bytes): string
    {
        global $langs;

        return price(round($bytes / 1048576, 1), 0, $langs, 0, 0, -1);
    }

    /**
     * The form came back empty: its files went over post_max_size, so PHP dropped all of it, fields included
     *
     * @return bool
     */
    public static function sentTooBig(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && empty($_POST) && empty($_FILES);
    }

    /**
     * An empty address
     *
     * @return array
     */
    public static function emptyParty(): array
    {
        return array_fill_keys(array_keys(self::PARTY_FIELDS), '') + ['country' => 0];
    }

    /**
     * An empty product line
     *
     * @return array
     */
    public static function emptyLine(): array
    {
        return ['ref' => '', 'un' => '', 'packing' => '', 'kind' => 'Battery', 'energy' => '', 'per_package' => '', 'packages' => '', 'net' => '', 'gross' => '', 'packaging' => '', 'special' => []];
    }

    /**
     * Values of an empty form: one product line
     *
     * @return array
     */
    public static function emptyValues(): array
    {
        return [
            'name'         => '',
            'email'        => '',
            'phone'        => '',
            'company'      => '',
            'kind'         => 'shipment',
            'site'         => '',
            'doc_ref'      => '',
            'end_customer' => '',
            'shipper'      => self::emptyParty(),
            'consignee'    => self::emptyParty(),
            'transport'    => 'air',
            'goods'        => [1 => self::emptyLine()],
            'palletized'   => 0,
            'pallets'      => '',
            'overpack'     => 0,
            'split'        => [],
            'weights'      => [],
            'comment'      => '',
        ];
    }

    /**
     * Countries offered, by their label in the language of the page
     *
     * @return string[] id => label
     */
    public function countries(): array
    {
        return $this->countryData()[0];
    }

    /**
     * Countries of Europe among the ones offered: the road goes there (Tmd::EUROPE_COUNTRIES)
     *
     * @return int[] ids
     */
    public function europeIds(): array
    {
        return array_keys(array_intersect($this->countryData()[1], Tmd::EUROPE_COUNTRIES));
    }

    /**
     * Countries read once: labels and codes by id
     *
     * @return array [id => label, id => code]
     */
    protected function countryData(): array
    {
        global $langs;

        if ($this->countries !== null) {
            return $this->countries;
        }
        $langs->load('dict');
        $labels = [];
        $codes  = [];
        $resql  = $this->db->query('SELECT rowid, code, label FROM ' . $this->db->prefix() . "c_country WHERE active = 1 AND code IS NOT NULL AND code <> ''");
        while ($resql && ($row = $this->db->fetch_object($resql))) {
            $label = $langs->transnoentitiesnoconv('Country' . $row->code);
            $labels[(int) $row->rowid] = $label !== 'Country' . $row->code ? $label : (string) $row->label;
            $codes[(int) $row->rowid]  = (string) $row->code;
        }
        asort($labels, SORT_LOCALE_STRING);
        $this->countries = [$labels, $codes];

        return $this->countries;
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
     * Name of a country in the language of the team
     *
     * @param  int    $countryId Country
     * @return string
     */
    protected function teamCountry(int $countryId): string
    {
        $code = $this->countryData()[1][$countryId] ?? '';
        $name = $this->teamLangs()->transnoentitiesnoconv('Country' . $code);

        return $name !== 'Country' . $code ? $name : ($this->countries()[$countryId] ?? '');
    }

    /**
     * Country of destination: the one of the consignee
     *
     * @return int
     */
    public function destinationId(): int
    {
        return (int) $this->values['consignee']['country'];
    }

    /**
     * Category of the request: ADR in Europe, else by air or by sea as chosen
     *
     * @return string
     */
    public function category(): string
    {
        return in_array($this->destinationId(), $this->europeIds(), true) ? 'ADR' : self::TRANSPORTS[$this->values['transport']];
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
     * A text field of the form, cleaned: no HTML, cut to its length
     *
     * @param  mixed  $value  Value sent
     * @param  int    $length Length at most
     * @return string
     */
    protected static function clean($value, int $length): string
    {
        return is_string($value) ? dol_trunc(trim(dol_string_nohtmltag($value, 0)), $length, 'right', 'UTF-8', 1) : '';
    }

    /**
     * A number typed, the comma taken as the decimal point
     *
     * @param  mixed  $value Value sent
     * @return string
     */
    protected static function number($value): string
    {
        return str_replace([',', ' '], ['.', ''], self::clean($value, 12));
    }

    /**
     * Read the form sent: values cleaned, files received
     *
     * @return void
     */
    public function read(): void
    {
        $post = static function (string $name, int $length) {
            return GETPOSTISARRAY($name) ? '' : self::clean((string) GETPOST($name, 'restricthtml'), $length);
        };
        $kind = $post('kind', 16);

        $this->values = [
            'name'         => $post('name', 128),
            'email'        => strtolower($post('email', 255)),
            'phone'        => $post('phone', 40),
            'company'      => $post('company', 128),
            'kind'         => in_array($kind, self::KINDS, true) ? $kind : '',
            'site'         => strtoupper($post('site', 16)),
            'doc_ref'      => strtoupper(preg_replace('/\s+/', '', $post('doc_ref', 32))),
            'end_customer' => $post('end_customer', 128),
            'shipper'      => $this->readParty('shipper'),
            'consignee'    => $this->readParty('consignee'),
            'transport'    => array_key_exists($post('transport', 8), self::TRANSPORTS) ? $post('transport', 8) : 'air',
            'goods'        => [],
            'palletized'   => GETPOSTINT('palletized') ? 1 : 0,
            'pallets'      => preg_match('/^\d{1,3}$/', $post('pallets', 3)) ? $post('pallets', 3) : '',
            'overpack'     => GETPOSTINT('overpack') ? 1 : 0,
            'split'        => [],
            'weights'      => [],
            'comment'      => $post('comment', 5000),
        ];

        // Lines kept by their key: the pallets of a line are sent under it
        $goods = GETPOST('goods', 'array');
        foreach (is_array($goods) ? $goods : [] as $key => $line) {
            if (!is_array($line) || !preg_match('/^\d{1,15}$/', (string) $key) || count($this->values['goods']) >= self::MAX_GOODS) {
                continue;
            }
            $special = array_values(array_intersect(self::SPECIALS, array_filter((array) ($line['special'] ?? []), 'is_string')));
            $item    = [
                'ref'         => strtoupper(self::clean($line['ref'] ?? '', 64)),
                'un'          => preg_replace('/^UN\s*/i', '', self::clean($line['un'] ?? '', 8)),
                'packing'     => in_array($line['packing'] ?? '', ['in', 'with'], true) ? $line['packing'] : '',
                'kind'        => in_array($line['kind'] ?? '', self::BATTERY_KINDS, true) ? $line['kind'] : '',
                'energy'      => self::number($line['energy'] ?? ''),
                'per_package' => self::number($line['per_package'] ?? ''),
                'packages'    => self::number($line['packages'] ?? ''),
                'net'         => self::number($line['net'] ?? ''),
                'gross'       => self::number($line['gross'] ?? ''),
                'packaging'   => in_array($line['packaging'] ?? '', self::PACKAGINGS, true) ? $line['packaging'] : '',
                'special'     => $special,
            ];
            // A line left empty is no line
            if ($item['ref'] . $item['un'] . $item['energy'] . $item['per_package'] . $item['packages'] . $item['net'] . $item['gross'] !== '') {
                $this->values['goods'][(int) $key] = $item;
            }
        }
        if (empty($this->values['goods'])) {
            $this->values['goods'] = self::emptyValues()['goods'];
        }

        // Pallets: packages of each line on each pallet, weight of each pallet
        $pallets = min(self::MAX_PALLETS, (int) $this->values['pallets']);
        if ($this->values['palletized'] && $pallets > 0) {
            $split = GETPOST('split', 'array');
            foreach (array_keys($this->values['goods']) as $key) {
                for ($p = 1; $p <= $pallets; $p++) {
                    $count = self::number($split[$key][$p] ?? '');
                    if (preg_match('/^\d{1,5}$/', $count) && (int) $count > 0) {
                        $this->values['split'][$key][$p] = (int) $count;
                    }
                }
            }
            $weights = GETPOST('weights', 'array');
            for ($p = 1; $p <= $pallets; $p++) {
                $weight = self::number($weights[$p] ?? '');
                if (is_numeric($weight) && (float) $weight > 0) {
                    $this->values['weights'][$p] = $weight;
                }
            }
        }

        // Files: their name and their temporary file only, read again at the creation. The safety data sheets in one
        // field (a sheet may cover several references), the pictures in another
        $this->files = [];
        foreach (['sds', 'photos'] as $input) {
            if (empty($_FILES[$input]['name']) || !is_array($_FILES[$input]['name'])) {
                continue;
            }
            foreach ($_FILES[$input]['name'] as $key => $name) {
                $error = (int) ($_FILES[$input]['error'][$key] ?? UPLOAD_ERR_NO_FILE);
                if (!is_string($name) || ($name === '' && $error === UPLOAD_ERR_NO_FILE)) {
                    continue;
                }
                $this->files[] = [
                    'field' => $input,
                    'name'  => $name,
                    'tmp'   => (string) ($_FILES[$input]['tmp_name'][$key] ?? ''),
                    'error' => $error,
                    'size'  => (int) ($_FILES[$input]['size'][$key] ?? 0),
                ];
            }
        }
    }

    /**
     * An address sent
     *
     * @param  string $party shipper or consignee
     * @return array
     */
    protected function readParty(string $party): array
    {
        $sent = GETPOST($party, 'array');
        $out  = self::emptyParty();
        foreach (self::PARTY_FIELDS as $field => $length) {
            $out[$field] = self::clean($sent[$field] ?? '', $length);
        }
        $out['country'] = (int) ($sent['country'] ?? 0);

        return $out;
    }

    /**
     * The line is a lithium battery: ion or metal, empty otherwise
     *
     * @param  array  $item Line
     * @return string
     */
    public static function batteryType(array $item): string
    {
        return self::BATTERY_UN[$item['un']] ?? '';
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
        $required     = $langs->transnoentities('TmdPublicRequestRequired');
        $badNumber    = $langs->transnoentities('TmdPublicRequestBadNumber');

        // Robots: the hidden field filled, the form sent too fast or not signed by this server. One answer, which tells
        // nothing of the trap
        $stamp = GETPOSTISARRAY('started') ? '' : (string) GETPOST('started', 'alphanohtml');
        $time  = (int) strtok($stamp, '.');
        $trap  = !GETPOSTISARRAY('website') && trim((string) GETPOST('website', 'alphanohtml')) !== '';
        if ($trap || $time <= 0 || !hash_equals(self::startStamp($time), $stamp) || dol_now() - $time < self::MIN_FILL_SECONDS || dol_now() - $time > 86400) {
            $this->errors[''] = $langs->transnoentities('TmdPublicRequestRefused');
            return false;
        }

        foreach (['name', 'email', 'kind', 'doc_ref'] as $key) {
            if ($values[$key] === '') {
                $this->errors[$key] = $required;
            }
        }
        if ($values['email'] !== '' && !isValidEmail($values['email'])) {
            $this->errors['email'] = $langs->transnoentities('ErrorBadEMail', $values['email']);
        }
        // Both addresses: the site of the customer is one of them (shipper of a shipment, consignee of a pickup)
        foreach (['shipper', 'consignee'] as $party) {
            foreach (['name', 'address', 'zip', 'town'] as $field) {
                if ($values[$party][$field] === '') {
                    $this->errors[$party . '_' . $field] = $required;
                }
            }
            if (!array_key_exists($values[$party]['country'], $this->countries())) {
                $this->errors[$party . '_country'] = $required;
            }
        }

        // Product lines: what the document needs. The energy of a lithium battery decides of the special provision 188
        $positive = static function (string $value, bool $integer = false): bool {
            return $integer ? preg_match('/^\d{1,5}$/', $value) && (int) $value > 0 : is_numeric($value) && (float) $value > 0;
        };
        foreach ($values['goods'] as $key => $item) {
            $error = static function (string $field, string $message) use ($key) {
                return ['goods_' . $key . '_' . $field => $message];
            };
            if ($item['ref'] === '') {
                $this->errors += $error('ref', $required);
            }
            if (!preg_match('/^\d{4}$/', $item['un'])) {
                $this->errors += $error('un', $langs->transnoentities('TmdPublicRequestBadUn'));
            }
            if (in_array($item['un'], self::EQUIPMENT_UN, true) && $item['packing'] === '') {
                $this->errors += $error('packing', $required);
            }
            if (self::batteryType($item) !== '') {
                if ($item['kind'] === '') {
                    $this->errors += $error('kind', $required);
                }
                if (!$positive($item['energy'])) {
                    $this->errors += $error('energy', $langs->transnoentities(self::batteryType($item) === 'metal' ? 'TmdPublicRequestLithiumRequired' : 'TmdPublicRequestEnergyRequired'));
                }
            }
            foreach (['per_package' => true, 'packages' => true, 'net' => false] as $field => $integer) {
                if (!$positive($item[$field], $integer)) {
                    $this->errors += $error($field, $item[$field] === '' ? $required : $badNumber);
                }
            }
            if ($item['gross'] !== '' && (!$positive($item['gross']) || (is_numeric($item['net']) && (float) $item['gross'] < (float) $item['net']))) {
                $this->errors += $error('gross', $langs->transnoentities('TmdPublicRequestBadGross'));
            }
        }

        if ($values['palletized'] && ((int) $values['pallets'] < 1 || (int) $values['pallets'] > self::MAX_PALLETS)) {
            $this->errors['pallets'] = $langs->transnoentities('TmdPublicRequestBadPallets', self::MAX_PALLETS);
        }

        // Files: a safety data sheet at least, the documents of a request only, within the size the server takes
        $maxSize = self::uploadLimits()['file'];
        $sheets  = 0;
        foreach ($this->files as $file) {
            $field     = $file['field'];
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > $maxSize) {
                $this->errors[$field] = $langs->transnoentities('TmdPublicRequestFileTooBig', $file['name'], self::megabytes($maxSize));
            } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp'])) {
                $this->errors[$field] = $langs->transnoentities('TmdPublicRequestFileError', $file['name']);
            } elseif (!in_array($extension, self::FILE_EXTENSIONS, true)) {
                $this->errors[$field] = $langs->transnoentities('TmdPublicRequestFileType', $file['name'], implode(', ', self::FILE_EXTENSIONS));
            } elseif ($file['field'] === 'sds') {
                $sheets++;
            }
        }
        if ($sheets === 0 && empty($this->errors['sds'])) {
            $this->errors['sds'] = $langs->transnoentities('TmdPublicRequestSdsRequired');
        }
        if (count($this->files) > self::MAX_FILES) {
            $this->errors['photos'] = $langs->transnoentities('TmdPublicRequestTooManyFiles', self::MAX_FILES);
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
     * Subject of the request, named as the documents of nomeref are: « DEMANDE DGD PB8 ADR FRANCE EV00001716 »
     *
     * @return string
     */
    public function subject(): string
    {
        $country = dol_strtoupper(dol_string_unaccent($this->teamCountry($this->destinationId())));

        return trim(preg_replace('/\s+/', ' ', 'DEMANDE DGD ' . $this->values['site'] . ' ' . $this->category() . ' ' . $country . ' ' . $this->values['doc_ref']));
    }

    /**
     * The line may take the special provision 188 (small lithium batteries): its energy within the limit of its kind,
     * a package of 30 kg gross at most for batteries alone, no special case. A hint for the team, which checks it on
     * the safety data sheet
     *
     * @param  array $item Line
     * @return bool
     */
    public static function maySp188(array $item): bool
    {
        $type = self::batteryType($item);
        if ($type === '' || !empty($item['special']) || !is_numeric($item['energy'])) {
            return false;
        }
        if (in_array($item['un'], self::SP188_PACKAGE_UN, true) && (float) ($item['gross'] !== '' ? $item['gross'] : $item['net']) > self::SP188_MAX_PACKAGE_KG) {
            return false;
        }

        return (float) $item['energy'] <= self::SP188_LIMITS[$type][$item['kind'] === 'Battery' ? 'battery' : 'cell'];
    }

    /**
     * Gross weight of a line: its packages times the gross weight of a package, the net one when not given
     *
     * @param  array $item Line
     * @return float kg
     */
    public static function lineGross(array $item): float
    {
        return (float) $item['packages'] * (float) ($item['gross'] !== '' ? $item['gross'] : $item['net']);
    }

    /**
     * Energy a reference usually has: the one declared most often, in the requests done by the team first, else in any request
     * received by the form (table llx_dolitmd_tmd_line)
     *
     * @param  DoliDB     $db  Database handler
     * @param  string     $ref Product reference
     * @return array|null      energy (float), un; null for a reference never sent
     */
    public static function knownLine(DoliDB $db, string $ref): ?array
    {
        global $conf;

        $ref = strtoupper(trim($ref));
        if ($ref === '') {
            return null;
        }
        // The energy declared most often, the requests done by the team first (checked on the safety data sheet), the
        // last one used to tell two energies declared as often apart
        $row = $db->getRow('SELECT l.energy, MAX(l.un) AS un FROM ' . $db->prefix() . 'dolitmd_tmd_line AS l'
            . ' INNER JOIN ' . $db->prefix() . 'dolitmd_tmd AS t ON t.rowid = l.fk_tmd AND t.status >= 0'
            . " WHERE l.entity = " . ((int) $conf->entity) . " AND l.ref = '" . $db->escape($ref) . "' AND l.energy > 0"
            . ' GROUP BY l.energy ORDER BY MAX(t.done) DESC, COUNT(l.rowid) DESC, MAX(l.rowid) DESC');

        return is_object($row) ? ['energy' => (float) $row->energy, 'un' => (string) $row->un] : null;
    }

    /**
     * Net weight of one article of a line, when it is very likely a typing error (MAX_KG_PER_ARTICLE): a battery alone
     * or packed with an equipment, never contained in it
     *
     * @param  array      $item Line
     * @return float|null       kg per article, null when likely
     */
    public static function heavyArticle(array $item): ?float
    {
        if (self::batteryType($item) === '' || $item['packing'] === 'in' || (int) $item['per_package'] <= 0 || !is_numeric($item['net'])) {
            return null;
        }
        $each = (float) $item['net'] / (int) $item['per_package'];

        return $each > self::MAX_KG_PER_ARTICLE ? $each : null;
    }

    /**
     * What the team checks before the document: an energy other than the usual one of the reference, a weight per
     * article too high, a gross weight equal to the net one, packages of a line not all on the pallets, an empty pallet
     *
     * @return string[]
     */
    public function warnings(): array
    {
        $langs    = $this->teamLangs();
        $warnings = [];
        $v        = $this->values;
        $pallets  = (int) $v['pallets'];
        $num      = static function ($value) use ($langs): string {
            return price(price2num($value), 0, $langs, 0, 0, -1);
        };
        foreach ($v['goods'] as $item) {
            $known = self::knownLine($this->db, $item['ref']);
            if ($known !== null && is_numeric($item['energy']) && abs((float) $item['energy'] - $known['energy']) > 0.05) {
                $unit = self::batteryType($item) === 'metal' ? ' g' : ' Wh';
                $warnings[] = $langs->transnoentities('TmdPublicRequestWarnEnergy', $item['ref'], $num($item['energy']) . $unit, $num($known['energy']) . $unit);
            }
            if (($each = self::heavyArticle($item)) !== null) {
                $warnings[] = $langs->transnoentities('TmdPublicRequestWarnHeavy', $item['ref'], $num(round($each, 2)));
            }
            if ($item['gross'] === '' || (is_numeric($item['gross']) && is_numeric($item['net']) && abs((float) $item['gross'] - (float) $item['net']) < 0.0005)) {
                $warnings[] = $langs->transnoentities('TmdPublicRequestWarnGrossNet', $item['ref']);
            }
        }
        if ($v['palletized'] && $pallets > 1) {
            foreach ($v['goods'] as $key => $item) {
                $placed = array_sum($v['split'][$key] ?? []);
                if ($placed !== (int) $item['packages']) {
                    $warnings[] = $langs->transnoentities('TmdPublicRequestWarnSplit', $item['ref'], $placed, (int) $item['packages']);
                }
            }
            for ($p = 1; $p <= $pallets; $p++) {
                if (array_sum(array_column($v['split'], $p)) === 0) {
                    $warnings[] = $langs->transnoentities('TmdPublicRequestWarnEmptyPallet', $p);
                }
            }
        }

        return $warnings;
    }

    /**
     * Text of the request, in the ticket and in the block « Request of the customer » of the card: one piece of
     * information per line, with its label, the products one block each, then for the team the 1.1.3.6 points and
     * what to check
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
        $num = static function ($value) use ($langs): string {
            return price(price2num($value), 0, $langs, 0, 0, -1);
        };

        $add('TmdPublicRequestName', $v['name']);
        $add('TmdPublicRequestCompany', $v['company']);
        $add('TmdPublicRequestEmail', $v['email']);
        $add('TmdPublicRequestPhone', $v['phone']);
        $lines[] = '';
        $add('TmdPublicRequestKind', $langs->transnoentities('TmdPublicRequestKind' . ucfirst($v['kind'])));
        $add('TmdPublicRequestSite', $v['site']);
        $add('TmdPublicRequestDocRef', $v['doc_ref']);
        $add('TmdPublicRequestEndCustomer', $v['end_customer']);
        $add('TmdCategory', $this->category());

        foreach (['shipper' => 'TmdPublicRequestShipper', 'consignee' => 'TmdPublicRequestConsignee'] as $party => $label) {
            $address = $v[$party];
            $lines[] = '';
            $lines[] = $langs->transnoentities($label) . ' :';
            $lines[] = $address['name'];
            $lines[] = $address['address'];
            $lines[] = trim($address['zip'] . ' ' . $address['town']);
            $lines[] = dol_strtoupper($this->teamCountry((int) $address['country']));
            if ($address['phone'] !== '') {
                $lines[] = $langs->transnoentities('TmdPublicRequestPhone') . ' : ' . $address['phone'];
            }
        }

        $lines[] = '';
        $lines[] = $langs->transnoentities('TmdPublicRequestGoods') . ' :';
        $number = 0;
        $points = 0.0;
        $sp188  = [];
        foreach ($v['goods'] as $item) {
            $number++;
            $type  = self::batteryType($item);
            $parts = ['UN' . $item['un']];
            if ($item['packing'] !== '') {
                $parts[] = $langs->transnoentities('TmdPublicRequestPacking' . ucfirst($item['packing']));
            }
            if ($type !== '') {
                $parts[] = $langs->transnoentities('TmdPublicBattery' . $item['kind']);
                $parts[] = $num($item['energy']) . ($type === 'metal' ? ' g Li' : ' Wh');
            }
            $lines[] = $number . '. ' . $item['ref'] . ' - ' . implode(' - ', $parts);
            // One article per package: its own words (« de 1 article »)
            $lines[] = '   ' . $langs->transnoentities((int) $item['per_package'] === 1 ? 'TmdPublicRequestLinePackagesOne' : 'TmdPublicRequestLinePackages', (int) $item['packages'], $item['packaging'] !== '' ? ' ' . $langs->transnoentities('TmdPublicPackaging' . $item['packaging']) : '', (int) $item['per_package'])
                . ' - ' . $langs->transnoentities('TmdPublicRequestLineWeights', $num($item['net']), $num($item['gross'] !== '' ? $item['gross'] : $item['net']));
            if (!empty($item['special'])) {
                $lines[] = '   ' . $langs->transnoentities('TmdPublicRequestSpecial') . ' : ' . implode(', ', array_map(static function ($code) use ($langs) {
                    return $langs->transnoentities('TmdPublicSpecial' . $code);
                }, $item['special']));
            }
            if (self::maySp188($item)) {
                $sp188[] = $item['ref'];
            } elseif ($type !== '') {
                $points += self::lineGross($item) * 3;
            }
        }

        if ($v['palletized']) {
            $lines[] = '';
            $add('TmdPublicRequestPallets', (string) (int) $v['pallets'] . ($v['overpack'] ? ' - ' . $langs->transnoentities('TmdPublicRequestOverpackMention') : ''));
            for ($p = 1; $p <= (int) $v['pallets']; $p++) {
                $content = [];
                foreach ($v['goods'] as $key => $item) {
                    $count = (int) $v['pallets'] === 1 ? (int) $item['packages'] : ($v['split'][$key][$p] ?? 0);
                    if ($count > 0) {
                        $content[] = $langs->transnoentities('TmdPublicRequestPalletLine', $count, $item['ref']);
                    }
                }
                $weight  = isset($v['weights'][$p]) ? ' (' . $num($v['weights'][$p]) . ' kg)' : '';
                $lines[] = '   ' . $langs->transnoentities('TmdPublicRequestPallet', $p) . $weight . ' : ' . (!empty($content) ? implode(', ', $content) : '-');
            }
        }

        if ($v['comment'] !== '') {
            $lines[] = '';
            $lines[] = $langs->transnoentities('TmdPublicRequestComment') . ' :';
            $lines[] = $v['comment'];
        }

        // For the team: the points of 1.1.3.6 (transport category 2, multiplied by 3), what to check
        $lines[] = '';
        $lines[] = '-- ' . $langs->transnoentities('TmdPublicRequestForTeam') . ' --';
        $lines[] = $langs->transnoentities('TmdPublicRequestPoints', $num(round($points)), $num(round($points / 3, 1)));
        if (!empty($sp188)) {
            $lines[] = $langs->transnoentities('TmdPublicRequestSp188', implode(', ', $sp188));
        }
        foreach ($this->warnings() as $warning) {
            $lines[] = '! ' . $warning;
        }
        // The files joined to the ticket, a file sent twice named once
        $names = static function (array $files, string $field): string {
            return implode(', ', array_map(static function ($f) {
                return dol_sanitizeFileName($f['name']);
            }, array_filter($files, static function ($f) use ($field) {
                return $f['field'] === $field;
            })));
        };
        $add('TmdPublicRequestSds', $names($this->attachments(), 'sds'));
        $add('TmdPublicRequestPhotos', $names($this->attachments(), 'photos'));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * The request made: ticket, request, files on the ticket (a sheet sent for several lines once), acknowledgement as
     * for a mail received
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

        $text    = $this->text();
        $message = new TmdPublicMessage($text, $this->attachments());
        $row     = (object) ['rowid' => 0, 'message_id' => '', 'snippet' => $text];
        $handler = new TmdMailHandler($this->db);
        $tmd     = $handler->createRequest($row, $message, $this->subject(), $this->values['email'], dol_now(), $author, null, true, [
            'category'    => $this->category(),
            'doc_ref'     => $this->values['doc_ref'],
            'destination' => $this->teamCountry($this->destinationId()),
        ]);
        if ($tmd === null) {
            $this->error = $handler->error ?: implode(', ', $handler->errors);
            return null;
        }
        $this->saveLines((int) $tmd->id);

        return $tmd;
    }

    /**
     * Files joined to the request, read once: a file sent twice (the same sheet for several references, in both
     * fields) kept once, the first one
     *
     * @return array[] field, name, content
     */
    protected function attachments(): array
    {
        if ($this->attachments !== null) {
            return $this->attachments;
        }
        $this->attachments = [];
        $hashes            = [];
        foreach ($this->files as $file) {
            $content = file_get_contents($file['tmp']);
            if ($content === false || isset($hashes[md5($content)])) {
                continue;
            }
            $hashes[md5($content)] = true;
            $this->attachments[]   = ['field' => $file['field'], 'name' => $file['name'], 'content' => $content];
        }

        return $this->attachments;
    }

    /**
     * The product lines kept with the request: the energy of each reference offered again (knownLine())
     *
     * @param  int  $tmdId Request
     * @return void
     */
    protected function saveLines(int $tmdId): void
    {
        global $conf;

        $number = static function ($value): string {
            return is_numeric($value) ? (string) (float) $value : 'NULL';
        };
        foreach ($this->values['goods'] as $item) {
            $sql = 'INSERT INTO ' . $this->db->prefix() . 'dolitmd_tmd_line (entity, fk_tmd, ref, un, kind, energy, per_package, packages, net_weight, gross_weight, date_creation) VALUES ('
                . ((int) $conf->entity) . ', ' . $tmdId . ", '" . $this->db->escape($item['ref']) . "', '" . $this->db->escape($item['un']) . "', "
                . (self::batteryType($item) !== '' ? "'" . $this->db->escape($item['kind']) . "'" : 'NULL') . ', '
                . (self::batteryType($item) !== '' ? $number($item['energy']) : 'NULL') . ', ' . ((int) $item['per_package']) . ', ' . ((int) $item['packages']) . ', '
                . $number($item['net']) . ', ' . $number($item['gross'] !== '' ? $item['gross'] : $item['net']) . ", '" . $this->db->idate(dol_now()) . "')";
            if (!$this->db->query($sql)) {
                dol_syslog('DoliTMD public request line not saved: ' . $this->db->lasterror(), LOG_WARNING);
            }
        }
    }
}
