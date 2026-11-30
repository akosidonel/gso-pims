<?php
// Keep legacy TCPDF deprecation notices out of the PDF stream.
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
// Include database connection and TCPDF library
require_once __DIR__ . '/../database/databaseConnection.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';
require_once __DIR__ . '/../include/generate_par_ics_number.php';
require_once __DIR__ . '/../include/summarize_print_rows.php';

function generateParIcsNumberNewPurchase(mysqli $conn, string $category, string $acquisitionPeriod): string {
    $ym = $acquisitionPeriod;
    $cat = strtoupper(trim($category));
    $letter = (strpos($cat, 'ICS') !== false) ? 'I' : 'P';
    $prefix = $ym . '-' . $letter;
    $prefEsc = mysqli_real_escape_string($conn, $prefix);
    $max = 0;
    $sql = "SELECT MAX(CAST(SUBSTRING(par_ics_number, LENGTH('$prefEsc') + 1) AS UNSIGNED)) AS max_sfx FROM new_purchase WHERE par_ics_number LIKE CONCAT('$prefEsc','%')";
    $res = mysqli_query($conn, $sql);
    if ($res && mysqli_num_rows($res) === 1) {
        $row = mysqli_fetch_assoc($res);
        if ($row && $row['max_sfx'] !== null) { $max = (int)$row['max_sfx']; }
    }
    return $prefix . sprintf('%04d', ($max + 1));
}

function gso_fetch_new_condition_ics_rows(mysqli $conn, string $table, string $historyTable, array $refs, array $pars): array {
    $rows = [];
    if (count($refs) === 0) { return $rows; }

    $tableSafe = preg_replace('/[^A-Za-z0-9_]/', '', $table);
    $historySafe = preg_replace('/[^A-Za-z0-9_]/', '', $historyTable);
    if ($tableSafe === '' || $historySafe === '') { return $rows; }

    $placeholders = implode(',', array_fill(0, count($refs), '?'));
    $parsIn = count($pars) ? implode(',', array_fill(0, count($pars), '?')) : '';
    $sql = "SELECT
            np.id AS new_purchase_id,
            np.id AS source_id,
            '{$tableSafe}' AS source_table,
            '{$tableSafe}' AS fund,
            COALESCE(NULLIF(np.property_number, ''), h.par_number, CONCAT('NPID:', np.id)) AS par_number,
            h.reference_number,
            '' AS previous_user,
            '' AS previous_dept,
            h.emp_id AS new_user,
            COALESCE(d_code.department_code, d_id.department_code, '') AS new_dept,
            COALESCE(d_code.department_code, d_id.department_code, '') AS department_code,
            COALESCE(d_code.department_name, d_id.department_name, '') AS department_name,
            np.par_ics_number AS par_ics_number,
            np.model AS model,
            np.description AS description,
            np.unit AS unit,
            np.serial_number AS serial_number,
            np.serial_number_2 AS serial_number_2,
            np.account_code AS account_code,
            np.date_aquired AS date_aquired,
            np.unit_value AS unit_value,
            np.supplier AS supplier,
            np.purchase_order AS purchase_order,
            np.purchase_request AS purchase_request,
            np.obr_number AS obr_number,
            e.emp_name AS user,
            e.emp_id,
            UPPER(h.category) AS category,
            'NEW' AS source
        FROM {$historySafe} AS h
        JOIN {$tableSafe} AS np ON np.id = h.id
        LEFT JOIN department AS d_code ON d_code.department_code = h.dept_id
        LEFT JOIN department AS d_id ON d_id.dept_id = h.dept_id
        LEFT JOIN employee AS e ON e.emp_id = h.emp_id
        WHERE h.reference_number IN ($placeholders)
          AND REPLACE(UPPER(h.category), '.', '') = 'ICS'
          AND h.status = 1";
    if (count($pars) > 0) {
        $sql .= ' AND UPPER(COALESCE(NULLIF(np.property_number, \'\'), h.par_number, CONCAT(\'NPID:\', np.id))) IN (' . $parsIn . ')';
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) { return $rows; }
    $types = str_repeat('s', count($refs)) . str_repeat('s', count($pars));
    $params = array_merge($refs, array_map('strtoupper', $pars));
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) { $rows[] = $r; }
    $stmt->close();
    return $rows;
}

function gso_fetch_existing_condition_ics_rows(
    mysqli $conn,
    string $table,
    string $historyTable,
    string $historyPropertyColumn,
    string $tablePropertyColumn,
    string $historyDeptColumn,
    array $refs,
    array $pars
): array {
    $rows = [];
    if (count($refs) === 0) { return $rows; }

    $tableSafe = preg_replace('/[^A-Za-z0-9_]/', '', $table);
    $historySafe = preg_replace('/[^A-Za-z0-9_]/', '', $historyTable);
    $historyPropertySafe = preg_replace('/[^A-Za-z0-9_]/', '', $historyPropertyColumn);
    $tablePropertySafe = preg_replace('/[^A-Za-z0-9_]/', '', $tablePropertyColumn);
    $historyDeptSafe = preg_replace('/[^A-Za-z0-9_]/', '', $historyDeptColumn);
    if ($tableSafe === '' || $historySafe === '' || $historyPropertySafe === '' || $tablePropertySafe === '' || $historyDeptSafe === '') {
        return $rows;
    }

    $placeholders = implode(',', array_fill(0, count($refs), '?'));
    $parsIn = count($pars) ? implode(',', array_fill(0, count($pars), '?')) : '';
    $sql = "SELECT
            h.{$historyPropertySafe} AS par_number,
            '{$tableSafe}' AS fund,
            h.reference_number,
            '' AS previous_user,
            '' AS previous_dept,
            h.emp_id AS new_user,
            COALESCE(d_code.department_code, d_id.department_code, '') AS new_dept,
            COALESCE(d_code.department_code, d_id.department_code, '') AS department_code,
            COALESCE(d_code.department_name, d_id.department_name, '') AS department_name,
            t.par_ics_number AS par_ics_number,
            t.model AS model,
            t.description AS description,
            t.unit AS unit,
            t.serial_number AS serial_number,
            t.serial_number_2 AS serial_number_2,
            t.account_code AS account_code,
            t.date_aquired AS date_aquired,
            t.unit_value AS unit_value,
            t.supplier AS supplier,
            t.purchase_order AS purchase_order,
            t.purchase_request AS purchase_request,
            t.obr_number AS obr_number,
            e.emp_name AS user,
            e.emp_id,
            UPPER(h.category) AS category,
            'OLD' AS source
        FROM {$historySafe} AS h
        JOIN {$tableSafe} AS t ON t.{$tablePropertySafe} = h.{$historyPropertySafe}
        LEFT JOIN department AS d_code ON d_code.department_code = h.{$historyDeptSafe}
        LEFT JOIN department AS d_id ON d_id.dept_id = h.{$historyDeptSafe}
        LEFT JOIN employee AS e ON e.emp_id = h.emp_id
        WHERE h.reference_number IN ($placeholders)
          AND REPLACE(UPPER(h.category), '.', '') = 'ICS'
          AND h.status = 1";
    if (count($pars) > 0) {
        $sql .= " AND UPPER(h.{$historyPropertySafe}) IN ({$parsIn})";
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) { return $rows; }
    $types = str_repeat('s', count($refs)) . str_repeat('s', count($pars));
    $params = array_merge($refs, array_map('strtoupper', $pars));
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) { $rows[] = $r; }
    $stmt->close();
    return $rows;
}

