<?php
// Integration regression check. Temporary tables shadow real inventory tables;
// this connection never updates production inventory records.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GSO_AUTH_LIB_ONLY', true);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../auth/auth.php';
require_once __DIR__ . '/../include/transfer_form_numbers.php';

function checkSelectedPar(bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
}

foreach (array_merge(gso_par_ics_source_tables($conn), ['return_to_stock']) as $table) {
    $conn->query("CREATE TEMPORARY TABLE {$table} (
        par_number VARCHAR(80) PRIMARY KEY, par_ics_number VARCHAR(80),
        date_aquired VARCHAR(30), unit_value DECIMAL(14,2), description TEXT
    ) ENGINE=InnoDB");
}
$fixture = static function (string $property, string $number, string $date = '2023', float $value = 382000, string $user = '1'): array {
    return ['par_number' => $property, 'par_ics_number' => $number, 'date_aquired' => $date,
        'unit_value' => $value, 'emp_id' => $user, 'user' => 'EMPLOYEE ' . $user,
        'description' => 'FLOOR MOUNTED AIRCONDITIONER', 'model' => 'MODEL A', 'unit' => 'UNIT',
        'category' => 'PAR', 'inventory_table' => 'par_gen_fund', 'fund' => 'GENERAL FUND',
        'department_name' => 'OFFICE A', 'serial_number' => 'SN-' . $property,
        'serial_number_2' => 'SN2-' . $property, 'supplier' => 'SUPPLIER A',
        'purchase_order' => '123', 'purchase_request' => '456', 'obr_number' => '789',
        'account_code' => '1-07-05-990', 'previous_user' => '', 'previous_dept' => ''];
};
$rows = [
    $fixture('A', '202301-P0001'), $fixture('B', '202611-P0081'),
    $fixture('C', '', '2023', 100), $fixture('D', '', '2023', 382000, '2'),
    $fixture('E', '', '2023-02-10'),
];
$insert = $conn->prepare('INSERT INTO par_gen_fund VALUES (?, ?, ?, ?, ?)');
foreach ($rows as $row) {
    $insert->bind_param('sssds', $row['par_number'], $row['par_ics_number'], $row['date_aquired'], $row['unit_value'], $row['description']);
    $insert->execute();
}
// Existing numbers in another fund and a new purchase must both be skipped.
$conn->query("INSERT INTO property_sef VALUES ('SEF', '202301-P0040', '2023', 1, '')");
$conn->query("INSERT INTO new_purchase VALUES ('NP', '202301-P0041', '2023', 1, '')");
$prepared = gso_prepare_selected_par_print($conn, $rows);
$summary = summarizePrintRows($prepared, true, true, true);
checkSelectedPar(count($summary) === 4, 'Matching items must combine, with distinct user/value/period kept separate.');
checkSelectedPar($summary[0]['qty'] === 2 && $summary[0]['total_value'] === 764000.0, 'Summary quantity or total is incorrect.');
checkSelectedPar($prepared[0]['par_ics_number'] === '202301-P0042' && $prepared[1]['par_ics_number'] === '202301-P0042', 'Old numbers must be replaced by one available acquisition-based number.');
checkSelectedPar($prepared[4]['par_ics_number'] === '202302-P0001', 'Acquisition month must determine prefix.');
checkSelectedPar($summary[0]['serial_numbers'] === ['SN-A', 'SN-B'] && $summary[0]['par_numbers'] === ['A', 'B'], 'Property and serial details were lost.');
checkSelectedPar(gso_prepare_selected_par_print($conn, $rows) === $prepared, 'Repeat prints must retain saved valid numbers.');
foreach ($prepared as $row) {
    $stored = $conn->query("SELECT par_ics_number FROM par_gen_fund WHERE par_number = '" . $conn->real_escape_string($row['par_number']) . "'")->fetch_row()[0];
    checkSelectedPar($stored === $row['par_ics_number'], 'Printed and persisted number differ.');
}
// A valid-looking number shared by an unrelated inventory record is a collision.
$conn->query("INSERT INTO donation VALUES ('DON', '202302-P0001', '2023', 1, '')");
$repaired = gso_prepare_selected_par_print($conn, [$prepared[4]]);
checkSelectedPar($repaired[0]['par_ics_number'] === '202302-P0002', 'Cross-table duplicate was not repaired.');
// Invalid dates stop the entire selection before changing any numbers.
$invalid = $fixture('INVALID', '', '2023-02-30');
$conn->query("INSERT INTO par_gen_fund VALUES ('INVALID', '', '2023-02-30', 1, '')");
try {
    gso_prepare_selected_par_print($conn, [$prepared[0], $invalid]);
    throw new LogicException('An invalid acquisition date was accepted.');
} catch (RuntimeException $error) {
    checkSelectedPar(strpos($error->getMessage(), 'acquisition date') !== false, 'Unexpected validation failure.');
}
// Procurement details must not be silently replaced with the first item’s values.
$differentFooter = $prepared;
$differentFooter[1]['purchase_order'] = 'DIFFERENT PO';
checkSelectedPar(count(summarizePrintRows($differentFooter, true, true, true)) === 5, 'Conflicting footer details must stay separate.');
checkSelectedPar(count(summarizePrintRows($rows, true, true)) === 5, 'Legacy grouping must remain unchanged.');

