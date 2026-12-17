<?php
/* Copyright (C) 2026 EVARISK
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
 * \file    class/tmdinvoiceannex.class.php
 * \ingroup dolitmd
 * \brief   Annex of an invoice of TMD requests, after its pages: the customer, the period, the number of DGD, then one
 *          table per requester (number, order, destination, mode, date), easy to check against the lines invoiced
 */

// Load Dolibarr libraries
require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/pdf.lib.php';

// Load DoliTMD libraries
require_once __DIR__ . '/tmd.class.php';
require_once __DIR__ . '/tmdinvoicer.class.php';

/**
 * Class TmdInvoiceAnnex
 */
class TmdInvoiceAnnex
{
    /**
     * Margins of the pages of the annex (mm)
     */
    public const MARGIN = 10;

    /**
     * Height of a row of a table (mm)
     */
    public const ROW_HEIGHT = 6;

    /**
     * Height kept for the footer, at the bottom of each page (mm)
     */
    public const FOOTER_HEIGHT = 10;

    /**
     * Tables shifted to the right of the name of their requester (mm)
     */
    public const TABLE_INDENT = 6;

    /**
     * Columns of a table: label => width (mm)
     */
    public const COLUMNS = [
        'TmdAnnexColRequest'     => 34,
        'TmdAnnexColOrder'       => 54,
        'TmdAnnexColDestination' => 46,
        'TmdAnnexColMode'        => 22,
        'TmdAnnexColDate'        => 28,
    ];

    /**
     * @var DoliDB Database handler
     */
    public $db;

    /**
     * @var string[] Why the annex was not added, for the user
     */
    public $warnings = [];

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct(DoliDB $db)
    {
        $this->db = $db;
    }

    /**
     * Requests of an invoice (not deleted)
     *
     * @param  int   $invoiceId Invoice
     * @return Tmd[]
     */
    public function invoiceRequests(int $invoiceId): array
    {
        $requests = [];
        if ($invoiceId <= 0) {
            return $requests;
        }
        $resql = $this->db->query('SELECT rowid FROM ' . $this->db->prefix() . 'dolitmd_tmd WHERE fk_facture = ' . $invoiceId . ' AND status <> ' . Tmd::STATUS_DELETED);
        while ($resql && ($obj = $this->db->fetch_object($resql))) {
            $tmd = new Tmd($this->db);
            if ($tmd->fetch((int) $obj->rowid) > 0) {
                $requests[] = $tmd;
            }
        }

        return $requests;
    }

    /**
     * Requests per requester, as the annex shows them: the requester with the most requests first (then by name, the
     * requests without requester last), the requests of each one by date (then by number). The number and the order are
     * those of the lines of the invoice (TmdInvoicer); the date is the one the request was received
     *
     * @param  Tmd[] $requests Requests of the invoice
     * @return array<string,array<int,array{number:string,order:string,destination:string,mode:string,date:int}>>
     */
    public function groups(array $requests): array
    {
        $invoicer = new TmdInvoicer($this->db);
        $groups   = [];
        foreach ($requests as $tmd) {
            $groups[strtolower(trim((string) $tmd->email_from))][] = [
                'number'      => $invoicer->requestNumber($tmd),
                'order'       => $invoicer->documentNumber($tmd),
                'destination' => trim((string) $tmd->destination),
                'mode'        => (string) Tmd::normalizeCategory($tmd->category),
                'date'        => $this->time($tmd->date_mail),
            ];
        }
        foreach ($groups as &$rows) {
            usort($rows, static fn (array $a, array $b): int => [$a['date'] ?: PHP_INT_MAX, $a['number']] <=> [$b['date'] ?: PHP_INT_MAX, $b['number']]);
        }
        unset($rows);
        $counts = array_map('count', $groups);
        uksort($groups, static fn ($a, $b): int => [(string) $a === '', -$counts[$a], (string) $a] <=> [(string) $b === '', -$counts[$b], (string) $b]);

        return $groups;
    }

