<?php
// Compatibility endpoint: no advertising data or remote requests.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['ok' => true, 'ad' => null]);