$conn->query("ALTER TABLE property_sef ADD property_number VARCHAR(80)");
$conn->query("CREATE TEMPORARY TABLE items_user_history (
    id INT AUTO_INCREMENT PRIMARY KEY, par_number VARCHAR(80), reference_number VARCHAR(80),
    previous_user VARCHAR(80), previous_dept VARCHAR(80), new_user INT, new_dept VARCHAR(80))");
$conn->query("CREATE TEMPORARY TABLE general_fund_property_history (
    id INT AUTO_INCREMENT PRIMARY KEY, par_number VARCHAR(80), reference_number VARCHAR(80),
    emp_id INT, status INT, category VARCHAR(10))");
$conn->query("CREATE TEMPORARY TABLE sef_property_history (
    id INT AUTO_INCREMENT PRIMARY KEY, property_number VARCHAR(80), reference_number VARCHAR(80),
    emp_id INT, status INT, category VARCHAR(10))");
$conn->query("CREATE TEMPORARY TABLE employee (emp_id INT, emp_name VARCHAR(80))");
$conn->query("CREATE TEMPORARY TABLE department (department_code VARCHAR(80), department_name VARCHAR(80))");
$conn->query("INSERT INTO employee VALUES (1, 'NEW END USER')");
$conn->query("INSERT INTO department VALUES ('CODE', 'OFFICE')");
$conn->query("INSERT INTO par_gen_fund VALUES
    ('T1', '201901-P0001', '2019', 125900, 'AIR CONDITIONER'),
    ('T2', '201901-P0002', '2019', 125900, 'AIR CONDITIONER'),
    ('T3', '', '2019', 5000, 'FAN'),
    ('T4', '', '2019', 5000, 'FAN'),
    ('OLD', '201901-I0001', '2019', 5000, 'FAN')");
$conn->query("INSERT INTO return_to_stock VALUES ('STOCK', '201901-I0020', '2019', 5000, '')");
$conn->query("INSERT INTO items_user_history (par_number, reference_number, previous_user, previous_dept, new_user, new_dept)
    VALUES ('T1','R','PREVIOUS','OFFICE',1,'CODE'), ('T2','R','PREVIOUS','OFFICE',1,'CODE'),
           ('T3','R','PREVIOUS','OFFICE',1,'CODE'), ('T4','R','PREVIOUS','OFFICE',1,'CODE'),
           ('OLD','R','PREVIOUS','OFFICE',1,'CODE')");
$conn->query("INSERT INTO general_fund_property_history (par_number, reference_number, emp_id, status, category)
    VALUES ('T1','R',1,1,'PAR'), ('T2','R',1,1,'PAR'),
           ('T3','R',1,1,'ICS'), ('T4','R',1,1,'ICS'), ('OLD','R',1,0,'ICS')");

$partial = gso_transfer_rows_for_print($conn, 'R', 'PAR', ['T1']);
checkSelectedPar(count($partial) === 1 && $partial['T1']['par_ics_number'] === '201901-P0003', 'Partial transfer reprint must return a single property with the full group’s new number.');
$parTransfer = gso_transfer_rows_for_print($conn, 'R', 'PAR', ['T1', 'T2']);
checkSelectedPar(array_unique(array_column($parTransfer, 'par_ics_number')) === ['201901-P0003'], 'The whole transfer PAR group must keep its saved number.');
$icsTransfer = gso_transfer_rows_for_print($conn, 'R', 'ICS', ['T3', 'T4', 'OLD']);
checkSelectedPar(count($icsTransfer) === 2 && array_unique(array_column($icsTransfer, 'par_ics_number')) === ['201901-I0021'], 'A blank ICS group must get one available number and exclude inactive assignments.');
checkSelectedPar($conn->query("SELECT par_ics_number FROM par_gen_fund WHERE par_number = 'OLD'")->fetch_row()[0] === '201901-I0001', 'Inactive assignments must not be renumbered.');
$renderCompact = in_array('--render-compact-transfer', $argv, true);
$renderSpace = in_array('--render-space-transfer', $argv, true);
$renderTransfer = $renderCompact || $renderSpace || in_array('--render-transfer', $argv, true);
if (in_array('--render', $argv, true) || $renderTransfer) {
    // Empty bundle fixtures keep the PDF check independent of real equipment.
    foreach (['bundle_gen_fund', 'bundle_sef', 'new_bundle_purchase'] as $table) {
        $conn->query("CREATE TEMPORARY TABLE {$table} (
            property_number VARCHAR(80), bundle_with VARCHAR(80), item TEXT,
            model TEXT, description TEXT, serial_number TEXT, serial_number_2 TEXT
        ) ENGINE=InnoDB");
    }
    foreach (['par_gen_fund', 'property_sef', 'new_purchase'] as $table) {
        $propertyColumn = $table === 'property_sef' ? '' : 'ADD property_number VARCHAR(80),';
        $conn->query("ALTER TABLE {$table} ADD id INT, {$propertyColumn}
            ADD item TEXT, ADD model TEXT, ADD serial_number TEXT, ADD serial_number_2 TEXT");
    }
    if ($renderTransfer) {
        foreach (['par_gen_fund', 'property_sef'] as $table) {
            $conn->query("ALTER TABLE {$table} ADD category VARCHAR(10), ADD fund VARCHAR(60),
                ADD supplier VARCHAR(80), ADD purchase_order VARCHAR(80), ADD purchase_request VARCHAR(80),
                ADD obr_number VARCHAR(80), ADD account_code VARCHAR(80)");
        }
        $conn->query("ALTER TABLE department ADD dept_id INT");
        $conn->query("UPDATE par_gen_fund SET category = 'PAR', fund = 'GENERAL FUND', model = 'DAIKIN',
            serial_number = CONCAT('SN-', par_number), serial_number_2 = CONCAT('SN2-', par_number)
            WHERE par_number IN ('T1', 'T2')");
        $reference = $renderSpace ? 'SPACE' : ($renderCompact ? 'COMPACT' : 'R');
        $propertyCount = $renderSpace ? 25 : ($renderCompact ? 20 : 36);
        $insertEquipment = $conn->prepare("INSERT INTO par_gen_fund
            (par_number, par_ics_number, date_aquired, unit_value, description, category, fund, model, serial_number, serial_number_2)
            VALUES (?, '', '2019', ?, ?, 'PAR', 'GENERAL FUND', 'DAIKIN', ?, ?)");
        $insertTransfer = $conn->prepare("INSERT INTO items_user_history
            (par_number, reference_number, previous_user, previous_dept, new_user, new_dept)
            VALUES (?, ?, ?, 'OFFICE', 1, 'CODE')");
        $insertAssignment = $conn->prepare("INSERT INTO general_fund_property_history
            (par_number, reference_number, emp_id, status, category) VALUES (?, ?, 1, 1, 'PAR')");
        if ($reference === 'R') {
            $conn->query("UPDATE items_user_history SET previous_user = 'PREVIOUS ACCOUNTABLE OFFICER'
                WHERE par_number IN ('T1', 'T2')");
        }
        $properties = $reference === 'R' ? ['T1', 'T2'] : [];
        for ($i = count($properties) + 1; $i <= $propertyCount; $i++) {
            $property = sprintf('2019-05-990-%04d-101', $i);
            $price = $renderCompact ? ($i <= 16 ? 120200 : 111200) : 125900;
            $description = $renderCompact
                ? 'WINDOW TYPE NON INVERTER AIR CONDITIONER WITH INSTALLATION MODEL SERIES 250'
                : 'AIR CONDITIONER';
            if ($renderSpace) {
                $price = 107250;
                $description = 'COMPUTER SET I5-8400/8GB RAM 2TB/NVIDIA 2GB GT7030 ODD/WIN 10H/22" LED MONITOR W/500W METAL BLACK AVR';
                if ($i > 23) {
                    $description .= ' TYPE ' . $i;
                }
            }
            $serial1 = sprintf('13891907-%05d', $i);
            $serial2 = $renderCompact ? '' : sprintf('13891908-%05d', $i);
            $insertEquipment->bind_param('sdsss', $property, $price, $description, $serial1, $serial2);
            $insertEquipment->execute();
            $previousUser = $renderSpace ? '' : 'PREVIOUS ACCOUNTABLE OFFICER';
            $insertTransfer->bind_param('sss', $property, $reference, $previousUser);
            $insertTransfer->execute();
            $insertAssignment->bind_param('ss', $property, $reference);
            $insertAssignment->execute();
            $properties[] = $property;
        }
        $_GET = ['reference_number' => $reference, 'pars' => implode(',', $properties)];
    } else {
        $inventorySelectionRows = array_slice($prepared, 0, 2);
    }
    chdir(__DIR__ . '/../admin');
    ob_start();
    require __DIR__ . '/../admin/printpt.php';
    $bytes = ob_get_clean();
    checkSelectedPar(substr($bytes, 0, 5) === '%PDF-' && strpos(substr($bytes, -32), '%%EOF') !== false, 'Incomplete PDF output.');
    $expectedPages = $renderSpace ? 3 : ($renderTransfer ? 2 : 1);
    $actualPages = preg_match_all('/\/Type\s*\/Page\b/', $bytes);
    checkSelectedPar($actualPages === $expectedPages, "Expected {$expectedPages} PAR pages, got {$actualPages}.");
    if ($renderTransfer) {
        $stored = $conn->prepare("SELECT COUNT(*), COUNT(DISTINCT p.par_ics_number)
            FROM par_gen_fund AS p JOIN general_fund_property_history AS h ON h.par_number = p.par_number
            WHERE h.reference_number = ? AND h.category = 'PAR' AND h.status = 1");
        $stored->bind_param('s', $reference);
        $stored->execute();
        $groupCount = $renderSpace ? 3 : ($renderCompact ? 2 : 1);
        checkSelectedPar(array_map('intval', $stored->get_result()->fetch_row()) === [$propertyCount, $groupCount],
            'The printed transfer must save one number per summarized group.');
    }
    $pdfPath = sys_get_temp_dir() . ($renderSpace ? '/space-transfer-par-check.pdf'
        : ($renderCompact ? '/compact-transfer-par-check.pdf'
        : ($renderTransfer ? '/transfer-par-check.pdf' : '/selected-par-check.pdf')));
    file_put_contents($pdfPath, $bytes);
    echo "Rendered {$expectedPages}-page PAR summary: {$pdfPath}\n";
}
echo "Selected PAR grouping, acquisition prefixes, saved numbers, reprints, cross-table collisions, serials, totals, and invalid-date checks passed.\n";