function gso_ics_deduplicate_rows(array $rows): array {
    $deduped = [];
    $order = [];

    foreach ($rows as $row) {
        $key = implode('|', [
            strtoupper(trim((string)($row['reference_number'] ?? ''))),
            strtoupper(trim((string)($row['par_number'] ?? ''))),
            strtoupper(trim((string)($row['category'] ?? ''))),
            strtoupper(trim((string)($row['emp_id'] ?? ($row['new_user'] ?? $row['user'] ?? '')))),
            strtoupper(trim((string)($row['department_code'] ?? ($row['new_dept'] ?? $row['department_name'] ?? '')))),
        ]);

        if (!isset($deduped[$key])) {
            $deduped[$key] = $row;
            $order[] = $key;
            continue;
        }

        foreach ($row as $field => $value) {
            if (!isset($deduped[$key][$field]) || trim((string)$deduped[$key][$field]) === '') {
                $deduped[$key][$field] = $value;
            }
        }
    }

    $result = [];
    foreach ($order as $key) {
        $result[] = $deduped[$key];
    }

    return $result;
}

// Validate and sanitize input
$ref_num = isset($_GET['reference_number']) ? trim($_GET['reference_number']) : '';
$refs_csv = isset($_GET['refs']) ? trim($_GET['refs']) : '';
$parsRaw  = isset($_GET['pars']) ? trim($_GET['pars']) : '';
$parFilter = isset($_GET['par']) ? trim($_GET['par']) : '';
// Build pars array: prefer ?pars= (multi), fall back to ?par= (single)
$pars = $parsRaw !== ''
    ? array_values(array_filter(array_map('trim', explode(',', $parsRaw))))
    : ($parFilter !== '' ? [$parFilter] : []);
