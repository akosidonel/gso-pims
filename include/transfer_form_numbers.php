<?php
require_once __DIR__ . '/prepare_selected_par_print.php';

/** Fetch only items still assigned under this transfer reference. */
function gso_active_transfer_form_rows(mysqli $conn, string $reference): array {
    $rows = [];
    foreach ([
        ['par_gen_fund', 'general_fund_property_history', 'par_number'],
        ['property_sef', 'sef_property_history', 'property_number'],
    ] as [$table, $history, $property]) {
        $stmt = $conn->prepare("SELECT p.*, i.par_number, i.reference_number, i.previous_user, i.previous_dept,
                i.new_user AS emp_id, i.new_dept, e.emp_name AS user,
                COALESCE(d.department_name, i.new_dept) AS department_name,
                REPLACE(UPPER(TRIM(h.category)), '.', '') AS category,
                '{$table}' AS inventory_table, 'OLD' AS source
            FROM items_user_history AS i
            JOIN {$table} AS p ON p.{$property} = i.par_number
            JOIN {$history} AS h ON h.id = (
                SELECT current_assignment.id FROM {$history} AS current_assignment
                WHERE current_assignment.{$property} = i.par_number AND current_assignment.status = 1
                ORDER BY current_assignment.id DESC LIMIT 1
            ) AND h.reference_number = i.reference_number AND h.emp_id = i.new_user
            JOIN employee AS e ON e.emp_id = i.new_user
            LEFT JOIN department AS d ON d.department_code = i.new_dept
            WHERE i.reference_number = ? ORDER BY i.id");
        $stmt->bind_param('s', $reference);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $rows[$table . ':' . $row['par_number']] = $row;
        }
        $stmt->close();
    }
    return array_values($rows);
}

/** Repair older active transfers as a whole even when printing only some of their items. */
function gso_transfer_rows_for_print(mysqli $conn, string $reference, string $category, array $properties): array {
    if (!gso_active_transfer_form_rows($conn, $reference)) {
        return [];
    }
    return gso_with_form_number_transaction($conn, function () use ($conn, $reference, $category, $properties) {
        $rows = array_filter(gso_active_transfer_form_rows($conn, $reference),
            static fn(array $row): bool => $row['category'] === $category);
        $selected = array_fill_keys($properties, true);
        $members = [];
        foreach (summarizePrintRows($rows, true, true, true) as $group) {
            $propertiesInGroup = array_fill_keys($group['par_numbers'], true);
            if (array_intersect_key($propertiesInGroup, $selected)) {
                $members[$group['inventory_table']] = ($members[$group['inventory_table']] ?? []) + $propertiesInGroup;
            }
        }
        if (!$members) {
            return [];
        }
        $rows = array_filter($rows, static fn(array $row): bool =>
            isset($members[$row['inventory_table']][$row['par_number']]));
        $rows = gso_assign_summary_form_numbers($conn, $rows);
        return array_column(array_filter($rows,
            static fn(array $row): bool => isset($selected[$row['par_number']])), null, 'par_number');
    });
}
