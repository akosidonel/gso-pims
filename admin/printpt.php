<?php
// Keep legacy TCPDF deprecation notices out of the PDF response.
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
require_once __DIR__ . '/../database/databaseConnection.php';
if (!defined('GSO_AUTH_LIB_ONLY')) {
    define('GSO_AUTH_LIB_ONLY', true);
}
require_once('../auth/auth.php');
require_once('../tcpdf/tcpdf.php');
require_once('../include/summarize_print_rows.php');

class PDF extends TCPDF  
{
    public const FULL_FOOTER_OFFSET_MM = 126;
    public const PROCUREMENT_OFFSET_MM = 105;
    public const SIGNATORIES_OFFSET_MM = 67;

    public $supplier = '';
    public $po = '';
    public $pr = '';
    public $obr = '';
    public $code = '';
    public $previous_user = '';
    public $previous_dept = '';
    public $new_user = '';
    public $new_dept = '';
    public $fund_cluster = 'GENERAL FUND';
    public $parno = '';
    public $itemPage = 1;
    public $itemTotal = 1;

    public function header(){
        // Match the PAR/ICS No. position used by printpar.php.
        $this->Ln(42);
        $this->SetFont('dejavusans','',8);
        $this->SetX(168);
        $this->Cell(42,5,(string)$this->parno,0,0,'L');
        $this->SetY($this->GetY() + 2);
        $this->SetFont('dejavusans','',8);
        $this->SetX(28);
        $this->Cell(130,5,"CITY GOVERNMENT OF PARAÑAQUE",0,1);
        $this->SetX(28);
        $fund = isset($this->fund_cluster) && $this->fund_cluster ? $this->fund_cluster : 'GENERAL FUND';
        $this->Cell(130,5,$fund,0,1);
    }