$parsIn = count($pars) ? implode(',', array_fill(0, count($pars), '?')) : '';
$rows = [];
if (isset($inventorySelectionRows)) {
    $rows = $inventorySelectionRows;
} elseif (isset($_GET['inventory_par'])) {
    if (!defined('GSO_AUTH_LIB_ONLY')) {
        define('GSO_AUTH_LIB_ONLY', true);
    }
    require_once __DIR__ . '/../auth/auth.php';
    require_once __DIR__ . '/../include/general_fund_inventory_print.php';
    $inventoryFund = strtoupper(trim((string)($_GET['inventory_fund'] ?? 'GF')));
    if (!in_array($inventoryFund, ['GF', 'SEF'], true)) {
        exit('Unknown inventory fund.');
    }
    $inventoryRow = gso_fetch_inventory_print_row($conn, trim((string)$_GET['inventory_par']), $inventoryFund);
    $rows = ($inventoryRow && $inventoryRow['category'] === 'ICS') ? [$inventoryRow] : [];
} elseif ($refs_csv !== '') {
    $refs = array_filter(array_map('trim', explode(',', $refs_csv)));
    if (count($refs) > 0) {
        $placeholders = implode(',', array_fill(0, count($refs), '?'));
        // NEW purchases
        $sqlNew = "SELECT
            np.id AS new_purchase_id,
            np.fund AS fund,
                COALESCE(NULLIF(np.property_number, ''), h.par_number, CONCAT('NPID:', np.id)) AS par_number,
                h.reference_number,
                '' AS previous_user,
                '' AS previous_dept,
                h.emp_id AS new_user,
                d.department_code AS new_dept,
                d.department_code,
                d.department_name,
                np.par_ics_number AS par_ics_number,
                np.model AS model,
                np.description AS description,
                np.unit AS unit,
                np.serial_number AS serial_number,
                np.serial_number_2 AS serial_number_2,
                np.account_code AS account_code,
                np.date_aquired AS date_aquired,
                np.unit_value AS unit_value,
                np.supplier AS supplier,
                np.purchase_order AS purchase_order,
                np.purchase_request AS purchase_request,
                np.obr_number AS obr_number,
                e.emp_name AS user,
                e.emp_id,
                UPPER(h.category) AS category,
                'NEW' AS source
            FROM (
                SELECT DISTINCT emp_id, dept_id, par_number, reference_number, status, category, created_at
                FROM new_purchase_history
                WHERE reference_number IN ($placeholders) AND status = 1
            ) AS h
            JOIN new_purchase AS np ON np.id = IF(
                UPPER(COALESCE(h.par_number, '')) LIKE 'NPID:%',
                CAST(SUBSTRING(h.par_number, 6) AS UNSIGNED),
                (SELECT np2.id FROM new_purchase AS np2
                 WHERE np2.property_number = h.par_number
                 ORDER BY (COALESCE(np2.unit_value, 0) > 0) DESC, np2.id ASC LIMIT 1)
            )
            LEFT JOIN department AS d ON d.dept_id = h.dept_id
            LEFT JOIN employee AS e ON e.emp_id = h.emp_id
            WHERE REPLACE(UPPER(h.category), '.', '') = 'ICS'
              AND h.status = 1";
        if (count($pars) > 0) { $sqlNew .= ' AND UPPER(np.property_number) IN (' . $parsIn . ')'; }
        $stmtNew = $conn->prepare($sqlNew);
        if ($stmtNew) {
            $types = str_repeat('s', count($refs)) . str_repeat('s', count($pars));
            $params = array_merge($refs, $pars);
            $stmtNew->bind_param($types, ...$params);
            $stmtNew->execute();
            $resNew = $stmtNew->get_result();
            while ($r = $resNew->fetch_assoc()) { $rows[] = $r; }
            $stmtNew->close();
        }
        foreach ([
            ['table' => 'trust_fund', 'history' => 'trust_fund_history'],
            ['table' => 'donation', 'history' => 'donation_history'],
        ] as $fundSource) {
            $rows = array_merge($rows, gso_fetch_new_condition_ics_rows($conn, $fundSource['table'], $fundSource['history'], $refs, $pars));
        }
        foreach ([
            ['table' => 'par_gen_fund', 'history' => 'general_fund_property_history', 'history_property' => 'par_number', 'table_property' => 'par_number', 'history_dept' => 'dept_id'],
            ['table' => 'property_sef', 'history' => 'sef_property_history', 'history_property' => 'property_number', 'table_property' => 'property_number', 'history_dept' => 'sch_id'],
        ] as $existingSource) {
            $rows = array_merge(
                $rows,
                gso_fetch_existing_condition_ics_rows(
                    $conn,
                    $existingSource['table'],
                    $existingSource['history'],
                    $existingSource['history_property'],
                    $existingSource['table_property'],
                    $existingSource['history_dept'],
                    $refs,
                    $pars
                )
            );
        }

        // Legacy (existing inventory)
        $sqlOld = "SELECT 
                i.par_number, i.reference_number, i.previous_user, i.previous_dept, i.new_user, i.new_dept,
                d.department_code, d.department_name,
                CASE
                    WHEN EXISTS (
                        SELECT 1 FROM sef_property_history AS sh
                        WHERE sh.property_number = i.par_number AND sh.reference_number = i.reference_number
                    ) THEN 'property_sef'
                    WHEN EXISTS (
                        SELECT 1 FROM general_fund_property_history AS gh
                        WHERE gh.par_number = i.par_number AND gh.reference_number = i.reference_number
                    ) THEN 'par_gen_fund'
                    WHEN pg.par_number IS NULL AND ps.property_number IS NOT NULL THEN 'property_sef'
                    ELSE 'par_gen_fund'
                END AS fund,
                COALESCE(pg.par_ics_number, ps.par_ics_number) AS par_ics_number,
                COALESCE(pg.model, ps.model) AS model,
                COALESCE(pg.description, ps.description) AS description,
                COALESCE(pg.unit, ps.unit) AS unit,
                COALESCE(pg.serial_number, ps.serial_number) AS serial_number,
                COALESCE(pg.serial_number_2, ps.serial_number_2) AS serial_number_2,
                COALESCE(pg.account_code, ps.account_code) AS account_code,
                COALESCE(pg.date_aquired, ps.date_aquired) AS date_aquired,
                COALESCE(pg.unit_value, ps.unit_value) AS unit_value,
                COALESCE(pg.supplier, ps.supplier) AS supplier,
                COALESCE(pg.purchase_order, ps.purchase_order) AS purchase_order,
                COALESCE(pg.purchase_request, ps.purchase_request) AS purchase_request,
                COALESCE(pg.obr_number, ps.obr_number) AS obr_number,
                e.emp_name as user, e.emp_id,
                UPPER(COALESCE(pg.category, ps.category)) AS category,
                'OLD' AS source
            FROM items_user_history AS i
            LEFT JOIN par_gen_fund AS pg ON i.par_number = pg.par_number
            LEFT JOIN property_sef AS ps ON i.par_number = ps.property_number
            LEFT JOIN department AS d ON i.new_dept = d.department_code
            LEFT JOIN employee as e ON i.new_user = e.emp_id
            WHERE i.reference_number IN ($placeholders) AND REPLACE(UPPER(COALESCE(pg.category, ps.category)), '.', '') = 'ICS'";
        if (count($pars) > 0) { $sqlOld .= ' AND i.par_number IN (' . $parsIn . ')'; }
        $stmtOld = $conn->prepare($sqlOld);
        if ($stmtOld) {
            $types = str_repeat('s', count($refs)) . str_repeat('s', count($pars));
            $params = array_merge($refs, $pars);
            $stmtOld->bind_param($types, ...$params);
            $stmtOld->execute();
            $resOld = $stmtOld->get_result();
            while ($r = $resOld->fetch_assoc()) { $rows[] = $r; }
            $stmtOld->close();
        }
    }
} elseif ($ref_num !== '') {
    // Use prepared statement for security
    // NEW purchases
    $sqlNew = "SELECT
            np.id AS new_purchase_id,
            np.fund AS fund,
            COALESCE(NULLIF(np.property_number, ''), h.par_number, CONCAT('NPID:', np.id)) AS par_number,
            h.reference_number,
            '' AS previous_user,
            '' AS previous_dept,
            h.emp_id AS new_user,
            d.department_code AS new_dept,
            d.department_code, d.department_name,
            np.par_ics_number AS par_ics_number,
            np.model AS model,
            np.description AS description,
            np.unit AS unit,
            np.serial_number AS serial_number,
            np.serial_number_2 AS serial_number_2,
            np.account_code AS account_code,
            np.date_aquired AS date_aquired,
            np.unit_value AS unit_value,
            np.supplier AS supplier,
            np.purchase_order AS purchase_order,
            np.purchase_request AS purchase_request,
            np.obr_number AS obr_number,
            e.emp_name AS user, e.emp_id,
            UPPER(h.category) AS category,
            'NEW' AS source
        FROM (
            SELECT DISTINCT emp_id, dept_id, par_number, reference_number, status, category, created_at
            FROM new_purchase_history
            WHERE reference_number = ? AND status = 1
        ) AS h
        JOIN new_purchase AS np ON np.id = IF(
            UPPER(COALESCE(h.par_number, '')) LIKE 'NPID:%',
            CAST(SUBSTRING(h.par_number, 6) AS UNSIGNED),
            (SELECT np2.id FROM new_purchase AS np2
             WHERE np2.property_number = h.par_number
             ORDER BY (COALESCE(np2.unit_value, 0) > 0) DESC, np2.id ASC LIMIT 1)
        )
        LEFT JOIN department AS d ON d.dept_id = h.dept_id
        LEFT JOIN employee as e ON e.emp_id = h.emp_id
        WHERE REPLACE(UPPER(h.category), '.', '') = 'ICS'
          AND h.status = 1";
    if (count($pars) > 0) { $sqlNew .= ' AND UPPER(np.property_number) IN (' . $parsIn . ')'; }
    $stmtNew = $conn->prepare($sqlNew);
    if ($stmtNew) {
        $stmtNew->bind_param('s' . str_repeat('s', count($pars)), $ref_num, ...$pars);
        $stmtNew->execute();
        $resNew = $stmtNew->get_result();
        while ($r = $resNew->fetch_assoc()) { $rows[] = $r; }
        $stmtNew->close();
    }
    foreach ([
        ['table' => 'trust_fund', 'history' => 'trust_fund_history'],
        ['table' => 'donation', 'history' => 'donation_history'],
    ] as $fundSource) {
        $rows = array_merge($rows, gso_fetch_new_condition_ics_rows($conn, $fundSource['table'], $fundSource['history'], [$ref_num], $pars));
    }
    foreach ([
        ['table' => 'par_gen_fund', 'history' => 'general_fund_property_history', 'history_property' => 'par_number', 'table_property' => 'par_number', 'history_dept' => 'dept_id'],
        ['table' => 'property_sef', 'history' => 'sef_property_history', 'history_property' => 'property_number', 'table_property' => 'property_number', 'history_dept' => 'sch_id'],
    ] as $existingSource) {
        $rows = array_merge(
            $rows,
            gso_fetch_existing_condition_ics_rows(
                $conn,
                $existingSource['table'],
                $existingSource['history'],
                $existingSource['history_property'],
                $existingSource['table_property'],
                $existingSource['history_dept'],
                [$ref_num],
                $pars
            )
        );
    }

    // Legacy (existing inventory)
    $sqlOld = "SELECT 
            i.par_number, i.reference_number, i.previous_user, i.previous_dept, i.new_user, i.new_dept,
            d.department_code, d.department_name,
            CASE
                WHEN EXISTS (
                    SELECT 1 FROM sef_property_history AS sh
                    WHERE sh.property_number = i.par_number AND sh.reference_number = i.reference_number
                ) THEN 'property_sef'
                WHEN EXISTS (
                    SELECT 1 FROM general_fund_property_history AS gh
                    WHERE gh.par_number = i.par_number AND gh.reference_number = i.reference_number
                ) THEN 'par_gen_fund'
                WHEN pg.par_number IS NULL AND ps.property_number IS NOT NULL THEN 'property_sef'
                ELSE 'par_gen_fund'
            END AS fund,
            COALESCE(pg.par_ics_number, ps.par_ics_number) AS par_ics_number,
            COALESCE(pg.model, ps.model) AS model,
            COALESCE(pg.description, ps.description) AS description,
            COALESCE(pg.unit, ps.unit) AS unit,
            COALESCE(pg.serial_number, ps.serial_number) AS serial_number,
            COALESCE(pg.serial_number_2, ps.serial_number_2) AS serial_number_2,
            COALESCE(pg.account_code, ps.account_code) AS account_code,
            COALESCE(pg.date_aquired, ps.date_aquired) AS date_aquired,
            COALESCE(pg.unit_value, ps.unit_value) AS unit_value,
            COALESCE(pg.supplier, ps.supplier) AS supplier,
            COALESCE(pg.purchase_order, ps.purchase_order) AS purchase_order,
            COALESCE(pg.purchase_request, ps.purchase_request) AS purchase_request,
            COALESCE(pg.obr_number, ps.obr_number) AS obr_number,
            e.emp_name as user, e.emp_id,
            UPPER(COALESCE(pg.category, ps.category)) AS category,
            'OLD' AS source
        FROM items_user_history AS i
        LEFT JOIN par_gen_fund AS pg ON i.par_number = pg.par_number
        LEFT JOIN property_sef AS ps ON i.par_number = ps.property_number
        LEFT JOIN department AS d ON i.new_dept = d.department_code
        LEFT JOIN employee as e ON i.new_user = e.emp_id
    WHERE i.reference_number = ? AND REPLACE(UPPER(COALESCE(pg.category, ps.category)), '.', '') = 'ICS'";
    if (count($pars) > 0) { $sqlOld .= ' AND i.par_number IN (' . $parsIn . ')'; }
    $stmtOld = $conn->prepare($sqlOld);
    if ($stmtOld) {
        $stmtOld->bind_param('s' . str_repeat('s', count($pars)), $ref_num, ...$pars);
        $stmtOld->execute();
        $resOld = $stmtOld->get_result();
        while ($r = $resOld->fetch_assoc()) { $rows[] = $r; }
        $stmtOld->close();
    }
}