    /**
     * Period of the requests, from the dates shown, as the invoice gives it: from the first day of the month of the
     * first one to the last day of the month of the last one (« du 01/11/2026 au 30/11/2026 »)
     *
     * @param  array     $groups      Requests per requester (groups())
     * @param  Translate $outputlangs Language of the invoice
     * @return string                 Empty when no date is known
     */
    public function periodText(array $groups, Translate $outputlangs): string
    {
        $dates = [];
        foreach ($groups as $rows) {
            foreach ($rows as $row) {
                if ($row['date'] > 0) {
                    $dates[] = $row['date'];
                }
            }
        }
        if (empty($dates)) {
            return '';
        }
        $first = min($dates);
        $last  = max($dates);
        $start = dol_get_first_day((int) dol_print_date($first, '%Y'), (int) dol_print_date($first, '%m'));
        $end   = dol_get_last_day((int) dol_print_date($last, '%Y'), (int) dol_print_date($last, '%m'));

        return $outputlangs->transnoentities('TmdAnnexPeriodRange', dol_print_date($start, 'day', 'auto', $outputlangs), dol_print_date($end, 'day', 'auto', $outputlangs));
    }

    /**
     * The annex added to the PDF of an invoice of TMD requests: its pages read again, then the annex after them.
     * The PDF is left as it was (with a warning) when it cannot be read again: protected, or with files in it (an
     * electronic invoice made by another module), so nothing of the invoice is ever lost
     *
     * @param  Facture   $invoice     Invoice, as its PDF model had it
     * @param  string    $file        PDF of the invoice, just made
     * @param  Translate $outputlangs Language of the invoice
     * @return int                    1 annex added, 0 nothing to add, -1 PDF left as it was (see warnings)
     */
    public function appendTo(Facture $invoice, string $file, Translate $outputlangs): int
    {
        global $mysoc;

        $requests = $this->invoiceRequests((int) $invoice->id);
        if (empty($requests) ||strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'pdf' || !is_readable($file)) {
            return 0;
        }

        $outputlangs->loadLangs(['main', 'dolitmd@dolitmd']);
        $data = (string) file_get_contents($file);
        if (strpos($data, '/Encrypt') !== false || strpos($data, '/EmbeddedFiles') !== false) {
            $this->warnings[] = $outputlangs->transnoentities('TmdAnnexNotAdded', $invoice->ref, $outputlangs->transnoentities('TmdAnnexProtectedPdf'));
            return -1;
        }

        try {
            $format = pdf_getFormat($outputlangs);
            $size   = [$format['width'], $format['height']];
            $pdf    = pdf_getInstance($size);
            if (!method_exists($pdf, 'setSourceData')) {
                $this->warnings[] = $outputlangs->transnoentities('TmdAnnexNotAdded', $invoice->ref, 'MAIN_DISABLE_TCPDI');
                return -1;
            }
            $pdf->setPrintHeader(false);
            $pdf->setPrintFooter(false);
            $pdf->SetAutoPageBreak(false);
            $pdf->SetMargins(self::MARGIN, self::MARGIN, self::MARGIN);
            $pdf->SetCompression(!getDolGlobalString('MAIN_DISABLE_PDF_COMPRESSION'));
            $pdf->SetTitle($outputlangs->convToOutputCharset($invoice->ref));
            $pdf->SetSubject($outputlangs->transnoentities('PdfInvoiceTitle'));
            $pdf->SetCreator('Dolibarr ' . DOL_VERSION);
            $pdf->SetAuthor($outputlangs->convToOutputCharset((string) $mysoc->name));
            $pdf->SetKeyWords($outputlangs->convToOutputCharset($invoice->ref) . ' ' . $outputlangs->transnoentities('PdfInvoiceTitle'));
            $pdf->SetFont(pdf_getPDFFont($outputlangs));

            // The pages of the invoice, as they were made
            $pages = $pdf->setSourceData($data);
            for ($i = 1; $i <= $pages; $i++) {
                $template = $pdf->importPage($i);
                $templateSize = $pdf->getTemplatesize($template);
                $pdf->AddPage($templateSize['h'] > $templateSize['w'] ? 'P' : 'L', [$templateSize['w'], $templateSize['h']]);
                $pdf->useTemplate($template);
            }

            $this->draw($pdf, $invoice, $this->groups($requests), $size, $outputlangs);
            $content = $pdf->Output('', 'S');
        } catch (Throwable $e) {
            dol_syslog(__METHOD__ . ' ' . $invoice->ref . ' : ' . $e->getMessage(), LOG_WARNING);
            $this->warnings[] = $outputlangs->transnoentities('TmdAnnexNotAdded', $invoice->ref, $e->getMessage());
            return -1;
        }

        if (empty($content) || file_put_contents($file, $content) === false) {
            $this->warnings[] = $outputlangs->transnoentities('TmdAnnexNotAdded', $invoice->ref, $file);
            return -1;
        }

        return 1;
    }

