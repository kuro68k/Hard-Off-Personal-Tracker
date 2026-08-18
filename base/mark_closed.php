<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

header('Content-Type: application/json');

mb_internal_encoding("UTF-8");

require_once 'includes/auth.php';
require_login();

require_once 'includes/db.php';

$store_id = isset($_POST['store_id']) ? intval($_POST['store_id']) : null;

if (!$store_id) {
    echo json_encode(['success' => false, 'error' => 'Store ID is required']);
    exit;
}

try {
    $stmt = $pdo->prepare("UPDATE stores SET is_closed = 1 WHERE id = ?");
    $result = $stmt->execute([$store_id]);
    
    if ($result) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to update database']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