$rows = gso_ics_deduplicate_rows($rows);
foreach ($rows as &$row) {
    $row['fund_cluster'] = gso_ics_fund_cluster($row['fund'] ?? '');
}
unset($row);

function gso_ics_fund_cluster(string $fund): string {
    switch (strtoupper(trim($fund))) {
        case 'PROPERTY_SEF':
        case 'SEF':
        case 'SF':
        case 'SPECIAL EDUCATION FUND':
            return 'Special Education Fund';
        case 'TRUST_FUND':
        case 'TRUST FUND':
            return 'Trust Fund';
        case 'DONATION':
            return 'Donation';
        default:
            return 'General Fund';
    }
}

// Repair active transfers by reference so partial reprints keep the full group's number.
$transferSummaryRows = [];
if ($rows && !isset($inventorySelectionRows) && !isset($_GET['inventory_par'])) {
    require_once __DIR__ . '/../config/session_bootstrap.php';
    gso_start_secure_session();
    if (PHP_SAPI === 'cli' || !empty($_SESSION['alogin'])) {
        if (!defined('GSO_AUTH_LIB_ONLY')) {
            define('GSO_AUTH_LIB_ONLY', true);
        }
        require_once __DIR__ . '/../auth/auth.php';
        require_once __DIR__ . '/../include/transfer_form_numbers.php';
        $propertiesByReference = [];
        foreach ($rows as $row) {
            if (($row['source'] ?? '') === 'OLD' && !empty($row['reference_number'])) {
                $propertiesByReference[$row['reference_number']][] = $row['par_number'];
            }
        }
        try {
            foreach ($propertiesByReference as $reference => $properties) {
                $prepared = gso_transfer_rows_for_print($conn, $reference, 'ICS', $properties);
                foreach ($prepared as $property => $row) {
                    $row['fund_cluster'] = gso_ics_fund_cluster($row['inventory_table']);
                    $transferSummaryRows[$reference][$property] = $row;
                }
            }
        } catch (Throwable $error) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Unable to prepare the transfer ICS: ' . $error->getMessage());
        }
    }
}
$preparedTransfers = [];
foreach ($transferSummaryRows as $prepared) {
    array_push($preparedTransfers, ...array_values($prepared));
}
$rows = array_filter($rows, static fn(array $row): bool =>
    ($row['source'] ?? '') !== 'OLD'
    || !isset($transferSummaryRows[$row['reference_number'] ?? ''][$row['par_number']]));

// Ensure each row has a par_ics_number; if missing, generate and persist
if (count($rows) > 0) {
    foreach ($rows as $idx => $r) {
        if (!isset($r['par_ics_number']) || trim($r['par_ics_number']) === '') {
            $source = isset($r['source']) ? strtoupper(trim((string)$r['source'])) : 'OLD';
            $acquisitionPeriod = gso_par_ics_acquisition_period($r['date_aquired'] ?? null);
            if ($acquisitionPeriod === null) {
                continue;
            }
            $newParIcs = ($source === 'NEW')
                ? generateParIcsNumberNewPurchase($conn, 'ICS', $acquisitionPeriod)
                : generateParIcsNumber($conn, 'ICS', $acquisitionPeriod);
            if ($source === 'NEW') {
                $newPurchaseId = (int)($r['new_purchase_id'] ?? 0);
                $sourceTable = preg_replace('/[^A-Za-z0-9_]/', '', (string)($r['source_table'] ?? 'new_purchase'));
                if ($newPurchaseId > 0 && $sourceTable !== '' && ($stmtU = $conn->prepare("UPDATE {$sourceTable} SET par_ics_number=? WHERE id=? AND COALESCE(TRIM(par_ics_number), '') = ''"))) {
                    $stmtU->bind_param('si', $newParIcs, $newPurchaseId);
                    $stmtU->execute();
                    $stmtU->close();
                }
            } else {
                $table = $r['inventory_table'] ?? $r['fund'] ?? '';
                $isSef = $table === 'property_sef';
                $table = $isSef ? 'property_sef' : 'par_gen_fund';
                $propertyColumn = $isSef ? 'property_number' : 'par_number';
                $stmtU = $conn->prepare("UPDATE {$table} SET par_ics_number=? WHERE {$propertyColumn}=? AND COALESCE(TRIM(par_ics_number), '') = ''");
                $stmtU->bind_param('ss', $newParIcs, $r['par_number']);
                $stmtU->execute();
                if ($stmtU->affected_rows === 0) {
                    $stored = $conn->prepare("SELECT par_ics_number FROM {$table} WHERE {$propertyColumn}=? LIMIT 1");
                    $stored->bind_param('s', $r['par_number']);
                    $stored->execute();
                    $newParIcs = (string)($stored->get_result()->fetch_assoc()['par_ics_number'] ?? '');
                    $stored->close();
                }
                $stmtU->close();
            }
            $rows[$idx]['par_ics_number'] = $newParIcs;
        }
    }
}

// Set to A4 size (210mm x 297mm)
$pdf = new TCPDF('P', 'mm', 'A4');
$pdf->setPrintHeader(false);
$pdf->SetMargins(10, 10, 10);

// When "add multiple enduser" was used, a single reference number can contain
// items assigned to different employees. Group print output by end user (and department)
// so each end user's slips are printed together.
if (is_array($rows) && count($rows) > 1) {
    $users = [];
    foreach ($rows as $r) {
        $u = strtoupper(trim((string)($r['user'] ?? '')));
        if ($u !== '') { $users[$u] = true; }
    }
    if (count($users) > 1) {
        usort($rows, function ($a, $b) {
            $ua = strtoupper(trim((string)($a['user'] ?? '')));
            $ub = strtoupper(trim((string)($b['user'] ?? '')));
            if ($ua !== $ub) { return strcmp($ua, $ub); }

            $da = strtoupper(trim((string)($a['department_name'] ?? '')));
            $db = strtoupper(trim((string)($b['department_name'] ?? '')));
            if ($da !== $db) { return strcmp($da, $db); }

            $pa = strtoupper(trim((string)($a['par_number'] ?? '')));
            $pb = strtoupper(trim((string)($b['par_number'] ?? '')));
            return strcmp($pa, $pb);
        });
    }
}