    /**
     * Pages of the annex, after those of the invoice: the head (logo, title) and the summary on the first one, one
     * table per requester (its head repeated on a new page), then the footer of each page (company, page of the annex)
     *
     * @param  TCPDF     $pdf         PDF, with the pages of the invoice
     * @param  Facture   $invoice     Invoice
     * @param  array     $groups      Requests per requester (groups())
     * @param  float[]   $size        Width and height of a page (mm)
     * @param  Translate $outputlangs Language of the invoice
     * @return void
     */
    protected function draw($pdf, Facture $invoice, array $groups, array $size, Translate $outputlangs): void
    {
        global $mysoc;

        $font     = pdf_getPDFFont($outputlangs);
        $fontSize = pdf_getPDFFontSize($outputlangs);
        $width    = $size[0] - 2 * self::MARGIN;
        $bottom   = $size[1] - self::MARGIN - self::FOOTER_HEIGHT;

        $pdf->AddPage('P', $size);
        $first = $pdf->getPage();
        $y     = $this->drawHead($pdf, $invoice, $size, $outputlangs);
        $y     = $this->drawSummary($pdf, $invoice, $groups, $y, $width, $outputlangs);

        foreach ($groups as $email => $rows) {
            // A table on the next page when it does not fit on this one but fits on a page; a longer one starts here,
            // its requester never alone at the bottom of a page (with the head of its table and two rows)
            $height = 7 + self::ROW_HEIGHT * (1 + count($rows));
            if ($y + $height > $bottom && ($height <= $bottom - self::MARGIN - 5 || $y + 7 + self::ROW_HEIGHT * (1 + min(2, count($rows))) > $bottom)) {
                $pdf->AddPage('P', $size);
                $y = self::MARGIN + 5;
            }
            $y   = $this->drawRequester($pdf, $y, (string) $email, count($rows), false, $width, $outputlangs);
            $top = $y;
            $y   = $this->drawTableHead($pdf, $y, $outputlangs);
            foreach ($rows as $n => $row) {
                if ($y + self::ROW_HEIGHT > $bottom) {
                    $this->drawFrame($pdf, $top, $y);
                    $pdf->AddPage('P', $size);
                    $y   = $this->drawRequester($pdf, self::MARGIN + 5, (string) $email, count($rows), true, $width, $outputlangs);
                    $top = $y;
                    $y   = $this->drawTableHead($pdf, $y, $outputlangs);
                } elseif ($n > 0) {
                    $pdf->SetDrawColor(215, 215, 215);
                    $pdf->Line(self::MARGIN + self::TABLE_INDENT, $y, self::MARGIN + self::TABLE_INDENT + array_sum(self::COLUMNS), $y);
                }
                $this->drawRow($pdf, $y, [$row['number'], $row['order'], $row['destination'], $row['mode'], $row['date'] > 0 ? dol_print_date($row['date'], 'day', 'auto', $outputlangs) : ''], '', $outputlangs);
                $y += self::ROW_HEIGHT;
            }
            $this->drawFrame($pdf, $top, $y);
            $y += 7;
        }

        // Footer of each page of the annex: who sends it, and its own page numbers (the invoice keeps its own)
        $company = implode(' - ', array_filter([
            trim((string) $mysoc->name),
            trim(str_replace(["\r\n", "\n", "\r"], ' ', (string) $mysoc->address)),
            trim($mysoc->zip . ' ' . $mysoc->town),
            trim((string) $mysoc->email),
        ]));
        $last = $pdf->getNumPages();
        for ($page = $first; $page <= $last; $page++) {
            $pdf->setPage($page);
            $pdf->SetFont($font, '', $fontSize - 2);
            $pdf->SetTextColor(110, 110, 110);
            $pdf->SetDrawColor(215, 215, 215);
            $pdf->Line(self::MARGIN, $size[1] - self::MARGIN - 5, self::MARGIN + $width, $size[1] - self::MARGIN - 5);
            $pdf->SetXY(self::MARGIN, $size[1] - self::MARGIN - 4);
            $pdf->Cell($width * 0.7, 4, $outputlangs->convToOutputCharset($this->fit($pdf, $company, $width * 0.7)), 0, 0, 'L');
            $pdf->Cell($width * 0.3, 4, $outputlangs->convToOutputCharset($outputlangs->transnoentities('TmdAnnexFooter', $invoice->ref, $page - $first + 1, $last - $first + 1)), 0, 0, 'R');
        }
        $pdf->lastPage();
    }