    public function footer(){
        $this->SetY(-self::PROCUREMENT_OFFSET_MM);
        $this->SetX(130);
        $this->SetFont('dejavusans','',8);
        $this->Cell(62,5,$this->supplier,0,1);
        $this->SetX(130);
        $this->Cell(62,5,$this->po,0,1);
        $this->SetX(130);
        $this->Cell(62,5,$this->pr,0,1);
        $this->SetX(130);
        $this->Cell(62,5,$this->obr,0,1);
        $this->SetX(130);
        $this->Cell(62,5,$this->code,0,1);
        $cancelText = trim($this->previous_user . "\n" . $this->previous_dept);
        if ($cancelText !== '') {
            $this->SetY(-self::FULL_FOOTER_OFFSET_MM);
            $this->SetX(130);
            $this->SetFont('dejavusans', '', 9.5);
            $this->MultiCell(62, 5, $cancelText, 0, 'L', false, 1);
        }
        $this->SetY(-self::SIGNATORIES_OFFSET_MM);
        // Dynamically center $this->new_user below $this->new_dept
        $this->SetX(40);
        $this->SetFont('dejavusans','',9.5);
        $cellWidth = 95;
        $userWidth = $this->GetStringWidth($this->new_user);
        $xUser = 40 + (($cellWidth - $userWidth) / 2);
        // Dynamically center new_user to the left
        $cellWidth = 95;
        $userWidth = $this->GetStringWidth($this->new_user);
        $xUser = 8 + (($cellWidth - $userWidth) / 2); // move right by 8mm
        $this->SetX($xUser);
        $this->Cell($userWidth,5,$this->new_user,0,0,'C');
        $this->SetX(135);
        $this->Cell(40,5,"ATTY. ARVIN Q. TAPIA",0,0,'C');
        // Dynamically center new_dept to the left
        $this->Ln(5);
        $deptWidth = $this->GetStringWidth($this->new_dept);
        $xDept = 8 + (($cellWidth - $deptWidth) / 2); // move right by 8mm
        $this->SetY($this->GetY() + 10); // Lower by 10mm
        $this->SetX($xDept);
        $this->Cell($deptWidth,5,$this->new_dept,0,0,'C');
        $this->SetY($this->GetY()); // Keep same Y for OIC cell
        $this->SetX(135);
        $this->Cell(40,5,"OIC - GENERAL SERVICES OFFICE",0,0,'C');

        // Always print pagination a bit upward from the very bottom center
        $this->SetY(-25); // 25mm from bottom
        $this->SetFont('dejavusans','',9.5);
        // If per-item counters are set, use them; otherwise fall back to document-level counters
        if (property_exists($this, 'itemPage') && property_exists($this, 'itemTotal') && (int)$this->itemTotal > 0) {
            $pageNum = 'Page ' . ((int)$this->itemPage) . ' of ' . ((int)$this->itemTotal);
        } else {
            $pageNum = 'Page '.$this->getAliasNumPage().' of '.$this->getAliasNbPages();
        }
        $this->Cell(0, 10, $pageNum, 0, 0, 'C');
    }
  }

      if (isset($inventorySelectionRows) || isset($_GET['inventory_par']) || isset($_GET['reference_number']) || isset($_GET['refnumber'])) {
        $refnumber = trim((string)($_GET['reference_number'] ?? $_GET['refnumber'] ?? ''));
        $parFilter = isset($_GET['par']) ? trim($_GET['par']) : '';
                $parsRaw = isset($_GET['pars']) ? trim($_GET['pars']) : '';
                $parsFilter = [];
                if ($parsRaw !== '') {
                        $parts = array_map('trim', explode(',', $parsRaw));
                        $parts = array_filter($parts, function($v) { return $v !== ''; });
                        $parsFilter = array_values(array_unique($parts));
                        if (count($parsFilter) > 200) {
                                $parsFilter = array_slice($parsFilter, 0, 200);
                        }
                }
        if (isset($inventorySelectionRows)) {
            $rows = $inventorySelectionRows;
        } elseif (isset($_GET['inventory_par'])) {
            require_once __DIR__ . '/../include/general_fund_inventory_print.php';
            $inventoryFund = strtoupper(trim((string)($_GET['inventory_fund'] ?? 'GF')));
            if (!in_array($inventoryFund, ['GF', 'SEF'], true)) {
                exit('Unknown inventory fund.');
            }
            $inventoryRow = gso_fetch_inventory_print_row($conn, trim((string)$_GET['inventory_par']), $inventoryFund);
            $rows = ($inventoryRow && $inventoryRow['category'] === 'PAR') ? [$inventoryRow] : [];
        } else {
            $rows = gso_fetch_printpt_rows($conn, $refnumber, $parFilter, $parsFilter);
        }
        $isTransferPrint = false;
        if ($rows && $refnumber !== '' && !isset($inventorySelectionRows) && !isset($_GET['inventory_par'])
            && (PHP_SAPI === 'cli' || !empty($_SESSION['alogin']))) {
            require_once __DIR__ . '/../include/transfer_form_numbers.php';
            try {
                $transferRows = gso_transfer_rows_for_print($conn, $refnumber, 'PAR', array_column($rows, 'par_number'));
                $isTransferPrint = (bool)$transferRows;
                foreach ($rows as &$row) {
                    $row = $transferRows[$row['par_number']] ?? $row;
                }
                unset($row);
            } catch (Throwable $error) {
                http_response_code(422);
                header('Content-Type: text/plain; charset=UTF-8');
                exit('Unable to prepare the transfer PAR: ' . $error->getMessage());
            }
        }
        if(!empty($rows)){
            if (isset($inventorySelectionRows)) {
                require_once __DIR__ . '/../include/prepare_selected_par_print.php';
                try {
                    $rows = gso_prepare_selected_par_print($conn, $rows);
                } catch (Throwable $error) {
                    http_response_code(422);
                    header('Content-Type: text/plain; charset=UTF-8');
                    exit('Unable to prepare PAR printing: ' . $error->getMessage());
                }
            } elseif ($refnumber === '') {
                // Allocate missing form numbers from the acquisition period before grouping items.
                foreach ($rows as &$printRow) {
                    if (trim((string)($printRow['par_ics_number'] ?? '')) !== '') {
                        continue;
                    }
                    $acquisitionPeriod = gso_par_ics_acquisition_period($printRow['date_aquired'] ?? null);
                    if ($acquisitionPeriod === null) {
                        continue;
                    }
                    $propertyNumber = (string)$printRow['par_number'];
                    $table = $printRow['inventory_table'];
                    $propertyColumn = $table === 'property_sef' ? 'property_number' : 'par_number';
                    $stmtNumber = $conn->prepare("SELECT par_ics_number FROM {$table} WHERE {$propertyColumn} = ? LIMIT 1");
                    $stmtNumber->bind_param('s', $propertyNumber);
                    $stmtNumber->execute();
                    $storedRow = $stmtNumber->get_result()->fetch_assoc();
                    $stmtNumber->close();
                    if (!$storedRow) {
                        continue;
                    }
                    $formNumber = trim((string)($storedRow['par_ics_number'] ?? ''));
                    if ($formNumber === '') {
                        $formNumber = gso_generate_next_par_ics_number($conn, 'PAR', $acquisitionPeriod);
                        $stmtNumber = $conn->prepare("UPDATE {$table} SET par_ics_number = ? WHERE {$propertyColumn} = ? AND COALESCE(TRIM(par_ics_number), '') = ''");
                        $stmtNumber->bind_param('ss', $formNumber, $propertyNumber);
                        $stmtNumber->execute();
                        $stmtNumber->close();
                        // Reuse the saved value if another print request assigned it first.
                        $stmtNumber = $conn->prepare("SELECT par_ics_number FROM {$table} WHERE {$propertyColumn} = ? LIMIT 1");
                        $stmtNumber->bind_param('s', $propertyNumber);
                        $stmtNumber->execute();
                        $formNumber = (string)($stmtNumber->get_result()->fetch_assoc()['par_ics_number'] ?? '');
                        $stmtNumber->close();
                    }
                    $printRow['par_ics_number'] = $formNumber;
                }
                unset($printRow);
            }
            $useAcquisitionGroups = isset($inventorySelectionRows) || $isTransferPrint;
            $rows = summarizePrintRows($rows, true, $useAcquisitionGroups, $useAcquisitionGroups);

            $pdf = new PDF ('P','mm','A4',true,'UTF-8',false);

            // Helper: clear all dynamic footer fields for non-final pages
            function clearFooterFields($pdf) {
                $pdf->supplier = '';
                $pdf->po = '';
                $pdf->pr = '';
                $pdf->obr = '';
                $pdf->code = '';
                $pdf->previous_user = '';
                $pdf->previous_dept = '';
            }

            function buildPtRowHtml($chunkHtml, $wideHtml, $displayQty, $displayUnit, $displayPar, $displayDate, $displayAmount, $includeNothingFollows, $grouped) {
                $rows = '';
                if ($displayQty !== '' || $chunkHtml !== '') {
                    $details = $grouped
                        ? '<td width="307" colspan="2" align="left">' . $chunkHtml . '</td>'
                        : '<td width="220" align="justified">' . $chunkHtml . '</td><td width="87">' . $displayPar . '</td>';
                    $rows .= <<<EOD
                    <tr align="center">
                      <td width="51" align="center">$displayQty</td>
                      <td width="44.5" align="center">$displayUnit</td>
                      $details
                      <td width="55">$displayDate</td>
                      <td align="center">$displayAmount</td>
                    </tr>
                    EOD;
                }
                if ($wideHtml !== '') {
                    $rows .= '<tr><td colspan="6" align="left">' . $wideHtml . '</td></tr>';
                }
                if ($includeNothingFollows) {
                    $rows .= '<tr align="center"><td colspan="6">**NOTHING FOLLOWS**</td></tr>';
                }
                return '<table cellpadding="5" cellspacing="0" border="0">' . $rows . '</table>';
            }

            function gso_pt_unit_label($unitRaw, $qty) {
                $unit = strtoupper(trim((string)$unitRaw));
                $qty = (int)$qty;

                if ($unit === '') {
                    $unit = 'UNIT';
                }

                $singularUnits = [
                    'PCS' => 'PC',
                    'PIECE' => 'PC',
                    'PIECES' => 'PC',
                    'UNITS' => 'UNIT',
                    'LOTS' => 'LOT',
                    'SETS' => 'SET',
                    'GALS' => 'GAL',
                    'LITERS' => 'L',
                    'LITRES' => 'L',
                    'BOXES' => 'BOX',
                    'PACKS' => 'PACK',
                    'ROLLS' => 'ROLL',
                    'METERS' => 'METER',
                    'METRES' => 'METER',
                    'BOOKS' => 'BOOK',
                    'COPIES' => 'COPY',
                    'TANKS' => 'TANK'
                ];
                if (isset($singularUnits[$unit])) {
                    $unit = $singularUnits[$unit];
                }

                if ($qty <= 1) {
                    return $unit;
                }

                $pluralUnits = [
                    'PC' => 'PCS',
                    'UNIT' => 'UNITS',
                    'LOT' => 'LOTS',
                    'SET' => 'SETS',
                    'GAL' => 'GALS',
                    'L' => 'L',
                    'BOX' => 'BOXES',
                    'PACK' => 'PACKS',
                    'ROLL' => 'ROLLS',
                    'METER' => 'METERS',
                    'BOOK' => 'BOOKS',
                    'COPY' => 'COPIES',
                    'TANK' => 'TANKS'
                ];

                return $pluralUnits[$unit] ?? ($unit . 'S');
            }

            function paginatePtDescription($pdf, array $blocks, float $descriptionWidthMm, float $detailWidthMm, int $continuationLines, int $finalLines): array {
                $measuredParts = [];

                foreach ($blocks as [$block, $fullWidth]) {
                    $widthMm = $fullWidth ? $detailWidthMm : $descriptionWidthMm;
                    $lineCount = $pdf->getNumLines($block, $widthMm);
                    $parts = [$block];
                    if ($lineCount > $finalLines) {
                        // Keep each property's serials together when the entry fits on a page.
                        $parts = [];
                        foreach (explode("\n", $block) as $line) {
                            $words = preg_split('/\s+/', trim($line));
                            $part = '';
                            foreach ($words as $word) {
                                $candidate = $part === '' ? $word : $part . ' ' . $word;
                                if ($part !== '' && $pdf->getNumLines($candidate, $widthMm) > 1) {
                                    $parts[] = $part;
                                    $part = $word;
                                } else {
                                    $part = $candidate;
                                }
                            }
                            $parts[] = $part;
                        }
                    }

                    foreach ($parts as $part) {
                        $measuredParts[] = ['text' => $part, 'lines' => $pdf->getNumLines($part, $widthMm), 'fullWidth' => $fullWidth];
                    }
                }

                // Fill the footer page first so indivisible property entries cannot force an extra page.
                $pages = [];
                $pageParts = [];
                $linesUsed = 0;
                $pageLimit = $finalLines;
                foreach (array_reverse($measuredParts) as $part) {
                    if ($pageParts && $linesUsed + $part['lines'] > $pageLimit) {
                        $pages[] = ['parts' => array_reverse($pageParts), 'lines' => $linesUsed];
                        $pageParts = [];
                        $linesUsed = 0;
                        $pageLimit = $continuationLines;
                    }
                    $pageParts[] = $part;
                    $linesUsed += $part['lines'];
                }
                $pages[] = ['parts' => array_reverse($pageParts), 'lines' => $linesUsed];
                $pages = array_reverse($pages);

                // Fill earlier sheets while leaving a readable continuation with the footer.
                for ($i = 0; $i < count($pages) - 1; $i++) {
                    $next = $i + 1;
                    $minimum = min($pages[$next]['lines'], (int)ceil($finalLines / 3));
                    while (count($pages[$next]['parts']) > 1) {
                        $part = $pages[$next]['parts'][0];
                        if ($pages[$i]['lines'] + $part['lines'] > $continuationLines
                            || $pages[$next]['lines'] - $part['lines'] < $minimum) {
                            break;
                        }
                        $pages[$i]['parts'][] = array_shift($pages[$next]['parts']);
                        $pages[$i]['lines'] += $part['lines'];
                        $pages[$next]['lines'] -= $part['lines'];
                    }
                }

                return array_column($pages, 'parts');
            }

            function gso_pt_bundle_table_columns(mysqli $conn, string $table): array {
                static $cache = [];

                $tableKey = strtolower(trim($table));
                if ($tableKey === '') { return []; }
                if (isset($cache[$tableKey])) { return $cache[$tableKey]; }

                $safeTable = preg_replace('/[^A-Za-z0-9_]/', '', $tableKey);
                if ($safeTable === '') {
                    $cache[$tableKey] = [];
                    return $cache[$tableKey];
                }

                $cache[$tableKey] = [];
                if ($resCols = mysqli_query($conn, "SHOW COLUMNS FROM `{$safeTable}`")) {
                    while ($colRow = mysqli_fetch_assoc($resCols)) {
                        $field = strtolower(trim((string)($colRow['Field'] ?? '')));
                        if ($field !== '') {
                            $cache[$tableKey][$field] = true;
                        }
                    }
                    mysqli_free_result($resCols);
                }

                return $cache[$tableKey];
            }

            function gso_pt_bundle_union_field(array $columns, string $column): string {
                return isset($columns[$column]) ? $column : ('NULL AS ' . $column);
            }

            function gso_pt_fetch_bundles_for_parent(mysqli $conn, string $bundleWith): array {
                $bundleWith = strtoupper(trim($bundleWith));
                if ($bundleWith === '') { return []; }

                $gfColumns = gso_pt_bundle_table_columns($conn, 'bundle_gen_fund');
                $sefColumns = gso_pt_bundle_table_columns($conn, 'bundle_sef');

                $sql = "
                    SELECT
                        nb.property_number AS bundle_property_number,
                        COALESCE(nb.item, np_bundle.item, gf.item, sf.item, '') AS item,
                        COALESCE(nb.model, np_bundle.model, gf.model, sf.model, '') AS model,
                        COALESCE(nb.description, np_bundle.description, gf.description, sf.description, '') AS description,
                        COALESCE(nb.serial_number, np_bundle.serial_number, gf.serial_number, sf.serial_number, '') AS serial_number,
                        COALESCE(nb.serial_number_2, np_bundle.serial_number_2, gf.serial_number_2, sf.serial_number_2, '') AS serial_number_2
                    FROM (
                        SELECT property_number, bundle_with, item, model, description, serial_number, serial_number_2 FROM new_bundle_purchase
                        UNION ALL
                        SELECT property_number, bundle_with, " . gso_pt_bundle_union_field($gfColumns, 'item') . ", " . gso_pt_bundle_union_field($gfColumns, 'model') . ", " . gso_pt_bundle_union_field($gfColumns, 'description') . ", " . gso_pt_bundle_union_field($gfColumns, 'serial_number') . ", " . gso_pt_bundle_union_field($gfColumns, 'serial_number_2') . " FROM bundle_gen_fund
                        UNION ALL
                        SELECT property_number, bundle_with, " . gso_pt_bundle_union_field($sefColumns, 'item') . ", " . gso_pt_bundle_union_field($sefColumns, 'model') . ", " . gso_pt_bundle_union_field($sefColumns, 'description') . ", " . gso_pt_bundle_union_field($sefColumns, 'serial_number') . ", " . gso_pt_bundle_union_field($sefColumns, 'serial_number_2') . " FROM bundle_sef
                    ) nb
                    LEFT JOIN new_purchase np_bundle ON np_bundle.id = (
                        SELECT np2.id
                        FROM new_purchase np2
                        WHERE np2.property_number = nb.property_number
                          AND COALESCE(np2.unit_value, 0) = 0
                        ORDER BY np2.id ASC
                        LIMIT 1
                    )
                    LEFT JOIN par_gen_fund gf ON gf.par_number = nb.property_number
                    LEFT JOIN property_sef sf ON sf.property_number = nb.property_number
                    WHERE UPPER(nb.bundle_with) = UPPER(?)
                    ORDER BY nb.property_number ASC
                ";

                $out = [];
                if ($stmtBundle = $conn->prepare($sql)) {
                    $stmtBundle->bind_param('s', $bundleWith);
                    $stmtBundle->execute();
                    $resBundle = $stmtBundle->get_result();
                    while ($bundleRow = $resBundle->fetch_assoc()) {
                        $bp = strtoupper(trim((string)($bundleRow['bundle_property_number'] ?? '')));
                        if ($bp === '') { continue; }
                        $rowKey = sha1(
                            $bp . '|' .
                            strtoupper(trim((string)($bundleRow['item'] ?? ''))) . '|' .
                            strtoupper(trim((string)($bundleRow['model'] ?? ''))) . '|' .
                            strtoupper(trim((string)($bundleRow['description'] ?? ''))) . '|' .
                            strtoupper(trim((string)($bundleRow['serial_number'] ?? ''))) . '|' .
                            strtoupper(trim((string)($bundleRow['serial_number_2'] ?? '')))
                        );
                        $out[$rowKey] = $bundleRow;
                    }
                    $stmtBundle->close();
                }

                return array_values($out);
            }

            function gso_pt_bundle_description_blocks(array $bundlesByParentPropertyNumbers): array {
                $groups = [];

                foreach ($bundlesByParentPropertyNumbers as $bundleRows) {
                    if (!is_array($bundleRows) || count($bundleRows) === 0) { continue; }
                    foreach ($bundleRows as $bundleRow) {
                        $item = trim((string)($bundleRow['item'] ?? ''));
                        $model = trim((string)($bundleRow['model'] ?? ''));
                        $desc = trim((string)($bundleRow['description'] ?? ''));
                        $s1 = trim((string)($bundleRow['serial_number'] ?? ''));
                        $s2 = trim((string)($bundleRow['serial_number_2'] ?? ''));

                        $part = trim($item . ' ' . $model);
                        $detail = $part !== '' ? $part : '';
                        if ($desc !== '') {
                            $detail = $detail !== '' ? ($detail . ' - ' . $desc) : $desc;
                        }

                        $dedupeKey = strtoupper(trim($detail));
                        if (!isset($groups[$dedupeKey])) {
                            $groups[$dedupeKey] = ['detail' => $detail, 'serials' => []];
                        }
                        foreach ([$s1, $s2] as $serial) {
                            if ($serial !== '' && !in_array($serial, $groups[$dedupeKey]['serials'], true)) {
                                $groups[$dedupeKey]['serials'][] = $serial;
                            }
                        }
                    }
                }

                $blocks = [];
                foreach ($groups as $group) {
                    $line = $group['detail'];
                    if ($group['serials']) {
                        $line .= ' (SN: ' . implode(', ', $group['serials']) . ')';
                    }
                    if ($line === '') {
                        continue;
                    }
                    if (!$blocks) {
                        $line = "\nBundle Items:\n" . $line;
                    }
                    $blocks[] = $line;
                }

                return $blocks;
            }

            $bundleCache = [];
            foreach ($rows as $rowIndex => $bundleRow) {
                $propertyNumbers = [];
                if (isset($bundleRow['par_numbers']) && is_array($bundleRow['par_numbers']) && count($bundleRow['par_numbers']) > 0) {
                    $propertyNumbers = $bundleRow['par_numbers'];
                } elseif (trim((string)($bundleRow['par_number'] ?? '')) !== '') {
                    $propertyNumbers = [$bundleRow['par_number']];
                }

                $bundlesByProperty = [];
                foreach ($propertyNumbers as $propertyNumber) {
                    $pnKey = strtoupper(trim((string)$propertyNumber));
                    if ($pnKey === '') { continue; }
                    if (!array_key_exists($pnKey, $bundleCache)) {
                        $bundleCache[$pnKey] = gso_pt_fetch_bundles_for_parent($conn, $pnKey);
                    }
                    if (!empty($bundleCache[$pnKey])) {
                        $bundlesByProperty[$pnKey] = $bundleCache[$pnKey];
                    }
                }

                if (!empty($bundlesByProperty)) {
                    $rows[$rowIndex]['bundles_by_property'] = $bundlesByProperty;
                }
            }

                      foreach ($rows as $row) {
              $model = $row['model'];
              $description = $row['description'];
              $price = $row['unit_value'];
              $date = $row['date_aquired'];
              $qty = $row['qty'] ?? 1;
              $totalValue = $row['total_value'] ?? (float)$price;
              $amount = "₱".number_format($totalValue, 2, ".", ",");
              if ($qty > 1) {
                  $unitAmount = "₱".number_format((float)$price, 2, ".", ",");
                  $amount = '<table cellpadding="0" cellspacing="0">'
                      . '<tr><td align="center">' . $unitAmount . '</td></tr>'
                      . '<tr><td align="center" style="border-top: 1px solid #000;">' . $amount . '</td></tr>'
                      . '</table>';
              }
              $supplier = $row['supplier'];
              $po = $row['purchase_order'];
              $pr = $row['purchase_request'];
              $obr = $row['obr_number'];
              $code = $row['account_code'];
              $parIcsNumber = trim((string)($row['par_ics_number'] ?? ''));
              $formNumbers = array_unique($row['form_numbers']);
              $hasMultipleFormNumbers = count($formNumbers) > 1;
              if ($hasMultipleFormNumbers) {
                  $parIcsNumber = 'SEE DESCRIPTION';
              }
              $pvuser = $row['previous_user'];
              $pvdept = $row['previous_dept'];
              $newuser = $row['user'];
                  $fundCluster = strtoupper(trim($row['fund'] ?? 'GENERAL FUND'));
              $newdept = $row['department_name'];
              $bundlesByProp = (isset($row['bundles_by_property']) && is_array($row['bundles_by_property'])) ? $row['bundles_by_property'] : [];
              $baseDescription = trim($model . ' - ' . $description, " -");
              $descriptionBlocks = [[$baseDescription === '' ? 'No property description available.' : $baseDescription, false]];
              if ($hasMultipleFormNumbers) {
                  $descriptionBlocks[] = ['PAR Nos.: ' . implode(', ', array_filter($formNumbers, static fn($number) => $number !== '')), false];
              }

              // Place grouped property and serial entries below the summary across the printable width.
              $compactDetails = $qty > 1;
              foreach ($row['par_numbers'] as $index => $propertyNumber) {
                  $serial1 = $row['serial_numbers'][$index];
                  $serial2 = $row['serial_numbers_2'][$index];
                  if ($compactDetails) {
                      $details = 'Property No.: ' . $propertyNumber;
                      if ($serial1 !== '') {
                          $details .= ' | SN 1: ' . $serial1;
                      }
                      if ($serial2 !== '') {
                          $details .= ' | SN 2: ' . $serial2;
                      }
                      $descriptionBlocks[] = [$details, true];
                  } else {
                      $descriptionBlocks[] = ['SN 1: ' . ($serial1 !== '' ? $serial1 : 'N/A')
                          . "\nSN 2: " . ($serial2 !== '' ? $serial2 : 'N/A'), false];
                  }
              }
              foreach (gso_pt_bundle_description_blocks($bundlesByProp) as $bundleBlock) {
                  $descriptionBlocks[] = [$bundleBlock, $compactDetails];
              }

              $pdf->SetFont('dejavusans', '', 8);
              $bodyOffsetMm = 52.5;
              // Both layouts use 5 px of padding on each side.
              $descWidthMm = $pdf->getHTMLUnitToUnits($compactDetails ? '297px' : '210px');
              $margins = $pdf->getMargins();
              $detailWidthMm = $pdf->getPageWidth() - $margins['left'] - $margins['right']
                  - $pdf->getHTMLUnitToUnits('10px');
              $contentStartY = $pdf->getMargins()['top'] + $bodyOffsetMm;
              $lineHeightMm = $pdf->getCellHeight($pdf->getFontSize(), false);
              // Continuation pages only need room for table padding and signatories.
              $continuationHeightMm = $pdf->getPageHeight() - PDF::SIGNATORIES_OFFSET_MM - $contentStartY - 6;
              // The final page also needs room for "NOTHING FOLLOWS" and the transfer details.
              $footerOffset = trim((string)$pvuser) === '' ? PDF::PROCUREMENT_OFFSET_MM : PDF::FULL_FOOTER_OFFSET_MM;
              $finalHeightMm = $pdf->getPageHeight() - $footerOffset - $contentStartY - 12;
              if ($compactDetails) {
                  // Account for the extra table row padding and the two-line amount cell.
                  $summaryAllowance = $pdf->getHTMLUnitToUnits('10px') + $lineHeightMm;
                  $continuationHeightMm -= $summaryAllowance;
                  $finalHeightMm -= $summaryAllowance;
              }
              $continuationLines = (int)floor($continuationHeightMm / $lineHeightMm);
              $finalLines = (int)floor($finalHeightMm / $lineHeightMm);
              $chunks = paginatePtDescription($pdf, $descriptionBlocks, $descWidthMm, $detailWidthMm, $continuationLines, $finalLines);

              $last_idx = count($chunks) - 1;

              // footer fields only on the last page for this item section
              foreach ($chunks as $idx => $parts) {
                  // Add a page for this chunk (this closes previous page)
                  $pdf->fund_cluster = ($fundCluster === 'SEF' || $fundCluster === 'SPECIAL EDUCATION FUND') ? 'SPECIAL EDUCATION FUND' : 'GENERAL FUND';
                  $pdf->parno = $parIcsNumber;
                  $pdf->AddPage();
                  $pdf->new_user = $newuser;
                  $pdf->new_dept = $newdept;
                  $pdf->itemTotal = count($chunks);
                  $pdf->Ln($bodyOffsetMm);
                  $pdf->SetFont('dejavusans', '', 8);

                  $descriptionLines = [];
                  $wideLines = [];
                  foreach ($parts as $part) {
                      if ($part['fullWidth']) {
                          $wideLines[] = $part['text'];
                      } else {
                          $descriptionLines[] = $part['text'];
                      }
                  }
                  $chunkHtml = nl2br(htmlspecialchars(implode("\n", $descriptionLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                  $wideHtml = nl2br(htmlspecialchars(implode("\n", $wideLines), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

                  // Only display PAR / Date / Amount on the first page of this item
                  $displayPar = ($idx === 0 && !$compactDetails)
                      ? nl2br(htmlspecialchars(collapsePropertyNumbers($row['par_numbers']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
                      : '';
                  $displayDate = ($idx === 0) ? $date : '';
                  $displayAmount = ($idx === 0) ? $amount : '';
                  $displayQty = ($idx === 0) ? (string)$qty : '';
                  $displayUnit = ($idx === 0) ? gso_pt_unit_label((string)($row['unit'] ?? ''), $qty) : '';

                                    $html = buildPtRowHtml(
                                            $chunkHtml,
                                            $wideHtml,
                                            $displayQty,
                                            $displayUnit,
                                            $displayPar,
                                            $displayDate,
                                            $displayAmount,
                                            ($idx === $last_idx),
                                            $compactDetails
                                    );
                  $pdf->writeHTML($html,true,false,false,false,'');

                  // Configure footer fields for THIS page (used when this page is closed on next AddPage/Output)
                  if ($idx === $last_idx) {
                      $pdf->supplier = "SUPPLIER: $supplier";
                      $pdf->po = "P.O NO. : $po";
                      $pdf->pr = "P.R NO. : $pr";
                      $pdf->obr = "O.B.R NO. : $obr";
                      $pdf->code = "ACCOUNT CODE: $code";
                      $pdf->previous_user = trim((string)$pvuser) !== '' ? "This will cancel previous P.A.R issued to $pvuser" : '';
                      $pdf->previous_dept = trim((string)$pvuser) !== '' && trim((string)$pvdept) !== '' ? "of $pvdept" : '';
                  } else {
                      clearFooterFields($pdf);
                  }

                  // Set per-item current page AFTER writing content, so footer uses correct values when this page closes later
                  $pdf->itemPage = $idx + 1;
              }
            }

            // Output a single PDF for all items
            $pdf->Output();
        } else {
            exit('No PAR transfer records found for this reference number.');
        }
      } else {
        exit('Missing reference number.');
      }
?>