function gso_ics_distinct_values(array $rows, string $field): array {
    $values = [];
    $seen = [];
    foreach ($rows as $row) {
        $value = trim((string)($row[$field] ?? ''));
        if ($value === '') { continue; }
        $key = strtoupper($value);
        if (isset($seen[$key])) { continue; }
        $seen[$key] = true;
        $values[] = $value;
    }
    return $values;
}

function gso_ics_join_distinct(array $rows, string $field): string {
    return implode('/', gso_ics_distinct_values($rows, $field));
}

function gso_ics_footer_details(array $rows): array {
    $details = [];
    $previousUsers = gso_ics_join_distinct($rows, 'previous_user');
    $previousDepts = gso_ics_join_distinct($rows, 'previous_dept');

    if ($previousUsers !== '') {
        $details[] = ['label' => '', 'value' => 'This will cancel previous I.C.S issued to ' . $previousUsers, 'full_width' => true];
        if ($previousDepts !== '') {
            $details[] = ['label' => '', 'value' => 'of ' . $previousDepts, 'full_width' => true];
        }
    }

    $details[] = ['label' => 'Supplier: ', 'value' => gso_ics_join_distinct($rows, 'supplier')];
    $details[] = ['label' => 'Purchase Request: ', 'value' => gso_ics_join_distinct($rows, 'purchase_request')];
    $details[] = ['label' => 'Purchase Order: ', 'value' => gso_ics_join_distinct($rows, 'purchase_order')];
    $details[] = ['label' => 'OBR: ', 'value' => gso_ics_join_distinct($rows, 'obr_number')];
    $details[] = ['label' => 'Account Code: ', 'value' => gso_ics_join_distinct($rows, 'account_code')];

    return $details;
}

function gso_ics_render_footer_details(TCPDF $pdf, array $details): void {
    foreach ($details as $index => $detail) {
        $label = (string)($detail['label'] ?? '');
        $value = (string)($detail['value'] ?? '');
        $isFullWidth = !empty($detail['full_width']);
        $leftBorder = ($index === 0) ? 'TL' : 'L';
        $rightBorder = ($index === 0) ? 'TR' : 'R';
        $fullWidthBorder = ($index === 0) ? 'TLR' : 'LR';

        if ($isFullWidth) {
            $pdf->SetFont('dejavusans', 'B', 10);
            $pdf->Cell(0, 6, $value, $fullWidthBorder, 1, 'L');
            continue;
        }

        $pdf->SetFont('dejavusans', '', 10);
        $pdf->Cell(40, 6, $label, $leftBorder, 0, 'L');
        $pdf->SetFont('dejavusans', 'B', 10);
        $pdf->Cell(0, 6, $value, $rightBorder, 1, 'L');
    }

    $pdf->SetFont('dejavusans', '', 10);
    $pdf->Cell(0, 1, '', 'LR', 1, 'L');
}

function gso_ics_collapse_numbers(array $numbers): string {
    $numbers = array_values(array_filter(array_map(function ($value) {
        return trim((string)$value);
    }, $numbers), function ($value) {
        return $value !== '';
    }));
    if (count($numbers) === 0) { return ''; }

    $seen = [];
    $deduped = [];
    foreach ($numbers as $number) {
        $key = strtoupper($number);
        if (isset($seen[$key])) { continue; }
        $seen[$key] = true;
        $deduped[] = $number;
    }

    $groups = [];
    $unparsed = [];
    foreach ($deduped as $number) {
        if (!preg_match('/^(.+?)(\d+)$/', $number, $matches)) {
            $unparsed[] = $number;
            continue;
        }
        $prefix = $matches[1];
        $suffix = $matches[2];
        $width = strlen($suffix);
        $groupKey = strtoupper($prefix) . '|' . $width;
        if (!isset($groups[$groupKey])) {
            $groups[$groupKey] = ['prefix' => $prefix, 'width' => $width, 'numbers' => []];
        }
        $groups[$groupKey]['numbers'][(int)$suffix] = true;
    }

    $parts = $unparsed;
    foreach ($groups as $group) {
        $serials = array_keys($group['numbers']);
        sort($serials, SORT_NUMERIC);
        if (count($serials) === 0) { continue; }
        $format = function (int $serial) use ($group): string {
            return $group['prefix'] . str_pad((string)$serial, (int)$group['width'], '0', STR_PAD_LEFT);
        };
        $start = $serials[0];
        $prev = $serials[0];
        for ($i = 1; $i < count($serials); $i++) {
            $current = $serials[$i];
            if ($current === $prev + 1) {
                $prev = $current;
                continue;
            }
            $parts[] = ($start === $prev) ? $format($start) : $format($start) . ' to ' . $format($prev);
            $start = $current;
            $prev = $current;
        }
        $parts[] = ($start === $prev) ? $format($start) : $format($start) . ' to ' . $format($prev);
    }

    return implode('/', $parts);
}