    /**
     * Head of the first page of the annex: the logo of the company, the title (annex of the invoice) and what it shows
     *
     * @param  TCPDF     $pdf         PDF
     * @param  Facture   $invoice     Invoice
     * @param  float[]   $size        Width and height of a page (mm)
     * @param  Translate $outputlangs Language of the invoice
     * @return float                  Position after the head
     */
    protected function drawHead($pdf, Facture $invoice, array $size, Translate $outputlangs): float
    {
        global $mysoc;

        $font      = pdf_getPDFFont($outputlangs);
        $fontSize  = pdf_getPDFFontSize($outputlangs);
        $half      = ($size[0] - 2 * self::MARGIN) / 2;
        $headBottom = (float) self::MARGIN;

        $logo = $this->logo($invoice);
        if ($logo !== '') {
            $height = pdf_getHeightForLogo($logo);
            $pdf->Image($logo, self::MARGIN, self::MARGIN, 0, $height);
            $headBottom = self::MARGIN + $height;
        } else {
            $pdf->SetFont($font, 'B', $fontSize + 2);
            $pdf->SetTextColor(0, 0, 60);
            $pdf->SetXY(self::MARGIN, self::MARGIN);
            $pdf->MultiCell($half, 6, $outputlangs->convToOutputCharset((string) $mysoc->name), 0, 'L');
            $headBottom = $pdf->GetY();
        }

        $pdf->SetFont($font, 'B', $fontSize + 6);
        $pdf->SetTextColor(0, 0, 60);
        $pdf->SetXY(self::MARGIN + $half, self::MARGIN);
        $pdf->MultiCell($half, 8, $outputlangs->convToOutputCharset($outputlangs->transnoentities('TmdAnnexTitle', $invoice->ref)), 0, 'R');
        $pdf->SetFont($font, '', $fontSize);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetX(self::MARGIN + $half);
        $pdf->MultiCell($half, 5, $outputlangs->convToOutputCharset($outputlangs->transnoentities('TmdAnnexSubtitle')), 0, 'R');

        return max($headBottom, $pdf->GetY()) + 10;
    }

