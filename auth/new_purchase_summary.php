<?php
// Load the summary queries without starting a session or dispatching auth requests.
define('GSO_NP_SUMMARY_LIB_ONLY', true);
require_once __DIR__ . '/auth.php';