function gso_ics_unit_label(array $row): string {
    $qty = (int)($row['qty'] ?? 1);
    if ($qty < 1) { $qty = 1; }
    $unit = strtoupper(trim((string)($row['unit'] ?? '')));
    if ($unit === '') { $unit = 'UNIT'; }

    $singularUnits = [
        'PCS' => 'PC',
        'PIECE' => 'PC',
        'PIECES' => 'PC',
        'UNITS' => 'UNIT',
        'PAIRS' => 'PAIR',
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
    if (isset($singularUnits[$unit])) { $unit = $singularUnits[$unit]; }

    if ($qty <= 1) { return $unit; }

    $pluralUnits = [
        'PC' => 'PCS',
        'UNIT' => 'UNITS',
        'PAIR' => 'PAIRS',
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

function gso_ics_is_new_condition(array $row): bool {
    $source = strtoupper(trim((string)($row['source'] ?? '')));
    $condition = strtoupper(trim((string)($row['condition'] ?? $row['unit_condition'] ?? '')));
    return $source === 'NEW' || $condition === 'NEW';
}

function gso_ics_description(array $row): string {
    $qty = (int)($row['qty'] ?? 1);
    if ($qty < 1) { $qty = 1; }
    $model = gso_ics_is_new_condition($row) ? '' : trim((string)($row['model'] ?? ''));
    $base = trim($model . ' ' . trim((string)($row['description'] ?? '')));
    
    // Handle serial numbers - check if we have an array of serial numbers (from grouping)
    $serialsArray = $row['serial_numbers'] ?? [];
    if (!is_array($serialsArray)) {
        $serialsArray = [trim((string)($row['serial_number'] ?? ''))];
    }
    
    // Filter out empty serial numbers
    $serialsArray = array_filter(array_map('trim', $serialsArray), function ($s) {
        return $s !== '';
    });
    
    if (empty($serialsArray)) {
        return $base;
    }
    
    // Format serial numbers
    $serialDisplay = '';
    if (count($serialsArray) === 1) {
        $serialDisplay = "SN: " . reset($serialsArray);
    } else {
        $serialDisplay = "SNs: " . implode(', ', $serialsArray);
    }
    
    return $base . "\n" . $serialDisplay;
}

function gso_ics_row_height($pdf, array $row, array $colWidths): float {
    $pdf->SetFont('dejavusans', 'B', 7.5);
    $descriptionLines = (int)$pdf->getNumLines(gso_ics_description($row), $colWidths[4]);
    $lineCount = max(1, $descriptionLines);
    return max(9.5, ($lineCount * 4.0) + 2.8);
}

function gso_ics_split_text_by_lines($pdf, string $text, float $widthMm, int $maxLines): array {
    $words = preg_split('/\s+/', trim($text));
    $words = array_values(array_filter($words ?: [], function ($word) {
        return $word !== '';
    }));
    if (count($words) === 0) { return ['', '']; }

    $current = [];
    foreach ($words as $word) {
        $candidate = trim(implode(' ', array_merge($current, [$word])));
        $lineCount = (int)$pdf->getNumLines($candidate, $widthMm);
        if ($lineCount <= $maxLines || count($current) === 0) {
            $current[] = $word;
            continue;
        }
        break;
    }

    return [
        implode(' ', $current),
        implode(' ', array_slice($words, count($current)))
    ];
}

function gso_ics_split_row_for_body($pdf, array $row, array $colWidths, float $availableHeight): array {
    $maxLines = max(1, (int)floor(($availableHeight - 2.8) / 4.0));
    $description = trim((string)($row['description'] ?? ''));
    if ($description === '' || gso_ics_row_height($pdf, $row, $colWidths) <= $availableHeight) {
        return [$row];
    }

    $parts = [];
    $remaining = $description;
    $isFirst = true;
    while ($remaining !== '') {
        [$first, $rest] = gso_ics_split_text_by_lines($pdf, $remaining, $colWidths[4], $maxLines);
        if ($first === '') {
            $first = $remaining;
            $rest = '';
        }

        $part = $row;
        $part['description'] = $first;
        if (!$isFirst) {
            $part['is_continuation'] = true;
        }
        $parts[] = $part;

        $remaining = trim($rest);
        $isFirst = false;
    }

    return $parts;
}

function gso_ics_new_batches($pdf, array $rows, array $colWidths, float $availableHeight): array {
    $batches = [];
    $current = [];
    $currentHeight = 0.0;
    foreach ($rows as $row) {
        $splitRows = gso_ics_split_row_for_body($pdf, $row, $colWidths, $availableHeight);
        foreach ($splitRows as $splitRow) {
            $rowHeight = min(gso_ics_row_height($pdf, $splitRow, $colWidths), $availableHeight);
            $wouldOverflowHeight = count($current) > 0 && (($currentHeight + $rowHeight) > $availableHeight);
            $wouldOverflowCount = count($current) >= 10;
            if ($wouldOverflowHeight || $wouldOverflowCount) {
                $batches[] = $current;
                $current = [];
                $currentHeight = 0.0;
            }
            $current[] = $splitRow;
            $currentHeight += $rowHeight;
        }
    }
    if (count($current) > 0) { $batches[] = $current; }
    return $batches;
}

function gso_ics_render_office_row($pdf, string $leftOffice, string $rightOffice): void {
    $cellWidth = 95;
    $cellHeight = 12;
    $lineHeight = 4.4;
    $padding = 2.5;
    $minFontSize = 6.5;
    $baseFontSize = 10;
    $officeValues = [$leftOffice, $rightOffice];
    $fontSize = $baseFontSize;

    while ($fontSize > $minFontSize) {
        $pdf->SetFont('dejavusans', 'B', $fontSize);
        $fits = true;
        foreach ($officeValues as $officeValue) {
            $lineCount = (int)$pdf->getNumLines($officeValue, $cellWidth - ($padding * 2));
            if ($lineCount > 2) {
                $fits = false;
                break;
            }
        }
        if ($fits) {
            break;
        }
        $fontSize -= 0.5;
    }

    $startX = $pdf->GetX();
    $startY = $pdf->GetY();
    $pdf->SetFont('dejavusans', 'B', $fontSize);
    $pdf->MultiCell($cellWidth, $cellHeight, $leftOffice, 1, 'C', false, 0, $startX, $startY, true, 0, false, true, $cellHeight, 'M', true);
    $pdf->MultiCell($cellWidth, $cellHeight, $rightOffice, 1, 'C', false, 1, $startX + $cellWidth, $startY, true, 0, false, true, $cellHeight, 'M', true);
    $pdf->SetFont('dejavusans', '', 10);
}

function gso_ics_render_supply_note(TCPDF $pdf): void {
    $noteY = $pdf->GetY() + 0.5;
    $autoPageBreak = $pdf->getAutoPageBreak();
    $breakMargin = method_exists($pdf, 'getBreakMargin') ? $pdf->getBreakMargin() : 0;

    $pdf->SetAutoPageBreak(false, 0);
    $pdf->SetY($noteY);
    $pdf->SetFont('dejavusans', 'I', 9);
    $pdf->Cell(0, 3, 'For Use of Supply and/or Property Division/Unit', 0, 1, 'L');
    $pdf->SetAutoPageBreak($autoPageBreak, $breakMargin);
}

function render_ics_new_items_page($pdf, array $rows, float $bodyHeight = 95.0) {
    if (count($rows) === 0) { return; }
    $pdf->AddPage();
    $pdf->SetFont('dejavusans', 'I', 10);
    $pdf->SetY(8);
    $pdf->Cell(0, 5, 'Appendix 59', 0, 1, 'R');
    $logoPath = '../admin/logo.jpg';
    if (file_exists($logoPath)) {
        $logoWidth = 24; $logoHeight = 24; $pageWidth = 210; $margin = 10;
        $usableWidth = $pageWidth - 2 * $margin;
        $centerX = $margin + ($usableWidth - $logoWidth) / 2;
        $currentY = $pdf->GetY();
        $logoY = max(8, $currentY - 2);
        $pdf->Image($logoPath, $centerX, $logoY, $logoWidth, $logoHeight, '', '', '', false, 300, '', false, false, 0);
        $pdf->SetY($logoY + $logoHeight + 5);
    } else {
        $pdf->Ln(20);
    }

    $pdf->SetFont('dejavusans', 'B', 14);
    $pdf->Ln(-4);
    $pdf->Cell(0, 8, 'INVENTORY CUSTODIAN SLIP', 0, 1, 'C');
    $pdf->Ln(2);

    $icsNo = gso_ics_collapse_numbers(gso_ics_distinct_values($rows, 'par_ics_number'));
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->Cell(35, 7, 'LGU:', 0, 0, 'L');
    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->Cell(60, 7, 'Parañaque City', 0, 0, 'L');
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->Cell(20, 7, '', 0, 0);
    $pdf->Cell(20, 7, 'ICS No :', 0, 0, 'R');
    $pdf->SetFont('dejavusans', 'B', 9);
    $pdf->Cell(0, 7, $icsNo, 'B', 1, 'L');
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->Cell(35, 7, 'Fund Cluster :', 0, 0, 'L');
    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->Cell(0, 7, $rows[0]['fund_cluster'], 0, 1, 'L');
    $pdf->Ln(2);

    $pdf->SetFont('dejavusans', '', 10);
    $colWidths = [11, 11, 22, 22, 78, 26, 20];
    $startX = $pdf->GetX();
    $startY = $pdf->GetY();
    $pdf->SetXY($startX, $startY);
    $pdf->Cell($colWidths[0], 14, 'Qty', 1, 0, 'C');
    $pdf->Cell($colWidths[1], 14, 'Unit', 1, 0, 'C');
    $pdf->Cell($colWidths[2] + $colWidths[3], 7, 'Amount', 1, 0, 'C');
    $pdf->Cell($colWidths[4], 14, 'Description', 1, 0, 'C');
    $pdf->MultiCell($colWidths[5], 14, "Inventory\nItem No.", 1, 'C', false, 0, '', '', true, 0, false, true, 14, 'M');
    $pdf->MultiCell($colWidths[6], 14, "Estimated\nUseful Life", 1, 'C', false, 1, '', '', true, 0, false, true, 14, 'M');
    $pdf->SetXY($startX + $colWidths[0] + $colWidths[1], $startY + 7);
    $pdf->Cell($colWidths[2], 7, 'Unit Cost', 1, 0, 'C');
    $pdf->Cell($colWidths[3], 7, 'Total Cost', 1, 0, 'C');

    $rowHeights = [];
    $usedBodyHeight = 0.0;
    foreach ($rows as $row) {
        $rowHeight = gso_ics_row_height($pdf, $row, $colWidths);
        $rowHeights[] = $rowHeight;
        $usedBodyHeight += $rowHeight;
    }

    $pdf->SetXY($startX, $startY + 14);
    $rowIndex = 0;
    foreach ($rows as $row) {
        $isContinuation = !empty($row['is_continuation']);
        $qty = (int)($row['qty'] ?? 1);
        if ($qty < 1) { $qty = 1; }
        $unitValue = (float)($row['unit_value'] ?? 0);
        $totalValue = (float)($row['total_value'] ?? ($unitValue * $qty));
        $rowHeight = $rowHeights[$rowIndex] ?? gso_ics_row_height($pdf, $row, $colWidths);
        $xRow = $pdf->GetX();
        $yRow = $pdf->GetY();
        $pdf->SetFont('dejavusans', 'B', 7.5);
        $pdf->MultiCell($colWidths[0], $rowHeight, $isContinuation ? '' : (string)$qty, 'LR', 'C', false, 0, $xRow, $yRow, true, 0, false, true, $rowHeight, 'T');
        $pdf->SetFont('dejavusans', 'B', 6);
        $pdf->MultiCell($colWidths[1], $rowHeight, $isContinuation ? '' : gso_ics_unit_label($row), 'LR', 'C', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
        $pdf->SetFont('dejavusans', 'B', 7.5);
        $pdf->MultiCell($colWidths[2], $rowHeight, $isContinuation ? '' : '₱ ' . number_format($unitValue, 2), 'LR', 'R', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
        $pdf->MultiCell($colWidths[3], $rowHeight, $isContinuation ? '' : '₱ ' . number_format($totalValue, 2), 'LR', 'R', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
        $pdf->MultiCell($colWidths[4], $rowHeight, gso_ics_description($row), 'LR', 'L', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
        $pdf->MultiCell($colWidths[5], $rowHeight, '', 'LR', 'C', false, 0, '', '', true, 0, false, true, $rowHeight, 'T', true);
        $pdf->MultiCell($colWidths[6], $rowHeight, '', 'LR', 'C', false, 1, '', '', true, 0, false, true, $rowHeight, 'T');
        $rowIndex++;
    }

    $remainingBodyHeight = max(0.0, $bodyHeight - $usedBodyHeight);
    if ($remainingBodyHeight > 0.01) {
        foreach ($colWidths as $columnIndex => $columnWidth) {
            $isLastColumn = ($columnIndex === (count($colWidths) - 1));
            $pdf->Cell($columnWidth, $remainingBodyHeight, '', 'LR', $isLastColumn ? 1 : 0, 'L');
        }
    }

    $pdf->SetFont('dejavusans', '', 10);
    gso_ics_render_footer_details($pdf, gso_ics_footer_details($rows));

    $firstRow = $rows[0];
    $pdf->SetFont('dejavusans', '', 10);
    $pdf->Cell(95, 8, 'Received from:', 'LRT', 0, 'L');
    $pdf->Cell(95, 8, 'Received by:', 'LRT', 1, 'L');
    $pdf->SetFont('dejavusans', 'B', 10);
    $pdf->Cell(95, 8, 'ATTY. ARVIN Q. TAPIA', 'LRB', 0, 'C');
    $pdf->Cell(95, 8, (string)($firstRow['user'] ?? ''), 'LRB', 1, 'C');
    $pdf->SetFont('dejavusans', '', 9);
    $pdf->Cell(95, 6, 'Signature Over Printed Name', 'LR', 0, 'C');
    $pdf->Cell(95, 6, 'Signature Over Printed Name', 'LR', 1, 'C');
    gso_ics_render_office_row(
        $pdf,
        'OIC-GENERAL SERVICES OFFICE',
        (string)($firstRow['department_name'] ?? '')
    );
    $pdf->SetFont('dejavusans', '', 10);
    $pdf->Cell(95, 6, 'Position/Office', 'LRT', 0, 'C');
    $pdf->Cell(95, 6, 'Position/Office', 'LRT', 1, 'C');
    $pdf->Cell(95, 8, '', 'LRB', 0, 'L');
    $pdf->Cell(95, 8, '', 'LRB', 1, 'L');
    $pdf->Cell(95, 8, 'Date', 1, 0, 'C');
    $pdf->Cell(95, 8, 'Date', 1, 1, 'C');

    gso_ics_render_supply_note($pdf);
}

// Helper to render a full single-page ICS for one item
function render_ics_page($pdf, $row, $ics_no) {
    // Appendix and logo
    $pdf->AddPage();
    $pdf->SetFont('dejavusans', 'I', 10);
    $pdf->SetY(8);
    $pdf->Cell(0, 5, 'Appendix 59', 0, 1, 'R');
    $logoPath = '../admin/logo.jpg';
    if (file_exists($logoPath)) {
        $logoWidth = 24; $logoHeight = 24; $pageWidth = 210; $margin = 10;
        $usableWidth = $pageWidth - 2 * $margin;
        $centerX = $margin + ($usableWidth - $logoWidth) / 2;
        $currentY = $pdf->GetY();
        $logoY = max(8, $currentY - 2);
        $pdf->Image($logoPath, $centerX, $logoY, $logoWidth, $logoHeight, '', '', '', false, 300, '', false, false, 0);
        $pdf->SetY($logoY + $logoHeight + 5);
    } else {
        $pdf->Ln(20);
    }

    // Title
    $pdf->SetFont('dejavusans', 'B', 14);
    $pdf->Ln(-4);
    $pdf->Cell(0, 8, 'INVENTORY CUSTODIAN SLIP', 0, 1, 'C');
    $pdf->Ln(2);

    // LGU and ICS No
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->Cell(35, 7, 'LGU:', 0, 0, 'L');
    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->Cell(60, 7, 'Parañaque City', 0, 0, 'L');
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->Cell(20, 7, '', 0, 0);
    $pdf->Cell(20, 7, 'ICS No :', 0, 0, 'R');
    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->Cell(0, 7, $ics_no, 'B', 1, 'L');
    $pdf->SetFont('dejavusans', '', 11);
    $pdf->Cell(35, 7, 'Fund Cluster :', 0, 0, 'L');
    $pdf->SetFont('dejavusans', 'B', 11);
    $pdf->Cell(0, 7, $row['fund_cluster'] ?? 'General Fund', 0, 1, 'L');
    $pdf->Ln(2);

    // Table header
    $pdf->SetFont('dejavusans', '', 10);
    $colWidths = [11, 11, 22, 22, 78, 26, 20];
    $startX = $pdf->GetX();
    $startY = $pdf->GetY();
    $pdf->SetXY($startX, $startY);
    $pdf->Cell($colWidths[0], 14, 'Qty', 1, 0, 'C');
    $pdf->Cell($colWidths[1], 14, 'Unit', 1, 0, 'C');
    $pdf->Cell($colWidths[2] + $colWidths[3], 7, 'Amount', 1, 0, 'C');
    $pdf->Cell($colWidths[4], 14, 'Description', 1, 0, 'C');
    $pdf->MultiCell($colWidths[5], 14, "Inventory\nItem No.", 1, 'C', false, 0, '', '', true, 0, false, true, 14, 'M');
    $pdf->MultiCell($colWidths[6], 14, "Estimated\nUseful Life", 1, 'C', false, 1, '', '', true, 0, false, true, 14, 'M');
    // Amount sub-columns
    $pdf->SetXY($startX + $colWidths[0] + $colWidths[1], $startY + 7);
    $pdf->Cell($colWidths[2], 7, 'Unit Cost', 1, 0, 'C');
    $pdf->Cell($colWidths[3], 7, 'Total Cost', 1, 0, 'C');

    // Single item row
    $pdf->SetXY($startX, $startY + 14);
    $qty = $row['qty'] ?? 1;
    $unit = gso_ics_unit_label($row);
    $unitValue = (float)($row['unit_value'] ?? 0);
    $totalValue = $row['total_value'] ?? $unitValue;
    $unit_cost = '₱ ' . number_format($unitValue, 2);
    $total_cost = '₱ ' . number_format($totalValue, 2);
    $parNums           = ($qty > 1) ? ($row['par_numbers'] ?? [$row['par_number']]) : [$row['par_number']];
    $inventory_item_no = collapsePropertyNumbers($parNums);
    $estimated_life = 'NULL';
    $rowHeight = 95;
    $pdf->SetFont('dejavusans', 'B', 7.5);
    $xRow = $pdf->GetX();
    $yRow = $pdf->GetY();
    $pdf->MultiCell($colWidths[0], $rowHeight, $qty, 'LR', 'C', false, 0, $xRow, $yRow, true, 0, false, true, $rowHeight, 'T');
    $pdf->SetFont('dejavusans', 'B', 6);
    $pdf->MultiCell($colWidths[1], $rowHeight, $unit, 'LR', 'C', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
    $pdf->SetFont('dejavusans', 'B', 7.5);
    $pdf->MultiCell($colWidths[2], $rowHeight, $unit_cost, 'LR', 'R', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
    $pdf->MultiCell($colWidths[3], $rowHeight, $total_cost, 'LR', 'R', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
    $pdf->MultiCell($colWidths[4], $rowHeight, gso_ics_description($row), 'LR', 'L', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
    $pdf->MultiCell($colWidths[5], $rowHeight, $inventory_item_no, 'LR', 'C', false, 0, '', '', true, 0, false, true, $rowHeight, 'T');
    $pdf->MultiCell($colWidths[6], $rowHeight, $estimated_life, 'LR', 'C', false, 1, '', '', true, 0, false, true, $rowHeight, 'T');
    $pdf->SetFont('dejavusans', '', 10);

    // Footer details for this item
    gso_ics_render_footer_details($pdf, gso_ics_footer_details([$row]));

    // Signature block
    $pdf->SetFont('dejavusans', '', 10);
    $pdf->Cell(95, 8, 'Received from:', 'LRT', 0, 'L');
    $pdf->Cell(95, 8, 'Received by:', 'LRT', 1, 'L');
    $pdf->SetFont('dejavusans', 'B', 10);
    $pdf->Cell(95, 8, 'ATTY. ARVIN Q. TAPIA', 'LRB', 0, 'C');
    $pdf->Cell(95, 8, (isset($row['user']) ? $row['user'] : ''), 'LRB', 1, 'C');
    $pdf->SetFont('dejavusans', '', 9);
    $pdf->Cell(95, 6, 'Signature Over Printed Name', 'LR', 0, 'C');
    $pdf->Cell(95, 6, 'Signature Over Printed Name', 'LR', 1, 'C');
    gso_ics_render_office_row(
        $pdf,
        'OIC-GENERAL SERVICES OFFICE',
        (string)($row['department_name'] ?? '')
    );
    $pdf->SetFont('dejavusans', '', 10);
    $pdf->Cell(95, 6, 'Position/Office', 'LRT', 0, 'C');
    $pdf->Cell(95, 6, 'Position/Office', 'LRT', 1, 'C');
    $pdf->Cell(95, 8, '', 'LRB', 0, 'L');
    $pdf->Cell(95, 8, '', 'LRB', 1, 'L');
    $pdf->Cell(95, 8, 'Date', 1, 0, 'C');
    $pdf->Cell(95, 8, 'Date', 1, 1, 'C');

    gso_ics_render_supply_note($pdf);
}

$isInventorySelection = isset($inventorySelectionRows);
$rows = summarizePrintRows($rows, groupByUnitValue: $isInventorySelection, preserveFormDetails: $isInventorySelection);
$rows = array_merge($rows, summarizePrintRows($preparedTransfers, true, true, true));

// Build one page per item (or per summarized group)
if (count($rows) > 0) {
    $newGroups = [];
    $newGroupOrder = [];
    $legacyRows = [];

    foreach ($rows as $row) {
        // Let descriptions reflow across the column, including between asterisk-separated specs.
        $description = (string)($row['description'] ?? '');
        $description = preg_replace('/\s+/u', ' ', $description) ?? $description;
        $row['description'] = preg_replace('/(?<=\S)\*(?=\p{L})/u', '* ', $description) ?? $description;
        $source = strtoupper(trim((string)($row['source'] ?? '')));
        if ($source !== 'NEW') {
            $legacyRows[] = $row;
            continue;
        }

        $groupKey = sha1(
            strtoupper(trim((string)($row['reference_number'] ?? ''))) . '|' .
            strtoupper(trim((string)($row['emp_id'] ?? ($row['user'] ?? '')))) . '|' .
            strtoupper(trim((string)($row['department_name'] ?? ''))) . '|' .
            $row['fund_cluster']
        );
        if (!isset($newGroups[$groupKey])) {
            $newGroups[$groupKey] = [];
            $newGroupOrder[] = $groupKey;
        }
        $newGroups[$groupKey][] = $row;
    }

    $newColWidths = [11, 11, 22, 22, 78, 26, 20];
    $newItemsAvailableHeight = 95.0;
    foreach ($newGroupOrder as $groupKey) {
        $batches = gso_ics_new_batches($pdf, $newGroups[$groupKey], $newColWidths, $newItemsAvailableHeight);
        foreach ($batches as $batch) {
            render_ics_new_items_page($pdf, $batch, $newItemsAvailableHeight);
        }
    }

    foreach ($legacyRows as $row) {
        $ics_no_val = !empty($row['par_ics_number']) ? $row['par_ics_number'] : (!empty($row['reference_number']) ? $row['reference_number'] : $ref_num);
        render_ics_page($pdf, $row, $ics_no_val);
    }
} else {
    // No data: still render an empty page with headers for clarity
    render_ics_page($pdf, [
        'unit_value' => 0,
        'par_number' => '',
        'model' => '',
        'description' => '',
        'serial_number' => '',
        'previous_user' => '',
        'previous_dept' => '',
        'supplier' => '',
        'purchase_request' => '',
        'purchase_order' => '',
        'obr_number' => '',
        'account_code' => '',
        'user' => '',
        'department_name' => ''
    ], $ref_num);
}

$pdf->Output('ics_form.pdf', 'I');