    /**
     * Summary of the annex, in a grey box: the customer, the period, the number of DGD (the quantity invoiced)
     *
     * @param  TCPDF     $pdf         PDF
     * @param  Facture   $invoice     Invoice
     * @param  array     $groups      Requests per requester (groups())
     * @param  float     $y           Position
     * @param  float     $width       Width of the box (mm)
     * @param  Translate $outputlangs Language of the invoice
     * @return float                  Position after the box
     */
    protected function drawSummary($pdf, Facture $invoice, array $groups, float $y, float $width, Translate $outputlangs): float
    {
        if (empty($invoice->thirdparty) && method_exists($invoice, 'fetch_thirdparty')) {
            $invoice->fetch_thirdparty();
        }
        $number = array_sum(array_map('count', $groups)) . ' ' . $outputlangs->transnoentities('TmdAnnexCountInvoiced', $invoice->ref);

        $lines = [
            'TmdAnnexCustomer' => !empty($invoice->thirdparty) ? trim((string) $invoice->thirdparty->name) : '',
            'TmdAnnexPeriod'   => $this->periodText($groups, $outputlangs),
            'TmdAnnexCount'    => $number,
        ];
        $html = [];
        foreach ($lines as $label => $value) {
            if ($value !== '') {
                $html[] = '<b>' . dol_escape_htmltag($outputlangs->transnoentities($label)) . '</b> ' . dol_escape_htmltag($value);
            }
        }

        $paddings = $pdf->getCellPaddings();
        $pdf->setCellPaddings(5, 4, 5, 4);
        $pdf->SetFillColor(235, 235, 235);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont(pdf_getPDFFont($outputlangs), '', pdf_getPDFFontSize($outputlangs));
        $pdf->writeHTMLCell($width, 0, self::MARGIN, $y, implode('<br>', $html), 0, 1, true, true, 'L');
        $pdf->setCellPaddings($paddings['L'], $paddings['T'], $paddings['R'], $paddings['B']);

        return $pdf->GetY() + 8;
    }

    /**
     * Name of a requester above its table, with its number of DGD (« (suite) » on the next pages of a long table)
     *
     * @param  TCPDF     $pdf         PDF
     * @param  float     $y           Position
     * @param  string    $email       Requester, empty when none
     * @param  int       $count       Its requests
     * @param  bool      $continued   Its table goes on from the page before
     * @param  float     $width       Width of the page, without its margins (mm)
     * @param  Translate $outputlangs Language of the invoice
     * @return float                  Position after it
     */
    protected function drawRequester($pdf, float $y, string $email, int $count, bool $continued, float $width, Translate $outputlangs): float
    {
        $text = $outputlangs->transnoentities('TmdInvoiceRequester', $email !== '' ? $email : $outputlangs->transnoentities('TmdInvoiceNoRequester'))
            . ' ' . $outputlangs->transnoentities('TmdInvoiceRequesterCount', $count)
            . ($continued ? ' ' . $outputlangs->transnoentities('TmdAnnexContinued') : '');
        $pdf->SetFont(pdf_getPDFFont($outputlangs), 'B', pdf_getPDFFontSize($outputlangs));
        $pdf->SetTextColor(0, 0, 60);
        $pdf->SetXY(self::MARGIN, $y);
        $pdf->Cell($width, 6, $outputlangs->convToOutputCharset($text), 0, 0, 'L');

        return $y + 7;
    }

    /**
     * Head of a table, on a grey background
     *
     * @param  TCPDF     $pdf         PDF
     * @param  float     $y           Position
     * @param  Translate $outputlangs Language of the invoice
     * @return float                  Position after it
     */
    protected function drawTableHead($pdf, float $y, Translate $outputlangs): float
    {
        $pdf->SetFillColor(235, 235, 235);
        $pdf->Rect(self::MARGIN + self::TABLE_INDENT, $y, array_sum(self::COLUMNS), self::ROW_HEIGHT, 'F');
        $pdf->SetDrawColor(170, 170, 170);
        $pdf->Line(self::MARGIN + self::TABLE_INDENT, $y + self::ROW_HEIGHT, self::MARGIN + self::TABLE_INDENT + array_sum(self::COLUMNS), $y + self::ROW_HEIGHT);
        $this->drawRow($pdf, $y, array_map([$outputlangs, 'transnoentities'], array_keys(self::COLUMNS)), 'B', $outputlangs);

        return $y + self::ROW_HEIGHT;
    }

