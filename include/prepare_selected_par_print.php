<?php
require_once __DIR__ . '/generate_par_ics_number.php';
require_once __DIR__ . '/summarize_print_rows.php';

function gso_with_form_number_transaction(mysqli $conn, callable $work) {
    $lock = 'gso:forms:' . sha1($conn->query('SELECT DATABASE()')->fetch_row()[0]);
    $stmt = $conn->prepare('SELECT GET_LOCK(?, 10)');
    $stmt->bind_param('s', $lock);
    $stmt->execute();
    $locked = (int)$stmt->get_result()->fetch_row()[0] === 1;
    $stmt->close();
    if (!$locked) {
        throw new RuntimeException('Another PAR/ICS is being prepared. Please try again.');
    }

    try {
        $conn->begin_transaction();
        $result = $work();
        $conn->commit();
        return $result;
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    } finally {
        $stmt = $conn->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->bind_param('s', $lock);
        $stmt->execute();
        $stmt->close();
    }
}

/** Assign one number per summary inside the form numbering transaction. */
function gso_assign_summary_form_numbers(mysqli $conn, array $rows): array {
    $propertyColumns = ['par_gen_fund' => 'par_number', 'property_sef' => 'property_number'];
    $numberTables = array_merge(gso_par_ics_source_tables($conn), ['return_to_stock']);
    foreach ($rows as &$row) {
        $table = $row['inventory_table'] ?? '';
        $column = $propertyColumns[$table] ?? null;
        if (!$column || !in_array($row['category'] ?? '', ['PAR', 'ICS'], true)) {
            throw new RuntimeException('The selection contains an unsupported PAR/ICS item.');
        }
        $property = (string)$row['par_number'];
        $read = $conn->prepare("SELECT * FROM {$table} WHERE {$column} = ? FOR UPDATE");
        $read->bind_param('s', $property);
        $read->execute();
        $stored = $read->get_result()->fetch_assoc();
        $read->close();
        if (!$stored) {
            throw new RuntimeException('Property no longer exists: ' . $property);
        }
        foreach (['date_aquired', 'par_ics_number', 'unit_value', 'item', 'model', 'description',
            'unit', 'fund', 'supplier', 'purchase_order', 'purchase_request', 'obr_number', 'account_code'] as $field) {
            if (array_key_exists($field, $stored)) {
                $row[$field] = $stored[$field];
            }
        }
        if (gso_par_ics_acquisition_period($row['date_aquired'] ?? null) === null) {
            throw new RuntimeException('Correct the acquisition date for property ' . $property . ' before proceeding.');
        }
    }
    unset($row);

    $assigned = [];
    foreach (summarizePrintRows($rows, true, true, true) as $group) {
        $period = gso_par_ics_acquisition_period($group['date_aquired']);
        $category = $group['category'];
        $table = $group['inventory_table'];
        $column = $propertyColumns[$table];
        $numbers = array_unique($group['form_numbers']);
        $number = count($numbers) === 1 ? reset($numbers) : '';
        $prefix = gso_build_par_ics_prefix($category, $period);
        $valid = preg_match('/^' . preg_quote($prefix, '/') . '[0-9]{4,}$/D', $number) === 1;
        if ($valid) {
            $members = array_fill_keys($group['par_numbers'], true);
            foreach ($numberTables as $source) {
                $identifier = $source === $table ? $column : 'par_ics_number';
                $check = $conn->prepare("SELECT {$identifier} FROM {$source} WHERE par_ics_number = ? OR TRIM(par_ics_number) = ?");
                $check->bind_param('ss', $number, $number);
                $check->execute();
                $result = $check->get_result();
                while ($existing = $result->fetch_row()) {
                    if ($source !== $table || !isset($members[$existing[0]])) {
                        $valid = false;
                        break;
                    }
                }
                $check->close();
                if (!$valid) {
                    break;
                }
            }
        }
        if (!$valid) {
            $number = gso_generate_next_par_ics_number($conn, $category, $period, $numberTables);
            $update = $conn->prepare("UPDATE {$table} SET par_ics_number = ? WHERE {$column} = ?");
            foreach ($group['par_numbers'] as $property) {
                $update->bind_param('ss', $number, $property);
                $update->execute();
            }
            $update->close();
        }
        foreach ($group['par_numbers'] as $property) {
            $assigned[$table][$property] = $number;
        }
    }
    foreach ($rows as &$row) {
        $row['par_ics_number'] = $assigned[$row['inventory_table']][$row['par_number']];
    }
    unset($row);
    return $rows;
}

function gso_prepare_selected_par_print(mysqli $conn, array $rows): array {
    return gso_with_form_number_transaction($conn, fn() => gso_assign_summary_form_numbers($conn, $rows));
}