    /**
     * A row of a table, each text cut to its column
     *
     * @param  TCPDF     $pdf         PDF
     * @param  float     $y           Position
     * @param  string[]  $cells       Texts, in the order of the columns
     * @param  string    $style       Font style ('B' for the head)
     * @param  Translate $outputlangs Language of the invoice
     * @return void
     */
    protected function drawRow($pdf, float $y, array $cells, string $style, Translate $outputlangs): void
    {
        $pdf->SetFont(pdf_getPDFFont($outputlangs), $style, pdf_getPDFFontSize($outputlangs) - 1);
        $pdf->SetTextColor(0, 0, 0);
        $x = self::MARGIN + self::TABLE_INDENT;
        foreach (array_values(self::COLUMNS) as $i => $columnWidth) {
            $pdf->SetXY($x, $y);
            $pdf->Cell($columnWidth, self::ROW_HEIGHT, $outputlangs->convToOutputCharset($this->fit($pdf, (string) ($cells[$i] ?? ''), $columnWidth - 3)), 0, 0, 'L', false, '', 0, false, 'T', 'M');
            $x += $columnWidth;
        }
    }

    /**
     * Border of a table, or of its part on a page
     *
     * @param  TCPDF $pdf    PDF
     * @param  float $top    Top of the table
     * @param  float $bottom Bottom of its last row
     * @return void
     */
    protected function drawFrame($pdf, float $top, float $bottom): void
    {
        $pdf->SetDrawColor(170, 170, 170);
        $pdf->Rect(self::MARGIN + self::TABLE_INDENT, $top, array_sum(self::COLUMNS), $bottom - $top, 'D');
    }

    /**
     * A text cut to a width, with « … » when it is too long
     *
     * @param  TCPDF  $pdf   PDF, with the font of the text
     * @param  string $text  Text
     * @param  float  $width Width (mm)
     * @return string
     */
    protected function fit($pdf, string $text, float $width): string
    {
        if ($pdf->GetStringWidth($text) <= $width) {
            return $text;
        }
        while (dol_strlen($text) > 1 && $pdf->GetStringWidth($text . '…') > $width) {
            $text = dol_substr($text, 0, dol_strlen($text) - 1);
        }

        return rtrim($text) . '…';
    }

    /**
     * Logo of the company, as the models of the invoices take it (the small one unless MAIN_PDF_USE_LARGE_LOGO)
     *
     * @param  Facture $invoice Invoice (its entity)
     * @return string           Path, empty when there is none
     */
    protected function logo(Facture $invoice): string
    {
        global $conf, $mysoc;

        if (empty($mysoc->logo) || getDolGlobalInt('PDF_DISABLE_MYCOMPANY_LOGO')) {
            return '';
        }
        $entity = (int) ($invoice->entity ?? $conf->entity);
        $dir    = !empty($conf->mycompany->multidir_output[$entity]) ? $conf->mycompany->multidir_output[$entity] : $conf->mycompany->dir_output;
        $logo   = !getDolGlobalInt('MAIN_PDF_USE_LARGE_LOGO') && !empty($mysoc->logo_small) ? $dir . '/logos/thumbs/' . $mysoc->logo_small : $dir . '/logos/' . $mysoc->logo;

        return is_readable($logo) ? $logo : '';
    }

    /**
     * Timestamp of a date of a request, read from the database or already one
     *
     * @param  int|string|null $date Date
     * @return int                   0 when none
     */
    protected function time($date): int
    {
        return is_numeric($date) ? (int) $date : (int) $this->db->jdate($date);
    }
}
